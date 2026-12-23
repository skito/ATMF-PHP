<?php

/**
 * ATMF-PHP tests. No dependencies, run from the command line:
 * php tests/run.php
 */

$passed = 0;
$failed = 0;

// Any notice, warning or deprecation counts as failure, including the ones while loading the engine
$expectedWarnings = null; // A list while checkWarning() is running
error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) return false; // Suppressed with @
    if ($severity === E_USER_WARNING && $GLOBALS['expectedWarnings'] !== null)
    {
        $GLOBALS['expectedWarnings'][] = $message;
        return true;
    }
    echo "PHP notice/warning: $message ($file:$line)\n";
    $GLOBALS['failed']++;
    return true;
});

require_once(__DIR__.'/../atmf/engine.php');

echo 'PHP '.PHP_VERSION."\n";

class TestCountExtension implements \ATMF\Extension
{
    public function Get($args) { return 3; }
    public function Set($args, $value) { return false; }
}
\ATMF\Extensions::Register('test_count', new TestCountExtension());

class TestEmptyExtension implements \ATMF\Extension
{
    public function Get($args) { return ''; }
    public function Set($args, $value) { return false; }
}
\ATMF\Extensions::Register('test_empty', new TestEmptyExtension());

// Culture resources in a temporary folder, without culture.json
$cultureFolder = sys_get_temp_dir().'/atmf-tests-'.uniqid();
mkdir($cultureFolder.'/en-US/header', 0777, true);
file_put_contents($cultureFolder.'/en-US/page.json', json_encode([
    'title' => 'Page title',
    'theFox' => ['the $1 fox made $0 steps', 'the $1 fox made one step'],
    'many' => '$0$1$2$3$4$5$6$7$8$9$10',
    'slashes' => 'a\\\\b',
    'quote' => "it's",
]));
file_put_contents($cultureFolder.'/en-US/other.json', json_encode(['a' => 'A', 'b' => 'B']));
file_put_contents($cultureFolder.'/en-US/header/menu.json', json_encode(['home' => 'Home']));

function check($name, $expected, $actual)
{
    global $passed, $failed;
    if ($expected === $actual)
    {
        $passed++;
        return;
    }

    $failed++;
    echo "FAIL: $name\n  expected: ".substr(var_export($expected, true), 0, 1000)."\n  actual:   ".substr(var_export($actual, true), 0, 1000)."\n";
}

/**
 * The engine has to report the problem and still return the expected result
 */
function checkWarning($name, $expected, $message, $callback)
{
    $GLOBALS['expectedWarnings'] = [];
    $actual = $callback();
    $warnings = implode("\n", $GLOBALS['expectedWarnings']);
    $GLOBALS['expectedWarnings'] = null;

    check($name, $expected, $actual);
    check($name.' (warning)', true, strpos($warnings, $message) !== false ? true : $warnings);
}

function checkException($name, $message, $callback)
{
    $actual = 'No exception';
    try { $callback(); }
    catch (\ATMF\Exception $e) { $actual = strpos($e->getMessage(), $message) !== false ? $message : $e->getMessage(); }
    check($name, $message, $actual);
}

/**
 * Write a file in a new culture folder
 * @param array $files Content by path, e.g. ['en-US/page.json' => [...]]
 * @return string Path to the folder
 */
function cultureFolder($files)
{
    $folder = sys_get_temp_dir().'/atmf-culture-'.uniqid('', true);
    foreach($files as $path => $content)
    {
        if (!is_dir(dirname($folder.'/'.$path))) mkdir(dirname($folder.'/'.$path), 0777, true);
        file_put_contents($folder.'/'.$path, is_string($content) ? $content : json_encode($content));
    }
    return $folder;
}

/**
 * Render a template with these translations. The files are in "en-US", unless there's a folder in the path.
 */
function rendCulture($files, $template, $vars=[], $culture=null, $templates=[])
{
    $paths = [];
    foreach($files as $path => $content) $paths[strpos($path, '/') === false && $path != 'culture.json' ? 'en-US/'.$path : $path] = $content;
    $folder = cultureFolder($paths);

    return rend($template, $vars, function($atmf) use ($folder, $culture, $templates) {
        $atmf->SetCultureFolder($folder);
        if ($culture !== null) $atmf->SetCulture($culture);
        foreach($templates as $name => $source) $atmf->SetTemplate($name, $source);
    });
}

function rend($template, $vars=[], $setup=null)
{
    global $cultureFolder;
    $atmf = new \ATMF\Engine();
    $atmf->SetTemplateDiscoveryPath(null);
    $atmf->SetCultureFolder($cultureFolder);
    $atmf->vars = $vars;
    $atmf->SetTemplate('page', $template);
    if ($setup) $setup($atmf);
    return $atmf->Rend(true);
}

/** Existing behaviour **/
check('variable', '<b>x</b>', rend('<b>{$a}</b>', ['a' => 'x']));
check('append quoted', 'John Smith', rend('{$a " " $b}', ['a' => 'John', 'b' => 'Smith']));
check('append word', 'xb', rend('{$a b}', ['a' => 'x']));
check('resource', 'Page title', rend('{@page.title}'));
check('plural', 'the red fox made 10 steps', rend('{@page.theFox 10 red}'));
check('singular', 'the red fox made one step', rend('{@page.theFox 1 red}'));
check('nested extension', 'X', rend('{/upper {$a}}', ['a' => 'x']));
check('escaping', '{$a}', rend('\{$a}', ['a' => 'x']));
check('css', '<style>b { color: red; }</style>1', rend('<style>b { color: red; }</style>{$a}', ['a' => '1']));

$authors = [['name' => 'A', 'soldOut' => false], ['name' => 'B', 'soldOut' => true]];
check('each if else', '[A:in][B:out]',
    rend('{#each $authors as $author}[{$author.name}:{#if $author.soldOut}out{#else}in{#end}]{#end}', ['authors' => $authors]));

$groups = [['name' => 'X', 'items' => [1, 2]], ['name' => 'Y', 'items' => [3]]];
check('nested each', 'X(1,2,)Y(3,)',
    rend('{#each $groups as $g}{$g.name}({#each $g.items as $i}{$i},{#end}){#end}', ['groups' => $groups]));

check('if and', '', rend('{#if $a && $b}y{#end}', ['a' => 1, 'b' => 0]));
check('if or', 'y', rend('{#if $a || $b}y{#end}', ['a' => 1, 'b' => 0]));
check('if not', 'y', rend('{#if !$b}y{#end}', ['b' => 0]));
checkWarning('if bare word is false', 'n', 'Unexpected soldOut', function() { return rend('{#if soldOut}y{#else}n{#end}'); });

check('use', 'Home|Home', rend('{#use @header/menu}{@home}|{#use @header/menu as m}{@m.home}'));

check('labels', 'Hello', rend('{#label greeting}Hello{#endlabel}{#label farewell hidden}Bye{#endlabel}'));

check('global selector', 'fallback', rend('', [], function($atmf) {
    $atmf->SetTemplate('page', $atmf->__('$missing ?? "fallback"'));
}));

/** Default operator ?? **/
check('default variable', '5', rend('{$missing ?? 5}'));
check('default not used', 'x', rend('{$a ?? 5}', ['a' => 'x']));
check('default zero is a value', '0', rend('{$zero ?? 5}', ['zero' => 0]));
check('default empty array', 'e', rend('{$empty ?? "e"}', ['empty' => []]));
check('default false', 'e', rend('{$no ?? "e"}', ['no' => false]));
check('default resource', 'Welcome', rend('{@welcome ?? Welcome}'));
check('default resource not used', 'Page title', rend('{@page.title ?? Welcome}'));
check('default extension', 'No results', rend('{/test_empty ?? "No results"}'));
check('default unknown extension', 'x', rend('{/not_registered ?? "x"}'));
check('quoted ?? is appended', 'x??', rend('{$a "??"}', ['a' => 'x']));
check('quoted ?? as default', '??', rend('{$missing ?? "??"}'));
check('default variable', 'B', rend('{$missing ?? $b}', ['b' => 'B']));
check('default chain', 'z', rend('{$m1 ?? $m2 ?? "z"}'));
check('default appending', 'Hello, Ann', rend('{$missing ?? "Hello, " $name}', ['name' => 'Ann']));
check('default unquoted words', 'Welcomeback', rend('{$missing ?? Welcome back}'));
check('default without spaces', '5', rend('{$missing??5}'));
check('default nested', 'X', rend('{/upper {$missing ?? "x"}}'));
check('default inside each', '1,-,', rend('{#each $list as $i}{$i.x ?? "-"},{#end}', ['list' => [['x' => '1'], []]]));

/** Comparisons **/
$if = function($condition, $vars=[]) {
    return rend('{#if '.$condition.'}y{#else}n{#end}', $vars);
};
check('==', 'y', $if('$n == 5', ['n' => 5]));
check('== false', 'n', $if('$n == 5', ['n' => 4]));
check('!=', 'y', $if('$n != 5', ['n' => 4]));
check('>', 'y', $if('$n > 5', ['n' => 6]));
check('> equal', 'n', $if('$n > 5', ['n' => 5]));
check('<', 'y', $if('$n < 5', ['n' => 4]));
check('>=', 'y', $if('$n >= 5', ['n' => 5]));
check('<=', 'y', $if('$n <= 5', ['n' => 5]));
check('== float', 'y', $if('$n == 5.0', ['n' => 5]));
check('== quoted', 'y', $if('$name == "John"', ['name' => 'John']));
check('== quoted with spaces', 'y', $if('$name == "John Smith"', ['name' => 'John Smith']));
check('== unquoted', 'y', $if('$status == active', ['status' => 'active']));
check('== empty', 'y', $if('$missing == ""'));
check('numeric strings', 'y', $if('$a > $b', ['a' => '10', 'b' => '9']));
check('text order', 'y', $if('$a < $b', ['a' => 'apple', 'b' => 'banana']));
check('without spaces', 'y', $if('$n==5', ['n' => 5]));
check('precedence', 'n', $if('$f || $t && $f', ['t' => 1, 'f' => 0]));
check('precedence 2', 'y', $if('$f && $t || $t', ['t' => 1, 'f' => 0]));
check('comparison and', 'y', $if('$n > 1 && $n < 10', ['n' => 5]));
check('array count', 'y', $if('$items > 2', ['items' => [1, 2, 3]]));
check('brace operand', 'y', $if('{/test_count} >= 3'));
check('extension operand', 'y', $if('/test_count == 3'));
check('resource operand', 'y', $if('@page.title == "Page title"'));
check('standalone !', 'y', $if('! $flag', ['flag' => false]));
check('true', 'y', $if('true'));
check('quoted text is true', 'y', $if('"text"'));
check('zero', 'n', $if('0'));

/** #elseif **/
$elseif = '{#if $n > 10}big{#elseif $n > 5}mid{#elseif $n > 0}small{#else}none{#end}';
check('elseif first', 'big', rend($elseif, ['n' => 12]));
check('elseif second', 'mid', rend($elseif, ['n' => 7]));
check('elseif third', 'small', rend($elseif, ['n' => 3]));
check('elseif else', 'none', rend($elseif, ['n' => 0]));
check('elseif without else', '', rend('{#if $n > 10}big{#elseif $n > 5}mid{#end}', ['n' => 1]));
check('elseif nested', '2', rend('{#if $a}{#if $b}1{#elseif $c}2{#end}{#elseif $d}3{#end}', ['a' => 1, 'b' => 0, 'c' => 1, 'd' => 1]));
check('elseif nested outer', '3', rend('{#if $a}{#if $b}1{#elseif $c}2{#end}{#elseif $d}3{#end}', ['a' => 0, 'b' => 0, 'c' => 1, 'd' => 1]));
check('elseif inside each', 'big,mid,small,',
    rend('{#each $list as $n}{#if $n > 10}big{#elseif $n > 5}mid{#else}small{#end},{#end}', ['list' => [12, 7, 3]]));
check('elseif with each inside', '[1][2]',
    rend('{#if $x}x{#elseif $list}{#each $list as $i}[{$i}]{#end}{#end}', ['x' => 0, 'list' => [1, 2]]));

/** Stability **/
check('lone bracket', 'x { y 1', rend('x { y {$a}', ['a' => '1']));
check('unresolvable', 'a{$}b', rend('a{$}b'));
check('self reference', '{$self}', rend('{$self}', ['self' => '{$self}']));
check('value starting with $', 'Price $5', rend('{$label " " $price}', ['label' => 'Price', 'price' => '$5']));
check('nested each at start', '123',
    rend('{#each $groups as $g}{#each $g.items as $i}{$i}{#end}{#end}', ['groups' => $groups]));
check('nested objects', 'Sofia', rend('{$user.address.city}', ['user' => (object)['address' => (object)['city' => 'Sofia']]]));
check('ArrayAccess', 'v', rend('{$obj.key}', ['obj' => new ArrayObject(['key' => 'v'])]));
check('Traversable', '12', rend('{#each $it as $x}{$x}{#end}', ['it' => new ArrayIterator([1, 2])]));
check('template inside each', '[A][B]', rend('{#each $list as $item}{#template row}{#end}', ['list' => [['name' => 'A'], ['name' => 'B']]], function($atmf) {
    $atmf->SetTemplate('row', '[{$item.name}]');
}));
check('hidden label', 'Hello|Bye', rend('{#template parts greeting}|{#template parts farewell}', [], function($atmf) {
    $atmf->SetTemplate('parts', '{#label greeting}Hello{#endlabel}{#label farewell hidden}Bye{#endlabel}');
}));
check('placeholders over $9', 'abcdefghijk', rend('{@page.many a b c d e f g h i j k}'));
check('set resource is kept', 'BCustom', rend('{@other.b}{@other.a}', [], function($atmf) {
    $atmf->__('@other.a', 'Custom');
}));
check('bind', 'x!', rend('x', [], function($atmf) {
    $atmf->Bind('afterrend', function($output) { return $output.'!'; });
}));

// Values read back from the generated PHP cache
check('backslashes', 'a\\\\b', rend('{@page.slashes}'));
\ATMF\Culture::ResetTranslations();
check('backslashes from cache', 'a\\\\b', rend('{@page.slashes}'));
check('quote from cache', "it's", rend('{@page.quote}'));

/** Values from visitors are only a text **/
$secrets = ['secret' => 'TOP', 'permissions' => ['edit' => 1, 'delete' => 0]];
$rights = ['page.json' => ['right' => '{#if $permissions.$0}Allowed{#else}Denied{#end}', 'role' => '{#if $0 == "admin"}Admin{#else}User{#end}']];
foreach(['delete || 1', 'delete} || {$secret', '" || 1 || "', 'x || $secret', 'delete ?? 1', '!x'] as $value)
{
    check('condition with '.$value, 'Denied', rendCulture($rights, '{@page.right $value}', ['value' => $value] + $secrets));
    check('comparison with '.$value, 'User', rendCulture($rights, '{@page.role $value}', ['value' => $value] + $secrets));
}
check('condition with a real key', 'Allowed', rendCulture($rights, '{@page.right $value}', ['value' => 'edit'] + $secrets));
check('comparison with a real value', 'Admin', rendCulture($rights, '{@page.role $value}', ['value' => 'admin'] + $secrets));

foreach(['$secret', '$50', '@page.title', '#template page', '/upper', '$', '\\', '"', '??', '" ?? $secret ?? "', "\u{FDDF}24\u{FDDF}secret"] as $value)
{
    check('value '.$value, $value, rend('{$value}', ['value' => $value] + $secrets));
    check('appended '.$value, 'Hi '.$value, rend('{$hi " " {$value ?? "guest"}}', ['hi' => 'Hi', 'value' => $value] + $secrets));
    check('default '.$value, $value, rend('{$missing ?? $value}', ['value' => $value] + $secrets));
    check('argument '.$value, '['.$value.']['.$value.']',
        rendCulture(['page.json' => ['a' => '{@page.b $0 "$0"}', 'b' => '[$0][$1]']], '{@page.a $value}', ['value' => $value] + $secrets));
}

$links = ['page.json' => ['terms' => 'Read {@page.link "the terms" $0}', 'link' => '<a href="$1">$0</a>', 'hello' => '{@page.pair $0 $1}', 'pair' => '$0+$1', 'path' => '$0{$file}']];
check('link', 'Read <a href="/terms">the terms</a>', rendCulture($links, '{@page.terms $url}', ['url' => '/terms']));
check('link in quotes', 'Read <a href="/terms">the terms</a>', rendCulture($links, '{@page.terms "/terms"}'));
check('text with a space', 'Ann Lee+x', rendCulture($links, '{@page.hello $name x}', ['name' => 'Ann Lee']));
check('value ending with a backslash', 'C:\\file', rendCulture($links, '{@page.path $folder}', ['folder' => 'C:\\', 'file' => 'file']));
check('price in a translation', 'Costs $50 or $1.50', rendCulture(['page.json' => ['a' => 'Costs $50 or $1.50']], '{@page.a x}'));

foreach(['<%:block_end%>', '<%:block_start%>', '<%:block_start%><%:show%>', '<%:block_start%><%:each%>'] as $mark)
{
    check('hidden block with '.$mark, '|', rend('{#if $no}{$value}HIDDEN{#end}|', ['no' => 0, 'value' => $mark]));
    check('visible block with '.$mark, $mark.'|after', rend('{#if !$no}{$value}{#end}|after', ['no' => 0, 'value' => $mark]));
    check('escaped '.$mark, '&lt;'.substr($mark, 1, 13), substr(rend('{$value}', ['value' => (new \ATMF\Engine(false))->__escape($mark)]), 0, 17));
}

check('json in a script', '{"x":"\u003C/script\u003E\u007B$secret}"}', rend('{/json_encode $data}', ['data' => ['x' => '</script>{$secret}']] + $secrets));
$data = ['text' => '</script>{$secret} & \'"', 'lists' => [[], new stdClass(), null, 1.5]];
check('json is the same data', json_encode($data), json_encode(json_decode(rend('{/json_encode $data}', ['data' => $data] + $secrets))));
check('json of empty values', '[]|0|false|""|""', rend('{/json_encode $a}|{/json_encode $b}|{/json_encode $c}|{/json_encode $d}|{/json_encode $missing}',
    ['a' => [], 'b' => 0, 'c' => false, 'd' => '']));
check('json with default', 'none|["x"]', rend('{/json_encode $a ?? none}|{/json_encode $b ?? none}', ['a' => [], 'b' => ['x']]));
check('json unicode', '"\u0436"|"ж"', rend('{/json_encode $a}|{/json_encode $a unicode}', ['a' => 'ж']));
check('json base64', base64_encode('["x"]').'||', rend('{/json_encode_base64 $a}|{/json_encode_base64 $b}|{/json_encode_base64 $missing}', ['a' => ['x'], 'b' => '']));

/** Loop variables **/
$users = ['user' => ['phone' => 'PRIVATE', 'address' => ['city' => 'PRIVATE']], 'users' => [['name' => 'A'], ['name' => 'B', 'phone' => '2']]];
check('missing property in a loop', '[A:|][B:2|]', rend('{#each $users as $user}[{$user.name}:{$user.phone}|{$user.address.city}]{#end}', $users));
check('default in a loop', '-2', rend('{#each $users as $user}{$user.phone ?? "-"}{#end}', $users));
check('condition in a loop', 'ny', rend('{#each $users as $user}{#if $user.phone}y{#else}n{#end}{#end}', $users));
check('after the loop', '..PRIVATE', rend('{#each $users as $user}.{#end}{$user.phone}', $users));
check('other variables in a loop', 'xx', rend('{#each $users as $user}{$page.title}{#end}', $users + ['page' => ['title' => 'x']]));
check('each over an object', 'a1b2', rend('{#each $o as $i}{$i.n}{#end}', ['o' => json_decode('{"7":{"n":"a1"},"x":{"n":"b2"}}')]));
check('each in', '12', rend('{#each $i in $list}{$i}{#end}', ['list' => [1, 2]]));
check('each over a text or nothing', '||', rend('{#each $text as $i}x{#end}|{#each $missing as $i}x{#end}|', ['text' => 'abc']));
check('list as a text', 'x,y|1,2', rend('{$a}|{$b}', ['a' => ['x', 'y'], 'b' => [1, 2]]));
checkWarning('array with names as a text', '', 'array with names', function() { return rend('{$a}', ['a' => ['x' => 1]]); });
checkWarning('object as a text', '', 'object of stdClass', function() { return rend('{$a}', ['a' => (object)['x' => 1]]); });

/** Conditions **/
$wrong = [
    ["\$a == 'bye'", ['a' => 'x'], "Unexpected '"],
    ['($a && $b)', ['a' => 1, 'b' => 0], 'Unexpected ('],
    ['$a = 5', ['a' => 7], 'Unexpected ='],
    ['$a + 1 > 2', ['a' => 7], 'Unexpected +'],
    ['$a ==', ['a' => 7], 'a value on both sides'],
    ['not $a', ['a' => 0], 'Unexpected not'],
];
foreach($wrong as list($condition, $vars, $message))
    checkWarning('wrong condition '.$condition, 'n', $message, function() use ($if, $condition, $vars) { return $if($condition, $vars); });
checkWarning('else if', 'n', '{#elseif}', function() { return rend('{#if $a}y{#else if $b}n{#end}', ['a' => 0]); });

check('! before brackets', 'n', $if('!{$a}', ['a' => 1]));
check('! before brackets, empty', 'y', $if('!{$a}', ['a' => 0]));
check('double !', 'y', $if('!!$a', ['a' => 1]));
check('=== and !==', 'yn', $if('$a === 5', ['a' => 5]).$if('$a !== 5', ['a' => 5]));
check('unquoted text with &', 'y', $if('$a == AT&T', ['a' => 'AT&T']));
check('quoted single quote', 'y', $if('$a == "it\'s"', ['a' => "it's"]));
check('quoted text with a tag', 'y', $if('$a == "Dear {$b}"', ['a' => 'Dear Ann', 'b' => 'Ann']));
check('translation with a tag', 'y', rendCulture(['page.json' => ['a' => 'Dear {$b}']], '{#if @page.a == "Dear Ann"}y{#end}', ['b' => 'Ann']));
$has = ['page.json' => ['has' => '{#if $0}has{#else}none{#end}', 'not' => '{#if !$0}none{#else}has{#end}', 'more' => '{#if $0 > 5}many{#elseif $0 > 0}few{#else}none{#end}']];
check('text argument in a condition', 'has|none|none|has', rendCulture($has, '{@page.has Ann}|{@page.has $missing}|{@page.has 0}|{@page.not "Ann Lee"}'));
check('number argument in a condition', 'many|few|none', rendCulture($has, '{@page.more 6}|{@page.more 1}|{@page.more 0}'));

/** Default values with quotes and tags **/
check('nested default in quotes', 'Dear guest', rend('{$missing ?? "Dear {$nobody ?? "guest"}"}'));
check('nested default in arguments', 'Hi, Dear guest!', rendCulture(['page.json' => ['a' => 'Hi, $0!']], '{@page.a "Dear {$nobody ?? "guest"}"}'));
check('template with a default name', 'HOME', rend('{#template {$view ?? home}}', [], function($atmf) { $atmf->SetTemplate('home', 'HOME'); }));

/** Templates with own {#use} **/
$titles = ['header.json' => ['title' => 'H', 'menu' => 'M'], 'footer.json' => ['title' => 'F', 'year' => 'Y'], 'page.json' => ['title' => 'P']];
$parts = ['header' => '{#use @header}[{@title}]', 'footer' => '{#use @footer}[{@title}]', 'none' => '[{@title}]', 'nested' => '{#use @page}[{@title}{#template footer}{@title}]'];
check('use in every template', '[H][F]', rendCulture($titles, '{#template header}{#template footer}', [], null, $parts));
check('use of the page after a template', '[H]P', rendCulture($titles, '{#use @page}{#template header}{@title}', [], null, $parts));
check('use in nested templates', '[P[F]P]', rendCulture($titles, '{#template nested}', [], null, $parts));
check('use of the parent template', '[P]', rendCulture($titles, '{#use @page}{#template none}', [], null, $parts));
check('use of another template', '[H]Y', rendCulture($titles, '{#template header}{#use @footer}{@year}', [], null, $parts));
check('use, the first has priority', 'H', rendCulture($titles, '{#use @header}{#use @footer}{@title}'));
check('use in a loop', '[F][F]H', rendCulture($titles, '{#use @header}{#each $list as $i}{#template footer}{#end}{@title}', ['list' => [1, 2]], null, $parts));
check('use with a name', 'F', rendCulture($titles, '{#use @header}{#use @footer as f}{@f.title}'));
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder(cultureFolder(['en-US/page.json' => ['title' => 'P']]));
$atmf->__('#use @page');
check('use from PHP', 'P', $atmf->__('@title'));
$atmf->SetTemplate('page', '{@title}');
check('use from PHP for the next pages', 'PP', $atmf->Rend(true).$atmf->Rend(true));

/** Named plurals **/
$files = ['one' => '$0 plik', 'few' => '$0 pliki', 'many' => '$0 plików', 'other' => '$0 pliku'];
check('plurals in Polish', '1 plik|22 pliki|5 plików|12 plików|1.5 pliku', rendCulture(['pl-PL/page.json' => ['files' => $files]], '{@page.files 1}|{@page.files 22}|{@page.files 5}|{@page.files 12}|{@page.files 1.5}', [], 'pl-PL'));
check('plurals in English', '1 file|0 files|2 files', rendCulture(['page.json' => ['files' => ['one' => '$0 file', 'other' => '$0 files']]], '{@page.files 1}|{@page.files 0}|{@page.files 2}'));
check('plurals in Russian', '21 a|3 b|11 c', rendCulture(['ru/page.json' => ['f' => ['one' => '$0 a', 'few' => '$0 b', 'many' => '$0 c']]], '{@page.f 21}|{@page.f 3}|{@page.f 11}', [], 'ru'));
check('plurals zero', 'No files|1 file', rendCulture(['page.json' => ['files' => ['zero' => 'No files', 'one' => '$0 file', 'other' => '$0 files']]], '{@page.files 0}|{@page.files 1}'));
check('plurals with a missing form', '3 x', rendCulture(['pl/page.json' => ['f' => ['one' => '$0 y', 'few' => null, 'other' => '$0 x']]], '{@page.f 3}', [], 'pl'));
check('plurals without a number', 'y', rendCulture(['pl/page.json' => ['f' => ['one' => 'y', 'other' => '$0 x']]], '{@page.f}', [], 'pl'));
$steps = new \ATMF\Engine();
$steps->SetCultureFolder(cultureFolder(['en-US/page.json' => ['steps' => ['one' => 'First', 'two' => 'Second']]]));
check('object which is not a plural', null, $steps->__('@page.steps'));
$extended = ['culture.json' => ['default' => 'en-US', 'locale' => ['en-US' => new stdClass(), 'pl-PL' => ['extend' => 'en-US']]],
    'en-US/page.json' => ['files' => ['one' => '$0 file', 'other' => '$0 files'], 'days' => ['one' => '$0 day', 'other' => '$0 days']],
    'pl-PL/page.json' => ['files' => $files]];
$folder = cultureFolder($extended);
foreach(['json', 'cache'] as $source)
{
    // 3 is "few" in Polish and "other" in English
    check('plurals of an extended culture from '.$source, '3 pliki, 3 days', rend('{@page.files 3}, {@page.days 3}', [], function($atmf) use ($folder) {
        $atmf->SetCultureFolder($folder);
        $atmf->SetCulture('pl-PL');
    }));
}
$folder = cultureFolder(['pl/page.json' => ['f' => ['one' => '$0 y', 'few' => null, 'other' => '$0 x']]]);
foreach(['json', 'cache'] as $source)
    check('plurals with null from '.$source, '3 x', rend('{@page.f 3}', [], function($atmf) use ($folder) { $atmf->SetCultureFolder($folder); $atmf->SetCulture('pl'); }));

/** Cultures and cache **/
$read = function($folder, $template='{@page.title}', $culture=null) {
    return rend($template, [], function($atmf) use ($folder, $culture) {
        $atmf->SetCultureFolder($folder);
        if ($culture !== null) $atmf->SetCulture($culture);
    });
};
$folder = cultureFolder(['en-US/page.json' => ['title' => 'Old']]);
$first = $read($folder);
file_put_contents($folder.'/en-US/page.json', json_encode(['title' => 'New']));
touch($folder.'/en-US/page.json', time() - 86400);
check('update with an older date', 'Old New', $first.' '.$read($folder));
check('cache keeps the last values', 'New', $read($folder));
unlink($folder.'/en-US/page.json');
check('cache without JSON', 'New', $read($folder));

$folder = cultureFolder(['en-US/page.json' => '{ "title": ']);
checkWarning('broken JSON', 'none', 'Wrong JSON in '.$folder.'/en-US/page.json', function() use ($read, $folder) { return $read($folder, '{@page.title ?? none}'); });
file_put_contents($folder.'/en-US/page.json', '{ "title": "Good" }');
check('fixed JSON', 'Good', $read($folder));
file_put_contents($folder.'/en-US/page.json', '{ "title": "Better" ');
checkWarning('broken JSON after a good one', 'Good', 'Wrong JSON', function() use ($read, $folder) { return $read($folder); });
file_put_contents($folder.'/en-US/page.json', "\u{FEFF}".'{ "title": "BOM" }');
check('JSON with a BOM', 'BOM', $read($folder));

$folder = cultureFolder(['en-US/old.json' => ['t' => 'x']]);
file_put_contents($folder.'/en-US/page.cache.php', "<?php\nreturn [\n'title' => 'From 1.2',\n];");
check('cache from an older version', 'From 1.2', $read($folder));

$folder = cultureFolder(['en-US/page.json' => ['title' => 'EN'], 'bg-BG/page.json' => ['title' => 'BG'], 'uploads.txt' => '']);
$english = new \ATMF\Engine();
$bulgarian = new \ATMF\Engine();
foreach([$english, $bulgarian] as $atmf)
{
    $atmf->SetTemplateDiscoveryPath(null);
    $atmf->SetCultureFolder($folder);
    $atmf->SetTemplate('page', '{@page.title}');
}
$bulgarian->SetCulture('bg-BG');
check('two engines', 'EN BG EN BG', $english->Rend(true).' '.$bulgarian->Rend(true).' '.$english->Rend(true).' '.$bulgarian->Rend(true));

mkdir($folder.'/../atmf-uploads-'.basename($folder));
file_put_contents($folder.'/../atmf-uploads-'.basename($folder).'/page.cache.php', '<?php return ["title" => "EXECUTED"];');
foreach(['../atmf-uploads-'.basename($folder), '..', '.', '', '/tmp', "bg-BG\0", "bg-BG\n", 'bg-BG/../en-US', [], null] as $name)
    check('culture '.json_encode($name), 'EN', $read($folder, '{@page.title}', $name ?? ''));
check('culture without settings', 'BG', $read($folder, '{@page.title}', 'bg-BG'));

$circle = ['culture.json' => ['default' => 'a', 'locale' => ['a' => ['extend' => 'b'], 'b' => ['extend' => 'a'], 'c' => ['extend' => 'c']]],
    'a/page.json' => ['x' => 'A'], 'b/page.json' => ['y' => 'B'], 'c/page.json' => ['x' => 'C']];
check('extend in a circle', 'AB', rendCulture($circle, '{@page.x}{@page.y}', [], 'a'));
check('culture which extends itself', 'C', rendCulture($circle, '{@page.x}', [], 'c'));
check('unsupported culture', 'A', rendCulture($circle, '{@page.x}', [], 'zz'));
$atmf = new \ATMF\Engine();
$atmf->SetCultureFolder(cultureFolder($circle));
$culture = 'zz';
check('supported culture', [false, 'a', true, 'b'], (function() use ($atmf, $culture) {
    $isSupported = $atmf->IsSupportedCulture($culture, true);
    $other = 'b';
    return [$isSupported, $culture, $atmf->IsSupportedCulture($other), $other];
})());

/** Errors **/
checkException('bracket which is not closed', 'Closing curly bracket expected', function() { rend('{$a'); });
checkException('block which is not closed', 'Closing function block expected', function() { rend('{#if 1}x'); });
checkException('wrong each', 'Wrong #each syntax', function() { rend('{#each $list}{#end}'); });
checkException('missing template', 'not found', function() { (new \ATMF\Engine())->RendTemplate('missing-template', true); });
checkException('missing page', 'must be set', function() { $atmf = new \ATMF\Engine(); $atmf->SetTemplateDiscoveryPath(null); $atmf->Rend(true); });
checkException('template which includes itself', 'limit has reached', function() { rend('x{#template page}'); });
checkException('extension without a name', 'must have a name', function() { \ATMF\Extensions::Register(' ', new TestEmptyExtension()); });
checkException('wrong extension', 'Extension interface', function() { \ATMF\Extensions::Register('wrong', new stdClass()); });
check('empty page', '', rend(''));

$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->vars = ['a' => 1, 'list' => [1], 'i' => 'page'];
__('$a', null);
$atmf->SetTemplate('page', '[{$a}]');
check('null clears a variable', '[]', $atmf->Rend(true));
$atmf->SetTemplate('page', '{#each $list as $i}{#if 1}{$x{#end}{#end}');
try { $atmf->Rend(true); } catch (\ATMF\Exception $e) {}
$atmf->SetTemplate('page', '{$i}{#if 0}x{#else}y{#end}');
check('page after an error', 'pagey', $atmf->Rend(true));
__('$b', 'x');
check('global selector', 'x', __('$b'));
__('$b', null);
check('global selector with null', '', (string)__('$b'));

/** Extensions **/
check('math', '6,5,24,2.5,3', rend('{/sum 1 2 3},{/sub 10 2 3},{/multiply 2 3 4},{/divide 10 4},{/sum {/multiply $a 1} 1}', ['a' => '2']));
check('math without a result', '0|-|', rend('{/divide 1 0 ?? 0}|{/sum $a 1 ?? "-"}|{/divide 1 0}', ['a' => 'text']));
check('change of texts', 'ANN LEE|ann|Ann lee|aNN', rend('{/upper $a " " $b}|{/lower $a}|{/ucfirst "ann" " lee"}|{/lcfirst "ANN"}', ['a' => 'Ann', 'b' => 'Lee']));
check('change of a text from a visitor', '$SECRET', rend('{/upper $a}', ['a' => '$secret', 'SECRET' => 'x']));
check('extension with a translation', 'DEAR ANN', rendCulture(['page.json' => ['a' => 'Dear {$b}']], '{/upper @page.a}', ['b' => 'Ann']));

class TestContextExtension implements \ATMF\Extension
{
    public function Get($args, $atmf=null) { return $atmf->vars['name'].count($args); }
    public function Set($args, $value) { return false; }
}
\ATMF\Extensions::Register('test_context', new TestContextExtension());
check('extension with the engine', 'Ann2', rend('{/test_context 1 2}', ['name' => 'Ann']));

/** Used by existing projects **/
check('names with : and other letters', 'x|y|{име}', rend('{$a:b}|{$име}|{име}', ['a:b' => 'x', 'име' => 'y']));
check('variable which is only |', '|', rend('{$|}', ['|' => '|']));
check('append a translation', 'Mon, H:i', rendCulture(['common.json' => ['timeFormat' => 'H:i']], '{$day ", " @common.timeFormat}', ['day' => 'Mon']));
check('template from a variable', 'X', rend('{#template {$template}}', ['template' => 'x'], function($atmf) { $atmf->SetTemplate('x', 'X'); }));
check('price as an argument', 'First $1000', rendCulture(['page.json' => ['a' => 'First $0']], '{#use @page}{@a "$1000"}'));
check('other marks', '<%key%> <% x %>', rend('<%key%> <% x %>'));
check('escaped bracket of a script', '\{version}', rend('\{version}'));
check('comment', 'ab', rend('a{#-- comment --}b'));
check('styles and scripts', 'a{b:c} {"x":{"y":1}} function() {}', rend('a{b:c} {"x":{"y":1}} function() {}'));
check('tag in a variable', 'Ann!', rend('{$text}', ['text' => '{$name}!', 'name' => 'Ann']));
check('escaped tag in a variable', '&lcub;$name&rcub;', rend('{$text}', ['text' => __escape('{$name}'), 'name' => 'Ann']));

/** Examples from the guide **/
$guide = ['page.json' => [
    'theFox' => ['the $1 fox made $0 steps', 'the $1 fox made one step'],
    'stock' => '{#if $0 > 5}In stock{#elseif $0 > 0}Only $0 left{#else}Sold out{#end}',
    'files' => ['one' => '$1 file', 'other' => '$1 files'],
], 'shop/cart.json' => ['title' => 'Cart']];
check('guide: translations', 'the red fox made 10 steps|In stock|Only 2 left|Sold out', rendCulture($guide, '{@page.theFox 10 red}|{@page.stock 6}|{@page.stock 2}|{@page.stock 0}'));
check('guide: formatted number', '1,000 files', rendCulture($guide, '{@page.files 1000 "1,000"}'));
check('guide: use', 'Cart|Cart|Cart', rendCulture(['en-US/shop/cart.json' => ['title' => 'Cart']], '{@shop/cart.title}|{#use @shop/cart}{@title}|{#use @shop/cart as text}{@text.title}'));
check('guide: labels', '10 EUR|Pen 10 EUR|note', rend('{#template product price}|{#template product}|{#template product note}', ['price' => 10], function($atmf) {
    $atmf->SetTemplate('product', 'Pen {#label price}{$price} EUR{#endlabel}{#label note hidden}note{#endlabel}');
}));
check('guide: math', '65|0', rend('{/sum {/multiply $price $quantity} 5}|{/divide $total $count ?? 0}', ['price' => 20, 'quantity' => 3, 'total' => 5, 'count' => 0]));
check('guide: safe output', '<p title="&lt;b&gt;&quot;&lcub;$secret&rcub;\">&lt;b&gt;&quot;&lcub;$secret&rcub;\</p>',
    rend('<p title="{$comment}">{$comment}</p>', ['comment' => __escape(htmlspecialchars('<b>"{$secret}\\', ENT_QUOTES))] + $secrets));

/** Values directly beside other text in a translation **/
$besides = ['v' => '$user.password', 'w' => '', 'greet' => 'Hi', 'isAdmin' => false, 'user' => ['password' => 'S3CRET'], 'password' => 'S3CRET', 'secret' => 'TOP'];
$beside = function($translation, $value, $tag='{@page.x $v $w}') use ($besides) {
    return rendCulture(['page.json' => ['x' => $translation, 'pair' => '$0-$1', 'hello' => '{/lower x$0}', 'caps' => '{/upper x$0}']], $tag, ['v' => $value] + $besides);
};
check('value after a quoted text', 'Hi, $user.password', $beside('{$greet ", "$0}', '$user.password'));
check('value after a colon', '|end', $beside('{#if $isAdmin}{$greet :$0} ADMIN{#end}|end', '#end'));
check('value which is a block', 'Hi#if', $beside('{$greet :$0}', '#if'));
check('value after a quoted text of an extension', 'DEAR $USER.PASSWORD', $beside('{/upper "Dear "$0}', '$user.password'));
check('value after a quoted default', 'Guest $user.password', $beside('{$nick ?? "Guest "$0}', '$user.password'));
check('value after another tag', 'HI$USER.PASSWORD', $beside('{/upper {$greet}$0}', '$user.password'));
check('two values together', '$USER.PASSWORD', $beside('{/upper $0$1}', '$user', '{@page.x $v ".password"}'));
check('second value after an empty one', '$PASSWORD', $beside('{/upper $0$1}', '$password', '{@page.x $w $v}'));
check('values with a comma', 'a-$password', $beside('{@page.pair $0 $1}', '$password', '{@page.x a $v}'));
checkWarning('value after &&', 'NO', 'Unexpected $user.role', function() use ($beside) { return $beside('{#if $greet&&$0.role}YES{#else}NO{#end}', '$user'); });
check('value in a nested default', 'xlo " ?? $secret ?? "', $beside('{@page.hello "lo {$0 ?? "guest"}"}', '" ?? $secret ?? "'));
check('value in a nested default of /upper', 'XLO " ?? $SECRET ?? "', $beside('{@page.caps "lo {$0 ?? "guest"}"}', '" ?? $secret ?? "'));
check('value after an unclosed quote', 'HIX $SECRET Y', $beside('{/upper "Hi $0}', 'x $secret y'));
check('value after a sign for inches', 'x $secret y-$1', $beside('{@page.pair 5" $0}', 'x $secret y'));
check('price in a translation', 'Hi $user.password|Hi $50', $beside('{$greet " " "$$0"}', 'user.password').'|'.$beside('{$greet " " "$$0"}', '50'));
check('name from a value', '9', rendCulture(['page.json' => ['x' => '{$prices.$0}']], '{@page.x $v}', ['v' => '#1', 'prices' => ['#1' => 9]]));

check('tag after a backslash, beside other text', 'lo\\\\X\\."&rcub;.x\\', rendCulture(['page.json' => ['x' => 'lo$0{@page.pair "$0{/ucfirst x $0.$1}" x$0}', 'pair' => '{$no $0.$1}']], '{@page.x $v $w}', ['v' => '\\', 'w' => '"&rcub;', 'no' => '']));

check('block after a backslash, beside other text', 'XA\\!', rendCulture(['page.json' => ['x' => '{@page.caps "{#if $0}a$0{#end}!"}', 'caps' => '{/upper x$0}']], '{@page.x $v}', ['v' => '\\']));

/** Long values **/
$right = ['page.json' => ['right' => '{#if $permissions.$0}Allowed{#else}Denied{#end}', 'x' => '{#if $0 == ""}EMPTY{#else}has value{#end}{/upper "Hi $0!"}', 'role' => '{#if $0 == "admin"}Admin{#else}User{#end}']];
foreach(['a' => 200000, 'я' => 100000, 'word ' => 40000] as $text => $times)
    check('long name: '.$text, 'Denied', rendCulture($right, '{@page.right $v}', ['v' => str_repeat($text, $times), 'permissions' => ['edit' => 1]]));
check('long name in a template', '[]', rend('[{$'.str_repeat('a', 50000).'}]'));
check('long value with quotes', 'has valueHI '.str_repeat('"', 50000).'!', rendCulture($right, '{@page.x $v}', ['v' => str_repeat('"', 50000)]));
$time = microtime(true);
check('many unclosed brackets', 'User', rendCulture($right, '{@page.role $v}', ['v' => str_repeat('{$', 40000)]));
check('many unclosed brackets, time', true, microtime(true) - $time < 5);

/** Joined values in conditions **/
$joined = ['a' => 'a>', 'b' => '/b', 'c' => 'a>/b', 'p' => 'C:\\', 'q' => '{x', 'pq' => 'C:\\{x'];
check('joined values are equal', 'same|same|same|same', rend(implode('|', array_map(function($condition) { return '{#if '.$condition.'}same{#else}different{#end}'; },
    ['{$a $b} == $c', '{$no ?? $a $b} == $c', '{/lower $a $b} == $c', '{$p $q} == $pq'])), $joined));

/** Spaces and long numbers in conditions **/
foreach(["\$a &&\u{00A0}\$b", "\$a\u{00A0}&& \$b", "\$n ==\u{00A0}5", "\$name ==\u{202F}\"Ann\"", "\u{00A0}\$a", "\$z ||\u{00A0}\$b", "\$a\u{3000}"] as $condition)
    check('invisible space: '.json_encode($condition), 'T', rend('{#if '.$condition.'}T{#else}F{#end}', ['a' => true, 'b' => true, 'n' => 5, 'name' => 'Ann', 'z' => false]));
checkWarning('invisible character', 'F', '\u200b', function() { return rend("{#if \$a \u{200B}== 5}T{#else}F{#end}", ['a' => 5]); });
check('long numbers', 'different|different|same|T', rend('{#if $id == $owner}same{#else}different{#end}|{#if $id == 12345678901234567891}same{#else}different{#end}|{#if $id == 12345678901234567890}same{#else}different{#end}|{#if 1e3 == "1000"}T{#end}',
    ['id' => '12345678901234567890', 'owner' => '12345678901234567891']));

/** Reading and clearing **/
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetTemplate('box', 'BOX');
$wrapper = function($key, $value=null) use ($atmf) { return $atmf->__($key, $value); }; // As in many projects
$wrapper('$zero', 0);
$wrapper('$name', 'John');
check('wrapper with an optional value', [0, 'John', 'ABC', 'BOX', 'John', 'BOX'],
    [$wrapper('$zero'), $wrapper('$name'), $wrapper('/upper abc'), $wrapper('#template box'), $atmf->vars['name'], $atmf->GetTemplate('box')]);
__('$name', null);
check('global selector clears', null, $atmf->vars['name'] ?? null);

/** Escaping of a whole form **/
check('escape an array', ['name' => '&lcub;$secret&rcub;', 'tags' => ['&lcub;$x&rcub;', 'y']], __escape(['name' => '{$secret}', 'tags' => ['{$x}', 'y']]));

/** Custom extensions **/
class TestJson extends \ATMF\CoreExtensions\JsonEncode { public function Get($args) { return 'x='.parent::Get($args); } }
class TestJson64 extends \ATMF\CoreExtensions\JsonEncodeBase64 { public function Get($args) { return 'x='.parent::Get($args); } }
class TestUpper extends \ATMF\CoreExtensions\StrUppercase { public function Get($args) { return 'x='.parent::Get($args); } }
class TestSafe implements \ATMF\Extension
{
    public function Get($args, $raw=false) { return $raw ? $args[0] : htmlspecialchars($args[0]); }
    public function Set($args, $value) { return false; }
}
class TestDecimals implements \ATMF\Extension
{
    public function Get($args, ?int $decimals=null) { return number_format($args[0], $decimals ?? 2); }
    public function Set($args, $value) { return false; }
}
class TestMore implements \ATMF\Extension
{
    public function Get($args, ...$more) { return count($more); }
    public function Set($args, $value) { return false; }
}
class TestEngine implements \ATMF\Extension
{
    public function Get($args, ?\ATMF\Engine $atmf=null) { return $atmf->vars['name']; }
    public function Set($args, $value) { return false; }
}
class TestMarkup implements \ATMF\Extension
{
    public function Get($args, $atmf=null)
    {
        try { return htmlspecialchars($atmf->ParseMarkup($args[0])); }
        catch (\ATMF\Exception $e) { return '(wrong note)'; }
    }
    public function Set($args, $value) { return false; }
}
foreach(['json' => new TestJson(), 'json64' => new TestJson64(), 'upper' => new TestUpper(), 'safe' => new TestSafe(), 'decimals' => new TestDecimals(), 'more' => new TestMore(), 'engine' => new TestEngine(), 'markup' => new TestMarkup()] as $name => $handler)
    \ATMF\Extensions::Register('test_'.$name, $handler);
check('classes which extend the core ones', 'x=[1,2]|x=WzEsMl0=|x=AB', rend('{/test_json $a}|{/test_json64 $a}|{/test_upper a b}', ['a' => [1, 2]]));
check('extensions with their own parameters', '&lt;b&gt;|3.00|0|Ann', rend('{/test_safe $b}|{/test_decimals 3}|{/test_more x}|{/test_engine}', ['b' => '<b>', 'name' => 'Ann']));
check('markup inside an extension', '&lt;b&gt;$50&lt;/b&gt;', rend('{/test_markup "<b>{$text}</b>"}', ['text' => '{$price}', 'price' => '$50']));
check('wrong markup inside an extension', 'Hello(wrong note)', rend('{#if $user}Hello{/test_markup $note}{#else}Please log in{#end}', ['user' => 1, 'note' => '{#if $vip}VIP']));
$upper = \ATMF\Extensions::GetByName('upper');
\ATMF\Extensions::Register('upper', new TestUpper());
\ATMF\Extensions::Register('upper', new \ATMF\CoreExtensions\StrUppercase(), true);
check('custom extension keeps its name', 'x=ABC', rend('{/upper abc}'));
\ATMF\Extensions::Register('upper', $upper);

/** Missing values inside a loop **/
class TestArgument implements \ATMF\Extension
{
    public function Get($args) { return var_export($args[0] ?? 'default', true); }
    public function Set($args, $value) { return false; }
}
\ATMF\Extensions::Register('test_argument', new TestArgument());
check('missing parent in a loop', "'default'|'default'", rend('{#each $rows as $row}{/test_argument $row.total.amount}{#end}|{/test_argument $one.total.amount}', ['rows' => [['id' => 1]], 'one' => ['id' => 1]]));

/** Math **/
check('math without a result', '0|0|0|0|F', rend('{/divide $q $q ?? 0}|{/multiply 2 $q ?? 0}|{/sum $q ?? 0}|{/divide 2 0 ?? 0}|{#if {/divide $q $q} > 5}T{#else}F{#end}', ['q' => '1e999']));
check('math with prices', '0.01|0|0.05|115 T|0.8 T|0', rend('{/sub 100 99.99}|{/sub 0.3 0.2 0.1}|{/sub 50 49.95}|{/multiply 1.15 100} {#if {/multiply 1.15 100} >= 115}T{#end}|{/sum 0.7 0.1} {#if {/sum 0.7 0.1} >= 0.8}T{#end}|{/sub 116.07 95.15 20.92}'));

/** Settings of several engines **/
$siteFolder = cultureFolder(['culture.json' => ['default' => 'en', 'locale' => ['en' => new stdClass, 'bg' => new stdClass]], 'en/page.json' => ['t' => 'EN'], 'bg/page.json' => ['t' => 'BG']]);
$mailFolder = cultureFolder(['culture.json' => ['default' => 'de', 'locale' => ['de' => new stdClass]], 'de/mail.json' => ['t' => 'DE']]);
$locales = function() { return implode(',', array_keys(\ATMF\Culture::$settings['locale'] ?? [])); };
$site = new \ATMF\Engine();
$site->SetTemplateDiscoveryPath(null);
$site->SetCultureFolder($siteFolder);
$site->SetCulture('bg');
foreach([$mailFolder => 'DE', cultureFolder(['en-US/mail.json' => ['t' => 'US']]) => 'US'] as $folder => $expected)
{
    $mail = new \ATMF\Engine(false);
    $mail->SetTemplateDiscoveryPath(null);
    $mail->SetCultureFolder($folder);
    if ($expected == 'DE') $mail->SetCulture('en'); // Not in its list
    $mail->SetTemplate('page', '{@mail.t}');
    check('settings of the second engine', $expected.' en,bg', $mail->Rend(true).' '.$locales());
}
$culture = 'xx';
check('settings of the first engine', [false, 'en', 'bg'], [$site->IsSupportedCulture($culture, true), $culture, $site->GetCulture()]);
\ATMF\Culture::$settings['locale']['de'] = ['extend' => 'en'];
$culture = 'de';
check('culture added in the code', true, $site->IsSupportedCulture($culture));
$site->SetCulture('de');
$site->SetTemplate('page', '{@page.t}');
check('culture added in the code, texts', 'EN de', $site->Rend(true).' '.$site->GetCulture());

/** Names of cultures **/
foreach(['Français', 'български', 'shop/en', 'en US', 'en+x'] as $name)
{
    $files = ['en/page.json' => ['t' => 'EN'], $name.'/page.json' => ['t' => 'OK']];
    check('culture in the list: '.$name, 'OK', rendCulture($files + ['culture.json' => ['default' => 'en', 'locale' => ['en' => new stdClass, $name => new stdClass]]], '{@page.t}', [], $name));
    if ($name != 'shop/en') check('culture without a list: '.$name, 'OK', rendCulture($files, '{@page.t}', [], $name));
}
foreach(['en-US' => [true, 'en-US', 'EN'], 'bg-BG' => [true, 'bg-BG', 'BG'], 'xx-XX' => [false, 'en-US', 'EN'], '../files' => [false, 'en-US', 'EN'], '..' => [false, 'en-US', 'EN'], '' => [false, 'en-US', 'EN']] as $culture => $expected)
{
    $atmf = new \ATMF\Engine();
    $atmf->SetTemplateDiscoveryPath(null);
    $atmf->SetCultureFolder(cultureFolder(['en-US/page.json' => ['t' => 'EN'], 'bg-BG/page.json' => ['t' => 'BG']]));
    $atmf->SetTemplate('page', '{@page.t}');
    $name = $culture;
    $isSupported = $atmf->IsSupportedCulture($name, true);
    $atmf->SetCulture($name);
    check('culture from a visitor without culture.json: '.$culture, $expected, [$isSupported, $name, $atmf->Rend(true)]);
}

/** Culture cache **/
$rendFolder = function($folder) {
    $atmf = new \ATMF\Engine(false);
    $atmf->SetTemplateDiscoveryPath(null);
    $atmf->SetCultureFolder($folder);
    $atmf->SetTemplate('page', '{@page.t}');
    return $atmf->Rend(true);
};
$folder = cultureFolder(['en-US/page.json' => ['t' => 'fixed'], 'en-US/page.cache.php' => "<?php\n<<<<<<< HEAD\nreturn [];"]);
touch($folder.'/en-US/page.cache.php', time() - 1000);
checkWarning('broken cache', 'fixed', 'page.cache.php', function() use ($rendFolder, $folder) { return $rendFolder($folder); });
check('broken cache is written again', 'fixed', $rendFolder($folder));
$folder = cultureFolder(['en-US/page.json' => ['t' => '7 days']]);
$rendFolder($folder);
file_put_contents($folder.'/en-US/page.json', json_encode(['t' => '9 days']));
foreach(['json', 'cache.php'] as $extension) touch($folder.'/en-US/page.'.$extension, time() - 50);
check('same length and same date', '9 days', $rendFolder($folder));

/** Name in {#use} which is also a file **/
$carts = ['cart.json' => ['title' => 'Root', 'only' => 'Only'], 'en-US/shop/cart.json' => ['title' => 'Shop']];
$sidebar = ['sidebar' => '{#use @shop/cart as cart}{@cart.title}'];
check('name of another file', 'Shop|Root / Shop|Shop / Root', implode('|', array_map(function($template) use ($carts, $sidebar) {
    return rendCulture($carts, $template, [], null, $sidebar);
}, ['{#template sidebar}', '{@cart.title} / {#template sidebar}', '{#template sidebar} / {@cart.title}'])));
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder(cultureFolder(['en-US/cart.json' => ['title' => 'Root'], 'en-US/shop/cart.json' => ['title' => 'Shop']]));
$atmf->SetTemplate('page', '{#use @shop/cart as cart}{@cart.title}');
__('@cart.title', 'Mine');
check('assigned translation has priority', 'Mine', $atmf->Rend(true));

/** Memory of a long-running process **/
$worker = new \ATMF\Engine(false);
$worker->SetTemplateDiscoveryPath(null);
$worker->SetCultureFolder(cultureFolder(['en-US/post.json' => ['by' => '{#if "$1" != ""}{/ucfirst "$1"}{#end} by $0']]));
$worker->SetTemplate('page', '{@post.by $author $text}');
for($i = 1; $i <= 300; $i++)
{
    $worker->vars = ['author' => 'Ann', 'text' => str_repeat("post $i ", 2500)];
    $worker->Rend(true);
    if ($i == 20) $memory = memory_get_usage();
}
check('memory for long texts', true, memory_get_usage() - $memory < 2000000);

/** Values together in a word **/
$name = __escape(htmlspecialchars('Ann\\', ENT_QUOTES));
$together = ['page.json' => ['badge' => '{#if $isAdmin}SECRET{#end}', 'pair' => '[$0|$1]',
    'a' => '{$greet " " $0$1}', 'b' => '{/upper $0$1}', 'c' => '{@page.pair $0$1 x}', 'd' => '{$no ?? $0$1}', 'e' => '{$greet " " $0$2$1}']];
foreach(['a' => 'Hi Ann\\', 'b' => 'ANN\\', 'c' => '[Ann\\|x]', 'd' => 'Ann\\', 'e' => 'Hi Ann\\'] as $key => $expected)
    check('backslash before a block: '.$key, $expected, rendCulture($together, '{@page.'.$key.' $v @page.badge $empty}', ['v' => $name, 'greet' => 'Hi', 'isAdmin' => false, 'empty' => '']));

/** Values after a brace in the arguments of an extension **/
$brace = ['page.json' => ['tag' => 'tag {$0}', 'first' => '{/ucfirst $0}', 'quoted' => '{/ucfirst "x $0"}']];
foreach(['{/ucfirst "x {{$v}}"}' => 'X {%s}', '{/ucfirst {@page.tag $v}}' => 'Tag {%s}', '{@page.first "x{{$v}}"}' => 'X{%s}', '{@page.quoted "{{$v}}"}' => 'X {%s}', '{/ucfirst "x {" $v "}"}' => 'X {%s}'] as $template => $expected)
{
    foreach(['$user.password', '#if 1', '/upper x'] as $value)
        check('value after a brace: '.$template.' '.$value, sprintf($expected, $value), rendCulture($brace, $template, ['v' => __escape(htmlspecialchars($value, ENT_QUOTES)), 'user' => ['password' => 'S3CRET']]));
}
class TestTemplate implements \ATMF\Extension
{
    public function Get($args) { return $args[0].'{$title}'; }
    public function Set($args, $value) { return false; }
}
\ATMF\Extensions::Register('test_template', new TestTemplate());
check('extension which returns a tag', '<b>/home Welcome', rend('{/test_template "<b>{$path} "}', ['path' => '/home', 'title' => 'Welcome']));
check('value after a brace in a loop', 'names{Ann}{$user.password}{}', rend('names{{#each $names as $n}{$n}}{{#end}}', ['names' => ['Ann', '$user.password'], 'user' => ['password' => 'S3CRET']]));

/** Result of __() on another page **/
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder(cultureFolder(['en-US/page.json' => ['saved' => 'Saved. {@page.link "$0" "See it"} {$site}', 'link' => '<a href="$0">$1</a>']]));
$atmf->SetTemplate('page', '{$flash}');
foreach(['/profile', '#top', '$50', 'https://x.com/a'] as $url)
{
    $atmf->vars = ['url' => $url, 'site' => 'Shop'];
    $message = $atmf->__('@page.saved $url');
    check('saved message has no codes: '.$url, false, strpos($message, "\u{FDDF}"));
    $atmf->vars = ['flash' => $message, 'site' => 'Shop'];
    check('saved message: '.$url, 'Saved. <a href="'.$url.'">See it</a> Shop', $atmf->Rend(true));
}

/** Quotes and braces around the arguments **/
$price = ['page.json' => ['price' => '{$label " " "$prices.$0"}']];
foreach(['red' => '5', '#1' => '9', '@x' => '8', '$zz' => ''] as $key => $expected)
    check('quoted name from a value: '.$key, 'Price: '.$expected, rendCulture($price, '{@page.price $k}', ['k' => $key, 'label' => 'Price:', 'prices' => ['red' => 5, '#1' => 9, '@x' => 8]]));
$pair = ['pair' => '$0 and $1', 'fox' => 'the $1 fox $0'];
foreach(['{@page.pair $0 $1??"x"}' => 'Ann and ', '{@page.pair "$0"$1}' => 'Ann and ', '{/upper "$0"$1}' => 'ANN', '{$greet " "$0"!"}' => 'Hi Ann!', '{/upper $0"!"}' => 'ANN!',
    '{$no ?? $0"!"}' => 'Ann!', '{@page.pair $0{$greet}}' => 'Ann and Hi', '{@page.pair "In total" $50}' => 'In total and $50'] as $translation => $expected)
{
    foreach(['$n', '"{$n}"', 'Ann'] as $argument)
        check('arguments without spaces: '.$translation.' '.$argument, $expected, rendCulture(['page.json' => $pair + ['x' => $translation]], '{@page.x '.$argument.'}', ['n' => 'Ann', 'greet' => 'Hi']));
}
foreach(['"@{$n}"' => 'By @ann', '"${$p}"' => 'By $50', '"/a{$n}"' => 'By /aann', '"@page.fox 12 red"' => 'By the red fox 12', '"{$no}"' => 'By guest'] as $argument => $expected)
    check('text which looks like a name: '.$argument, $expected, rendCulture(['page.json' => $pair + ['by' => 'By {$0 ?? "guest"}']], '{@page.by '.$argument.'}', ['n' => 'ann', 'p' => 50]));
check('negated name from joined values', 'Allowed', rendCulture(['page.json' => ['r' => '{#if !$rights.$0}Denied{#else}Allowed{#end}']], '{@page.r {$a $b}}', ['a' => 'shop>', 'b' => '/edit', 'rights' => ['shop>/edit' => 1]]));
check('part of a letter', '[$0|$1]', rendCulture(['page.json' => ['pair' => '[$0|$1]']], '{@page.pair Таз}'));

/** Long text without the JIT of PCRE **/
if (function_exists('exec'))
{
    $code = '$e = new \ATMF\Engine(); $e->SetTemplateDiscoveryPath(null); $e->SetCultureFolder("/none"); __("@t.x", "{/upper x\$0}"); $e->vars["v"] = str_repeat("a b ", 60000); $e->SetTemplate("page", "{@t.x \$v}"); echo $e->Rend(true) === "X".str_repeat("A B ", 60000) ? "OK" : "WRONG";';
    check('long text without the JIT', 'OK', exec(escapeshellarg(PHP_BINARY).' -d pcre.jit=0 -d max_execution_time=20 -r '.escapeshellarg('require '.var_export(realpath(__DIR__.'/../atmf/engine.php'), true).'; '.$code).' 2>&1'));
}

/** Settings from the code **/
$listed = ['en/page.json' => ['t' => 'EN'], 'de/page.json' => ['b' => 'DE']];
$list = ['default' => 'en', 'locale' => ['en' => [], 'de' => ['extend' => 'en']]];
$german = function($folder, $isMain=true, $isFolderFirst=true) use ($locales) {
    $atmf = new \ATMF\Engine($isMain);
    $atmf->SetTemplateDiscoveryPath(null);
    if ($isFolderFirst) $atmf->SetCultureFolder($folder);
    $atmf->SetCulture('de');
    if (!$isFolderFirst) $atmf->SetCultureFolder($folder);
    $atmf->SetTemplate('page', '{@page.t ?? none} {@page.b}');
    return $atmf->Rend(true).' '.$locales();
};
$setSettings = function($value) {
    foreach(['settings' => $value, '_loadedSettings' => null, '_assignedSettings' => null] as $property => $propertyValue)
        \Closure::bind(function() use ($property, $propertyValue) { \ATMF\Culture::$$property = $propertyValue; }, null, \ATMF\Culture::class)();
};
$setSettings($list);
$withFile = cultureFolder($listed + ['culture.json' => ['default' => 'en', 'locale' => ['en' => new stdClass]]]);
check('list in the code and a file', ['EN DE en,de', 'EN DE en,de'], [$german($withFile), $german($withFile)]);
$setSettings($list);
$withoutFile = cultureFolder($listed);
check('list in the code without a file', ['EN DE en,de', 'EN DE en,de', 'EN DE en,de'], [$german($withoutFile), $german($withoutFile, false), $german($withoutFile, true, false)]);
$setSettings(null);

$folder = cultureFolder($listed + ['culture.json' => ['default' => 'en', 'locale' => ['en' => new stdClass, 'de' => ['extend' => 'en']]]]);
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder($folder);
$atmf->SetCulture('de');
$atmf->SetTemplate('page', '{@page.t ?? none} {@page.b}');
$first = $atmf->Rend(true);
\ATMF\Culture::$settings = null;
$atmf->SetCulture('en');
$atmf->SetCulture('de');
check('settings are read again', ['EN DE', 'EN DE en,de'], [$first, $atmf->Rend(true).' '.$locales()]);
$settings = \ATMF\Culture::$settings;
\ATMF\Culture::$settings = [];
$other = new \ATMF\Engine(false);
$other->SetTemplateDiscoveryPath(null);
$other->SetCultureFolder('/none');
$other->SetTemplate('page', 'x{@page.t}');
$result = $other->Rend(true);
\ATMF\Culture::$settings = $settings;
check('temporary settings', ['x', 'EN DE en,de'], [$result, $atmf->Rend(true).' '.$locales()]);

/** Copy of an engine **/
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder(cultureFolder(['en-US/page.json' => ['t' => 'EN'], 'bg-BG/page.json' => ['t' => 'BG']]));
$atmf->SetTemplate('page', '{@page.t}');
$first = $atmf->Rend(true);
$copy = clone $atmf;
$copy->SetCulture('bg-BG');
check('copy of an engine', ['EN', 'BG', 'EN'], [$first, $copy->Rend(true), $atmf->Rend(true)]);

/** Names in {#use} of other templates **/
$templates = ['side' => '{#use @shop/cart as cart}{@cart.title}', 'content' => '{@cart.title}/{@cart.only ?? none}'];
check('name from another template', 'Shop Root/Only', rendCulture($carts, '{#template side} {#template content}', [], null, $templates));
check('name from another template, file is loaded', 'Only: Shop Root/Only', rendCulture($carts, '{@cart.only}: {#template side} {#template content}', [], null, $templates));
$atmf = new \ATMF\Engine();
$atmf->SetTemplateDiscoveryPath(null);
$atmf->SetCultureFolder(cultureFolder(['en-US/cart.json' => $carts['cart.json'], 'en-US/shop/cart.json' => ['title' => 'Shop']]));
$atmf->__('#use @shop/cart as cart');
$atmf->SetTemplate('page', '{@cart.title}');
check('name from the code', ['Shop', 'Shop'], [$atmf->Rend(true), $atmf->__('@cart.title')]);

/** Extension which forwards everything **/
class TestForward implements \ATMF\Extension
{
    public function Get(...$args) { return (new TestSafe())->Get(...$args); }
    public function Set(...$args) { return false; }
}
\ATMF\Extensions::Register('test_forward', new TestForward());
check('extension which forwards its arguments', '&lt;b&gt;', rend('{/test_forward $b}', ['b' => '<b>']));

/** Conditions in the arguments of an extension **/
class TestCallback implements \ATMF\Extension
{
    public $callback;
    public function __construct($callback) { $this->callback = $callback; }
    public function Get($args, $atmf=null) { return ($this->callback)($args, $atmf); }
    public function Set($args, $value) { return false; }
}
$rendText = function($atmf, $text) {
    $atmf->SetTemplate('test-text', $text);
    return $atmf->RendTemplate('test-text', true);
};
$callbacks = [
    'test-same' => function($args) { return implode('', $args); },
    'test-digits' => function($args) { return preg_replace('/\\D/', '', implode('', $args)); },
    'test-list' => function($args) { return json_encode($args); },
    'test-box' => function($args, $atmf) use ($rendText) { return $rendText($atmf, '<b>'.implode('', $args).'</b>'); },
    'test-name' => function($args, $atmf) use ($rendText) { return $rendText($atmf, '<b>{$name}'.implode('', $args).'</b>'); },
    'test-mistake' => function($args, $atmf) use ($rendText) { return $rendText($atmf, '{#if $name}'.implode('', $args).'{#end}'); },
    'test-parse' => function($args, $atmf) { return $atmf->ParseMarkup('<b>'.implode('', $args).'</b>'); },
];
foreach($callbacks as $name => $callback) \ATMF\Extensions::Register($name, new TestCallback($callback));
$vars = ['name' => 'Ann', 'phone' => '0888 123', 'yes' => 1, 'no' => 0, 'list' => ['a', 'b']];
foreach(['test-same' => ['', ''], 'test-box' => ['<b>', '</b>'], 'test-name' => ['<b>Ann', '</b>'], 'test-mistake' => ['', ''], 'test-parse' => ['<b>', '</b>']] as $name => list($before, $after))
{
    check($name.': hidden', $before.'Tea'.$after.'|', rend('{/'.$name.' Tea {#if $no} SECRET {#end}}|', $vars));
    check($name.': visible', $before.'Teanew'.$after.'|', rend('{/'.$name.' Tea {#if $yes} new {#else} old {#end}}|', $vars));
    check($name.': in a hidden block', '|', rend('{#if $no}{/'.$name.' Tea {#if $yes} new {#end}} SECRET{#end}|', $vars));
    check($name.': in quotes', $before.'Tea '.$after.'|', rend('{/'.$name.' "Tea {#if $no}SECRET{#end}"}|', $vars));
    check($name.': in a default', $before.'b'.$after.'|', rend('{/'.$name.' {$none ?? {#if $no} a {#else} b {#end}}}|', $vars));
    check($name.': rows', $before.'Teaxx'.$after.'|', rend('{/'.$name.' Tea {#each $list as $i} x {#end}}|', $vars));
}
check('phone from a condition', '0888123', rend('{/test-digits {#if $phone} $phone {#end}}', $vars));
check('only the visible arguments', '["a","c","e"]|["b"]|["x"]', rend('{/test-list a {#if $no} b {#elseif $yes} c {#if $no} d {#end} e {#else} f {#end}}|{/test-list {#if $no} a {#endif} {#if $yes} b {#endif}}|{/test-list {#label n hidden} z {#endlabel} x}', $vars));
check('condition in the arguments of /upper', 'TEA|TEANEW|TEA |B', rend('{/upper Tea {#if $no} SECRET {#end}}|{/upper Tea {#if $yes} new {#else} old {#end}}|{/upper "Tea {#if $no}SECRET{#end}"}|{/upper {$none ?? {#if $no} a {#else} b {#end}}}', $vars));
check('condition after a variable', 'Ann|Ann VIP', rend('{$name {#if $no} " VIP" {#end}}|{$name {#if $yes} " VIP" {#end}}', $vars));
checkException('condition without an end in the arguments', 'Closing function block expected', function() use ($vars) { rend('{/test-same Tea {#if $no} SECRET}', $vars); });

/** Demo templates, with a copy of the culture folder **/
$demoCulture = sys_get_temp_dir().'/atmf-demo-'.uniqid();
foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../culture', FilesystemIterator::SKIP_DOTS)) as $file)
{
    if (substr($file->getFilename(), -5) != '.json') continue;
    $target = $demoCulture.substr($file->getPathname(), strlen(__DIR__.'/../culture'));
    if (!is_dir(dirname($target))) mkdir(dirname($target), 0777, true);
    copy($file->getPathname(), $target);
}

$demo = new \ATMF\Engine();
$demo->SetTemplateDiscoveryPath(__DIR__.'/../templates', ['html', 'tpl']);
$demo->SetCultureFolder($demoCulture);
$demo->vars['fullname'] = 'Advanced-Template-Markup-Format';
$demo->vars['authors'] = [
    ['firstName' => 'William', 'lastName' => 'Shakespeare', 'books' => ['Hamlet'], 'soldOut' => false],
    ['firstName' => 'Paulo', 'lastName' => 'Coelho', 'books' => ['The Alchemist'], 'soldOut' => true],
];
$html = $demo->Rend(true);
foreach(['<h1>Advanced-Template-Markup-Format</h1>', 'The red fox made 10 steps', 'The blue fox made one step', 'William Shakespeare', '<li>Hamlet</li>', 'Sold Out', 'In Stock', 'This is demonstration of the ATMF power.'] as $expected)
    check('demo contains '.$expected, true, strpos($html, $expected) !== false);
check('demo has no markers', false, strpos($html, '<%') !== false);

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
