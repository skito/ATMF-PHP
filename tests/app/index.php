<?php

/**
 * ATMF-PHP test app. Renders template examples and compares them with the expected output.
 * Web:  docker compose -f tests/docker-compose.yml up app  ->  http://localhost:9000 (?locale=bg-BG, ?format=json)
 * CLI:  php tests/app/index.php [en-US|bg-BG]
 */

$isCli = PHP_SAPI == 'cli';

// Notices, warnings and deprecations are collected and reported as failures
$notices = [];
error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) use (&$notices) {
    if (!(error_reporting() & $severity)) return false; // Suppressed with @
    $notices[] = $message.' ('.basename($file).':'.$line.')';
    return true;
});

require_once(__DIR__.'/../../atmf/engine.php');

class CartCountExtension implements \ATMF\Extension
{
    private $count;
    public function __construct($count) { $this->count = $count; }
    public function Get($args) { return $this->count; }
    public function Set($args, $value) { return false; }
}

class EmptyResultsExtension implements \ATMF\Extension
{
    public function Get($args) { return ''; }
    public function Set($args, $value) { return false; }
}

$items = [
    ['name' => 'Pen', 'qty' => 2],
    ['name' => 'Book', 'qty' => 1],
    ['name' => 'Mug', 'qty' => 3],
];

\ATMF\Extensions::Register('cart_count', new CartCountExtension(count($items)));
\ATMF\Extensions::Register('empty_results', new EmptyResultsExtension());

$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(__DIR__.'/templates');
$atmf->SetCultureFolder(__DIR__.'/culture');

$locale = $isCli ? ($argv[1] ?? 'en-US') : $_GET['locale'] ?? 'en-US';
if (!is_string($locale)) $locale = 'en-US';
$atmf->IsSupportedCulture($locale, true);
$atmf->SetCulture($locale);

$atmf->vars = [
    'user' => ['firstName' => 'Ann', 'lastName' => 'Smith', 'role' => 'editor', 'age' => 30],
    'label' => 'Price',
    'price' => '$5',
    'zero' => 0,
    'question' => 'Why',
    'tags' => ['a', 'b'],
    'cart' => ['total' => 75, 'locked' => false, 'items' => $items],
    'groups' => [['name' => 'A', 'items' => [1, 2]], ['name' => 'B', 'items' => [3]]],
    'script' => '</script>{$price}',
    'visitor' => 'delete || 1',
    'rights' => ['edit' => true],
    'comment' => __escape(htmlspecialchars('<b>{$price}</b>', ENT_QUOTES)),
];
$atmf->SetTemplate('row', '[{$item.name}]');

// [group, template, expected output - string or per locale]
$examples = [
    ['Variables', '{$user.firstName}', 'Ann'],
    ['Variables', '{$user.firstName " " $user.lastName}', 'Ann Smith'],
    ['Variables', '{$label " " $price}', 'Price $5'],
    ['Variables', '\{$user.firstName}', '{$user.firstName}'],

    ['Default ??', '{$nickname ?? $user.firstName}', 'Ann'],
    ['Default ??', '{$totalSum ?? 5}', '5'],
    ['Default ??', '{$zero ?? 5}', '0'],
    ['Default ??', '{$a ?? $b ?? "last"}', 'last'],
    ['Default ??', '{$missing ?? "Hello, " $user.firstName}', 'Hello, Ann'],
    ['Default ??', '{$question "??"}', 'Why??'],
    ['Default ??', '{@app.missing ?? Fallback}', 'Fallback'],
    ['Default ??', '{@app.title ?? "Fallback"}', ['en-US' => 'ATMF test app', 'bg-BG' => 'ATMF тестово приложение']],
    ['Default ??', '{/empty_results ?? "No results"}', 'No results'],
    ['Default ??', '{/upper {$missing ?? "guest"}}', 'GUEST'],

    ['Culture', '{@app.steps 1}', ['en-US' => 'one step', 'bg-BG' => 'една стъпка']],
    ['Culture', '{@app.steps 5}', ['en-US' => '5 steps', 'bg-BG' => '5 стъпки']],
    ['Culture', '{@app.greeting $user.firstName}', ['en-US' => 'Hello, Ann!', 'bg-BG' => 'Здравей, Ann!']],
    ['Culture', '{@app.onlyEnglish}', 'Only in English'],
    ['Culture', '{#use @app as a}{@a.shipping}', ['en-US' => 'Shipping', 'bg-BG' => 'Доставка']],
    ['Culture', '{@app.files 1}, {@app.files 5}', ['en-US' => '1 file, 5 files', 'bg-BG' => '1 файл, 5 файла']],

    ['Safe output', '{$comment}', '&lt;b&gt;&lcub;$price&rcub;&lt;/b&gt;'],
    ['Safe output', '{/json_encode $script}', '"\u003C/script\u003E\u007B$price}"'],
    ['Safe output', '{@app.right edit}, {@app.right $visitor}', ['en-US' => 'Allowed, Denied', 'bg-BG' => 'Разрешено, Забранено']],

    ['Conditions', '{#if $cart.total >= 100}free{#elseif $cart.total >= 50}reduced{#else}full{#end}', 'reduced'],
    ['Conditions', '{#if $user.role == "admin" || $user.role == editor}yes{#else}no{#end}', 'yes'],
    ['Conditions', '{#if $cart.items > 2 && !$cart.locked}ok{#end}', 'ok'],
    ['Conditions', '{#if $user.age < 18}minor{#elseif $user.age >= 65}senior{#else}adult{#end}', 'adult'],
    ['Conditions', '{#if /cart_count == 3}three{#end}', 'three'],
    ['Conditions', '{#if {/cart_count} != 0}not empty{#end}', 'not empty'],
    ['Conditions', '{#if $missing == ""}empty{#end}', 'empty'],
    ['Conditions', '{#if @app.title == "ATMF test app"}en{#else}other{#end}', ['en-US' => 'en', 'bg-BG' => 'other']],

    ['Each', '{#each $cart.items as $item}{$item.name}{#if $item.qty > 1} x{$item.qty}{#end},{#end}', 'Pen x2,Book,Mug x3,'],
    ['Each', '{#each $groups as $g}{$g.name}({#each $g.items as $i}{$i},{#end}){#end}', 'A(1,2,)B(3,)'],
    ['Each', '{#each $cart.items as $item}{#template row}{#end}', '[Pen][Book][Mug]'],

    ['Extensions', '{/upper $user.firstName}', 'ANN'],
    ['Extensions', '{/date "Y" 1700000000}', '2023'],
    ['Extensions', '{/json_encode $tags}', '["a","b"]'],
    ['Extensions', '{/urlencode "a b&c"}', 'a+b%26c'],
    ['Extensions', '{/sum $cart.total 5}', '80'],

    ['Templates', '{#template partials greeting}', 'Hello from a label'],
    ['Templates', '{#template partials hiddenNote}', 'Hidden label'],
];

$results = [];
$passed = 0;
foreach($examples as $example)
{
    list($group, $template, $expected) = $example;
    if (is_array($expected)) $expected = $expected[$atmf->GetCulture()] ?? $expected['en-US'];

    $atmf->SetTemplate('example', $template);
    $output = $atmf->RendTemplate('example', true);
    $isPassed = $output === $expected;
    if ($isPassed) $passed++;

    $results[] = ['group' => $group, 'template' => $template, 'expected' => $expected, 'output' => $output, 'passed' => $isPassed];
}

$showcase = $atmf->RendTemplate('showcase', true);
$failed = count($results) - $passed + count($notices);

if ($isCli)
{
    foreach($results as $result)
    {
        if (!$result['passed'])
            echo 'FAIL: '.$result['template']."\n  expected: ".var_export($result['expected'], true)."\n  actual:   ".var_export($result['output'], true)."\n";
    }
    foreach($notices as $notice) echo 'PHP notice/warning: '.$notice."\n";

    echo 'Test app ('.$atmf->GetCulture().'): '.$passed.' passed, '.$failed." failed\n";
    exit($failed > 0 ? 1 : 0);
}

if (($_GET['format'] ?? '') == 'json')
{
    header('Content-Type: application/json');
    echo json_encode([
        'php' => PHP_VERSION,
        'culture' => $atmf->GetCulture(),
        'passed' => $passed,
        'failed' => $failed,
        'notices' => $notices,
        'results' => $results,
        'showcase' => $showcase,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function e($str) { return htmlspecialchars($str, ENT_QUOTES, 'UTF-8'); }

?><!doctype html>
<html lang="<?= e($atmf->GetCulture()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ATMF test app</title>
    <style>
        :root { --bg: #f7f7f5; --fg: #1f2328; --muted: #6a737d; --line: #e1e4e8; --card: #fff; --pass: #1a7f37; --fail: #cf222e; }
        @media (prefers-color-scheme: dark) {
            :root { --bg: #0d1117; --fg: #e6edf3; --muted: #8b949e; --line: #30363d; --card: #161b22; --pass: #3fb950; --fail: #f85149; }
        }
        body { margin: 0; padding: 24px 16px; background: var(--bg); color: var(--fg); font: 15px/1.5 system-ui, sans-serif; }
        main { max-width: 1100px; margin: 0 auto; }
        h1 { margin: 0 0 4px; font-size: 24px; }
        h2 { margin: 32px 0 12px; font-size: 18px; }
        a { color: inherit; }
        .meta { color: var(--muted); }
        .summary { display: inline-block; margin-top: 12px; padding: 6px 12px; border-radius: 6px; font-weight: 600; color: #fff; background: var(--pass); }
        .summary.failed { background: var(--fail); }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 8px; overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 8px 12px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: top; }
        th { font-size: 13px; color: var(--muted); font-weight: 600; }
        tr:last-child td { border-bottom: 0; }
        code { font: 13px/1.4 ui-monospace, monospace; white-space: pre-wrap; word-break: break-word; }
        .status { font-weight: 600; white-space: nowrap; }
        .pass { color: var(--pass); }
        .fail { color: var(--fail); }
        .showcase { padding: 16px; }
        .notices li { color: var(--fail); }
    </style>
</head>
<body>
<main>
    <h1>ATMF test app</h1>
    <div class="meta">
        PHP <?= e(PHP_VERSION) ?> · culture <?= e($atmf->GetCulture()) ?> ·
        <a href="?locale=en-US">English</a> | <a href="?locale=bg-BG">Български</a> ·
        <a href="?locale=<?= e($atmf->GetCulture()) ?>&amp;format=json">JSON</a>
    </div>
    <div class="summary<?= $failed > 0 ? ' failed' : '' ?>"><?= $passed ?> passed, <?= $failed ?> failed</div>

    <?php if (!empty($notices)) { ?>
    <h2>PHP notices</h2>
    <ul class="notices"><?php foreach($notices as $notice) { ?><li><code><?= e($notice) ?></code></li><?php } ?></ul>
    <?php } ?>

    <h2>Examples</h2>
    <div class="card">
        <table>
            <tr><th>Group</th><th>Template</th><th>Output</th><th>Expected</th><th></th></tr>
            <?php foreach($results as $result) { ?>
            <tr>
                <td><?= e($result['group']) ?></td>
                <td><code><?= e($result['template']) ?></code></td>
                <td><code><?= e($result['output']) ?></code></td>
                <td><code><?= e($result['expected']) ?></code></td>
                <td class="status <?= $result['passed'] ? 'pass' : 'fail' ?>"><?= $result['passed'] ? 'PASS' : 'FAIL' ?></td>
            </tr>
            <?php } ?>
        </table>
    </div>

    <h2>Showcase template</h2>
    <div class="card showcase"><?= $showcase ?></div>
</main>
</body>
</html>
