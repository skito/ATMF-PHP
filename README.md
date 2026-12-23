# ATMF-PHP [![Tweet](https://img.shields.io/twitter/url/http/shields.io.svg?style=social)](https://twitter.com/intent/tweet?text=Build%20complex%20localized%20%23PHP%20web%20solutions%20with%20%23ATMF%0A%0A&url=https://github.com/skito/ATMF-PHP)

__PHP support for ATMF (Advanced-Template-Markup-Format)__

![PHP 8.0 or greater](https://img.shields.io/badge/php-%3E%3D8.0-blue)
![Production ready](https://img.shields.io/badge/production-ready-green)
![Coverage 100%](https://img.shields.io/badge/coverage-100%25-green)

![Cover](cover.png)
 
# More about ATMF
Full specificaiton of the format is [available here](https://github.com/skito/ATMF)

# Setup
Copy the ``atmf`` folder in your project and then simply include the ``engine.php`` file.
```php
<?php
require_once(__DIR__.'/atmf/engine.php');
$atmf = new \ATMF\Engine();
// ...
$atmf->Rend();
```

With Composer there's nothing to include. Until the package is published in Packagist, add the repository first:
```bash
composer config repositories.atmf vcs https://github.com/skito/ATMF-PHP
composer require skito/atmf-php:dev-main
```
The global selector ``__()`` is available after the first ``new \ATMF\Engine()``. If your framework already has a function with this name, use ``$atmf->__()`` instead.

# Usage Back-End
__Global selector ``__()``__

```php
<?php

// Assign some templates
__('#template master', file_get_contents('./templates/master.html'));
__('#template page', file_get_contents('./templates/template.html'));

// Assign variables
__('$fullname', 'Advanced-Template-Markup-Format');
__('$shortname', 'ATMF');
__('$pagetitle', '{$fullname " (" $shortname ")"}');
__('$slogan', 'Cultural made easy!');
__('$userData', __escape('{$crossScripting}'));

// Clear a variable. Only with the global selector, $atmf->__('$slogan', null) reads it.
__('$slogan', null);
```

__Native__
```php
<?php

$atmf->vars['slogan'] = 'Cultural made easy!';
$atmf->SetTemplate('header', file_get_contents('./templates/header.html'));
```

__Read variables and translations__
```php
__('$fullname'); //Output: Advanced-Template-Markup-Format
__('$pagetitle'); //Output: {$fullname " (" $shortname ")"} - the value as it is, its tags are replaced on the page
__('@page.theFox 12 red'); //Output: the red fox made 12 steps
```

__Configuration Options__
```php
$atmf->SetCultureFolder(__DIR__.'/culture'); //Default: culture
$atmf->SetCulture('bg-BG'); // Default: en-US
$atmf->SetTemplateDiscoveryPath(__DIR__.'/templates', ['tpl', 'html']); // Default: templates
$atmf->allowGlobals = true; // Default: FALSE. Be careful with that if set it to TRUE!
```

__Errors__

When the page can't be rendered, e.g. its main template is missing or a bracket isn't closed, the engine throws ``\ATMF\Exception``:
```php
try {
    $html = $atmf->Rend(true); // TRUE returns the result instead of printing it
}
catch (\ATMF\Exception $e) {
    error_log($e->getMessage());
}
```
Smaller problems don't stop the page. A wrong condition, a broken culture file or an array with names printed as a text raises a PHP warning (``E_USER_WARNING``), so look for ``ATMF`` in your PHP log. A ``{#template}`` with a name which doesn't exist prints nothing.

# Cultures
Every culture is a folder with JSON files:
```
culture/
    culture.json
    en-US/
        page.json
        shop/cart.json
    bg-BG/
        page.json
```
``{@page.title}`` is the key ``title`` of ``page.json`` and ``{@shop/cart.title}`` is the key ``title`` of ``shop/cart.json``.
```json
{
    "title": "ATMF demo",
    "theFox": ["the $1 fox made $0 steps", "the $1 fox made one step"],
    "stock": "{#if $0 > 5}In stock{#elseif $0 > 0}Only $0 left{#else}Sold out{#end}"
}
```
``$0``, ``$1``... are the values after the name, e.g. ``{@page.theFox 10 red}``. All tags of the templates can be used in the translations too.

__Settings - culture.json__

The file is optional. Without it every folder can be used as a culture, if its name has only letters, digits, spaces and ``. _ @ + -``.
```json
{
    "default": "en-US",
    "locale": {
        "en-US": {},
        "bg-BG": { "extend": "en-US" }
    }
}
```

| Setting | Description |
|---|---|
| ``default`` | The culture used instead of the ones which aren't in the list |
| ``locale`` | The supported cultures. You can add your own settings for each of them, e.g. a name |
| ``extend`` | Another culture for the missing translations. Here the page in Bulgarian shows the English text if there's no translation |

```php
$culture = $_GET['culture'] ?? '';
$atmf->IsSupportedCulture($culture); // TRUE or FALSE
$atmf->IsSupportedCulture($culture, true); // The same, but $culture becomes the default one if it's not supported
$atmf->SetCulture($culture);
```
Set the culture before the templates. When it's changed, the translations and the files from ``{#use}`` are cleared.

__Plurals__

Write a list: the first text is for many, the second one is for a single item. Many languages need more than two. Then give the forms by name, and the right one is chosen by the rules of the language. With this file in the folder ``pl-PL``, ``{@page.files 22}`` is ``22 pliki``:
```json
{
    "files": {
        "one": "$0 plik",
        "few": "$0 pliki",
        "many": "$0 plików"
    }
}
```

| Languages | Forms |
|---|---|
| English, German, Bulgarian, Greek, Spanish, Italian, French | ``one``, ``other`` |
| Polish, Russian, Ukrainian | ``one``, ``few``, ``many`` |
| Czech, Slovak, Romanian, Serbian, Croatian, Lithuanian | ``one``, ``few``, ``other`` |
| Slovenian | ``one``, ``two``, ``few``, ``other`` |
| Arabic | ``zero``, ``one``, ``two``, ``few``, ``many``, ``other`` |
| Chinese, Japanese, Korean | ``other`` |

The language is the first part of the culture, e.g. ``pl`` in ``pl-PL``. The other languages, and the forms for numbers such as 1.5, are in [the list of Unicode](https://www.unicode.org/cldr/charts/latest/supplemental/language_plural_rules.html).

- Write ``$0`` in ``one`` too. It's not only for 1: in Russian it's also for 21 and 31, in French also for 0.
- The first value chooses the form, so give the number first and not formatted. To show ``1,000`` give both, ``{@page.files 1000 "1,000"}``, and write ``$1`` in the text.
- ``other`` is shown when the right form is missing, then ``many``. One of the two is always needed, and names which aren't in the table don't work.
- ``zero`` can be added in every language for a special text, e.g. ``"zero": "No files"``. Only in Latvian it's also for 10, 11, 20 and more, so write ``$0`` there.
- Without a number the text is ``one``, the same as in a list.
- The lists work in every language as before. In English ``["$0 items", "One item"]`` is the same as ``{ "one": "One item", "other": "$0 items" }``.

__Cache__

The engine writes a PHP copy next to every JSON file, e.g. ``page.cache.php``, and updates it when the JSON is changed. If the folder isn't writable, the JSON is read every time. Don't let visitors upload files in the culture folder.

# Usage Front-End (templates)
__Variables__
```html
<h1>{$pageTitle}</h1>
```

__Language resources__
```html
<h1>{@page.title}</h1>
<h1>{@page.theFox 10 red}</h1>
```

__Functions - #each #if #elseif #else #end__
```html
<table style="min-width:500px" cellspacing="10">
    <tr style="font-weight:bold">
        <td>Author Name</td>
        <td>Books</td>
        <td>Sold Out</td>
    </tr>
    {#each $authors as $author}
        <tr>
            <td>
                {$author.firstName " " $author.lastName}
            </td>
            <td>
                <ul>
                {#each $author.books as $book}
                    <li>{$book}</li>
                {#end}
                </ul>
            </td>
            <td>
                {#if $author.soldOut}
                    <span style="color:red">Sold out</span>
                {#else}
                    <span style="color:green">In stock</span>
                {#end}
            </td>
        </tr>
    {#end}
</table>
```

``{#each}`` works for arrays, with or without names, and for objects such as the ones from ``json_decode()``. ``{$author.phone}`` is always the phone of this author. If there isn't one, it's empty, even if the page has its own ``$author``.

__Conditions - #elseif, comparisons, ! && ||__
```html
{#if $cart.total >= 100}
    Free shipping
{#elseif $cart.total >= 50}
    Shipping: {$reducedShippingPrice}
{#else}
    Shipping: {$shippingPrice}
{#end}

{#if $user.role == "admin" || $user.role == editor}...{#end}
{#if $stock > 0 && !$discontinued}...{#end}
{#if $items > 3}...{#end} <!-- Arrays are compared by the number of items -->
{#if {/my-extension} != ""}...{#end}
```
Supported operators are ``==``, ``!=``, ``>``, ``<``, ``>=`` and ``<=``. Operands can be variables, language resources, extensions, ``{...}`` blocks, numbers, ``true``, ``false``, ``null`` and text. Use double quotes for text with spaces or special characters. ``&&`` takes precedence over ``||``. Operands without ``&&`` or ``||`` between them are joined with ``&&``.

| Without a comparison | Shows the block when |
|---|---|
| ``{#if $a}`` | the variable has a value. ``0``, ``"0"``, ``""``, ``false``, ``null``, empty arrays and not assigned variables count as empty |
| ``{#if !$a}`` | the variable is empty |
| ``{#if @page.title}`` | the translation exists |

Parentheses, single quotes and calculations aren't supported there. If something is wrong in a condition, there's a PHP warning and the condition is false.

__Templates - #template #label #use__

| Tag | Description |
|---|---|
| ``{#template shop/footer}`` | Another template, here ``templates/shop/footer.html`` |
| ``{#template {$view ?? home}}`` | A template with a name from a variable |
| ``{#label price}`` ... ``{#endlabel}`` | Gives a name to a part of the template |
| ``{#label price hidden}`` ... ``{#endlabel}`` | The same, but the part is visible only when it's requested by name |
| ``{#template product price}`` | Only the part ``price`` of the template ``product`` |
| ``{#use @shop/cart}`` | Allows ``{@title}`` instead of ``{@shop/cart.title}`` |
| ``{#use @shop/cart as text}`` | Allows ``{@text.title}`` instead of ``{@shop/cart.title}`` |

The templates are loaded from the folder of ``SetTemplateDiscoveryPath()``, unless you assign them with ``SetTemplate()``. The page starts with the template ``master`` or, if there isn't one, with ``page``. All templates share the same variables, also the ones of ``{#each}`` around them.

Write ``{#use}`` in every template which needs it. If several files have the same key, the first ``{#use}`` of the template has priority. A key which none of them has is also searched in the files of the templates around it and of the ones already shown before it. A template doesn't see the files of the templates included in it, so the ``master`` needs its own ``{#use}``.

__Extensions__
```html
<h1>Today date is {/date "M d, Y"}</h1>
```

__Default values with ??__
```html
<h1>{@welcome ?? Welcome}</h1>
<span>{$totalSum ?? 5}</span>
<div>{/my-extension ?? "No results"}</div>
<div>{$nickname ?? $firstName ?? "Guest"}</div>
<div>{$title ?? "Dear " $firstName}</div>
<div>{$question "??"}</div> <!-- Quotes escape the operator -->
```
The default is used when the value on the left renders empty - not set, ``null``, empty string, ``false`` or empty array. Zero is a value. Everything left of ``??`` is the value, including the appended arguments. Everything right of it is the default, appended the same way. Use ``{...}`` to apply a default to a nested tag only, e.g. ``{/upper {$name ?? "guest"}}``.

__Escaping with backslash__
```html
<h1>\{@page.title}</h1>
```

Full demo available at ``index.php`` and the ``templates`` folder

# Integrated Extensions
| Extension | Example | Output |
|---|---|---|
| ``/date`` | ``{/date "M d, Y"}`` | Current date, using the [PHP date formats](https://www.php.net/manual/en/datetime.format.php) |
| | ``{/date "M d, Y" $timestamp}`` | Date of a unix timestamp (in seconds) |
| ``/upper`` ``/lower`` | ``{/upper $name}`` | ``JOHN`` |
| ``/ucfirst`` ``/lcfirst`` | ``{/ucfirst $name}`` | ``John`` |
| ``/sum`` ``/sub`` | ``{/sum $price 5}`` | ``25`` |
| ``/multiply`` ``/divide`` | ``{/multiply $price $quantity}`` | ``60`` |
| ``/json_encode`` | ``{/json_encode $items}`` | ``["Pen","Book"]``. With ``unicode`` at the end the letters aren't escaped |
| ``/json_encode_base64`` | ``{/json_encode_base64 $items}`` | The same in base64 |
| ``/base64_encode`` | ``{/base64_encode $text}`` | Text in base64. With ``trim`` at the end it's without ``=`` |
| ``/urlencode`` | ``<a href="?q={/urlencode $text}">`` | Text for the address of a link |

The extensions can be nested: ``{/sum {/multiply $price $quantity} 5}``. The math has no result for a text or for division by zero, so you can use a default value: ``{/divide $total $count ?? 0}``. The result has up to 10 digits after the decimal point.

# Safe Output
The values are placed in the page as they are, so they can contain HTML and even ATMF tags. Escape everything typed by your users before you assign it. ``__escape()`` takes care only of the ATMF tags, not of the HTML, and it's always the last one:
```php
__('$comment', __escape(htmlspecialchars($userInput, ENT_QUOTES)));
```
- Always write quotes around the values of the attributes, e.g. ``<p title="{$comment}">``.
- Inside ``<script>`` use only ``/json_encode``, without quotes around it and with the original value: ``<script>var comment = {/json_encode $originalComment};</script>``.
- A condition compares the escaped text, so ``{#if $name == "Tom & Jerry"}`` isn't true for an escaped name. Compare the original text in your code and assign the result to another variable.
- Use a link typed by your users only if it starts with ``https://``. Escaping doesn't stop the ``javascript:`` links.
- Don't use a value typed by your users as a part of a name, e.g. ``{$prices.$0}`` in a translation or ``{#template $name}``, unless it's one of the values you know. It may show another variable or template.
- If your users write HTML, clean it first and then use ``__escape()``.

# Custom Extensions
You can make your own custom extensions by exending the ``\ATMF\Extension`` interface.

```php
<?php
class MyCustomExtension implements \ATMF\Extension
{
    public $str = "My custom extension";
    public function __construct() {}
    
    public function Get($args) 
    {
        return $this->str;
    }
    
    public function Set($args, $value) 
    {
        $this->str = $value;
    }
}
\ATMF\Extensions::Register('mycustom', new MyCustomExtension());
```

The template:
```html
<div>
    <span>{/mycustom}</span> <!-- OUTPUT: My custom extension -->
</div>
```

The backend:
```php
<?php
__('/mycustom') // Returns "My custom extension"
__('/mycustom', 'Another custom value') // Change the value
__('/mycustom') // Returns "Another custom value"
```

The arguments are ready to use: the tags inside them are already replaced. If the extension needs the engine, declare a second argument with ``null`` by default: ``Get($args, $atmf=null)``. An extension with the name of an integrated one replaces it.

For more advanced example with arguments check the date core extension inside ``atmf/ext/dates.php``

# Tests
The tests need only PHP: ``php tests/run.php``. With Docker they run on PHP 8.0 - 8.5: ``sh tests/run-all.sh``.
