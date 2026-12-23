<?php

/**
 * ATMF culture handler. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Culture
{
    static public $settings = null; // The culture.json of the main engine. The others have their own ones, see LoadSettings().
    static private $_loadedSettings = null;
    static private $_assignedSettings = null;

    // Not used any more, every engine has its own translations. They are here for the projects which reset them with reflection.
    static private $_cachedTranslations = [];
    static private $_aliases = [];
    static private $_loadedResources = [];

    static private $_generation = 0;
    static private $_cacheVersion = 2;

    /**
     * Process culture tag
     * @param mixed $sender ATMF engine
     * @param string $tagName Tag name, e.g. @page.title
     * @param array $args Values for $0, $1...
     * @param array $sources The arguments as they are in the template. A tag there is a value and a string is a text.
     * @return mixed
     */
    public static function ProcessTag($sender, $tagName, $args, $sources=[])
    {
        $state = self::GetState($sender);
        $keypath = self::FindKey($sender, substr($tagName, 1));
        if (!isset($state->translations[$keypath])) return null;

        $resource = $state->translations[$keypath];
        $translation = $resource;
        if (is_array($resource))
        {
            $number = isset($args[0]) && is_numeric($args[0]) ? $args[0] + 0 : null;
            if (Plurals::IsPlural($resource))
                $translation = Plurals::Select($resource, $number, $state->cultures[$keypath] ?? $sender->GetCulture());
            else
            {
                $plural = $number !== null && $number != 1;
                $translation = !$plural && isset($resource[1]) ? $resource[1] : ($resource[0] ?? null);
            }
        }

        if ($translation === null || !is_string($translation) && empty($args)) return $translation;

        return self::ReplaceArguments($sender, Tag::ToString($translation), $args, $sources);
    }

    public static function SetTag($sender, $tagName, $args, $value)
    {
        $state = self::GetState($sender);
        $keypath = substr($tagName, 1);
        $state->translations[$keypath] = $value;
        $state->assigned[$keypath] = true;
        unset($state->cultures[$keypath]);
        return true;
    }

    /**
     * Find the real key, e.g. page.title for {@title} after {#use @page}
     */
    private static function FindKey($sender, $keypath)
    {
        $state = self::GetState($sender);
        $parts = explode('.', $keypath, 2);
        $isShort = count($parts) == 1;
        $isAlias = !$isShort && isset($state->codeAliases[$parts[0]]);

        // The names in {#use} of the template are more important than a file with the same name
        if (!$isShort && !isset($state->assigned[$keypath]))
        {
            for($scope = $sender->_scope; $scope !== null; $scope = $sender->_scopes[$scope]['parent'])
            {
                $path = $sender->_scopes[$scope]['aliases'][$parts[0]] ?? null;
                if ($path === null) continue;
                if (isset($state->translations[$path.'.'.$parts[1]])) return $path.'.'.$parts[1];
                $isAlias = true;
            }
        }

        if (isset($state->translations[$keypath])) return $keypath;

        // A name in {#use} of another template doesn't hide the file
        if (!$isShort && !$isAlias)
        {
            self::LoadResource($sender, $keypath);
            if (isset($state->translations[$keypath])) return $keypath;
        }

        foreach(self::GetAliases($sender) as $aliases)
        {
            if (!$isShort)
            {
                if (isset($aliases[$parts[0]])) return $aliases[$parts[0]].'.'.$parts[1];
                continue;
            }

            foreach($aliases as $alias => $path)
            {
                // The files with a name, e.g. {#use @page as p}, are only for the keys with this name
                if ((string)$alias === $path && isset($state->translations[$path.'.'.$keypath])) return $path.'.'.$keypath;
            }
        }

        return $keypath;
    }

    /**
     * The files in {#use}: first the ones of the template itself, then of the templates around it and then all others
     */
    private static function GetAliases($sender)
    {
        $result = [];
        for($scope = $sender->_scope; $scope !== null; $scope = $sender->_scopes[$scope]['parent'])
            $result[] = $sender->_scopes[$scope]['aliases'];

        $result[] = self::GetState($sender)->aliases;
        return $result;
    }

    public static function AddAlias($sender, $alias, $path)
    {
        self::GetState($sender)->aliases[$alias] = $path;
        if ($sender->_scope !== null) $sender->_scopes[$sender->_scope]['aliases'][$alias] = $path;
        else self::GetState($sender)->codeAliases[$alias] = true;

        self::LoadResource($sender, $path);
    }

    /**
     * Forget the translations and the files in {#use}
     * @param mixed $sender ATMF engine. NULL for all engines.
     */
    public static function ResetTranslations($sender=null)
    {
        if ($sender === null)
        {
            self::$_generation++;
            return;
        }

        self::GetState($sender)->Reset();
        foreach($sender->_scopes as $index => $scope) $sender->_scopes[$index]['aliases'] = [];
    }

    private static function GetState($sender)
    {
        if ($sender->_culture === null)
        {
            $sender->_culture = new CultureState();
            $sender->_culture->generation = self::$_generation;
        }

        if ($sender->_culture->generation != self::$_generation)
        {
            $sender->_culture->generation = self::$_generation;
            self::ResetTranslations($sender);
        }

        return $sender->_culture;
    }

    /**
     * Replace $0, $1... in a translation. A value stays only a text there. It can't change the tag around it.
     * @param mixed $sender ATMF engine
     * @param string $text Translation
     * @param array $args Values of the arguments
     * @param array $sources The arguments as they are in the template
     * @return string
     */
    private static function ReplaceArguments($sender, $text, $args, $sources)
    {
        if (strpos($text, '$') === false || empty($args) && strpos($text, '$0') === false) return $text;

        // The next numbers are for arguments which aren't given. A higher one is a price, e.g. $50 or $1.50.
        $count = count($args);
        if (strpos($text, '{') !== false)
        {
            preg_match_all('/\$(\d+)(?!\d|[.,]\d)/', $text, $matches);
            $indexes = array_flip($matches[1]);
            for(; isset($indexes[$count]); $count++);
        }

        $result = '';
        $copiedPos = 0;
        $tail = null; // The last text or value in the result, without the replaced characters
        $word = null; // The last value in the same word, e.g. $0 for $1 in {/upper $0$1}
        $tags = [];     // Every tag in the text
        $openTags = []; // The ones around the current position, NULL for escaped tag
        preg_match_all('/[{}"]|\?\?|\$\d+/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach($matches[0] as list($match, $pos))
        {
            $current = empty($openTags) ? null : $openTags[count($openTags) - 1];
            switch($match)
            {
                case '{':
                    if (isset($text[$pos + 1]) && strpos('$@#/', $text[$pos + 1]) !== false)
                    {
                        $isEscaped = $pos > 0 && $text[$pos - 1] == '\\';
                        $current = $isEscaped ? null : count($tags);
                        if (!$isEscaped)
                        {
                            $isCondition = preg_match('/\G\{#(?:else)?if\s/', $text, $m, 0, $pos) === 1;
                            $tags[] = ['pos' => $pos, 'isQuoted' => false, 'isUnclosed' => false, 'hasDefault' => false, 'isCondition' => $isCondition];
                        }
                    }
                    $openTags[] = $current;
                    continue 2;
                case '}':
                    array_pop($openTags);
                    continue 2;
                case '"':
                    if ($current === null) continue 2;

                    // A quote which isn't closed is ignored by the parser
                    $quoteEnd = $tags[$current]['isQuoted'] ? $pos : Tag::FindClosingQuote($text, $pos);
                    if ($quoteEnd === false || $quoteEnd > Tag::FindClosingBracket($text, $tags[$current]['pos'])) $tags[$current]['isUnclosed'] = true;
                    else $tags[$current]['isQuoted'] = !$tags[$current]['isQuoted'];
                    continue 2;
                case '??':
                    if ($current !== null && !$tags[$current]['isQuoted']) $tags[$current]['hasDefault'] = true;
                    continue 2;
            }

            $endPos = $pos + strlen($match);
            $tag = $current !== null ? $tags[$current] : null;
            if ($tag !== null)
            {
                $before = substr($text, max(0, $pos - 2), min(2, $pos));
                $after = (string)substr($text, $endPos, 3);
            }
            $isQuoted = $tag !== null && $tag['isQuoted'];

            // The longest index has priority, so $10 is not mistaken for $1
            $index = substr($match, 1);
            for($length = strlen($index); $length > 0; $length--)
            {
                $key = substr($index, 0, $length);
                if (array_key_exists($key, $args)) break;
            }

            if ($length > 0) $value = Tag::ToString($args[$key]).substr($index, $length);
            else
            {
                // An argument which isn't given is empty, also in quotes after a variable, e.g. {$name "$1"}. Its number is hidden
                // from the parser, which takes $1 for a price after a text in quotes, e.g. {@page.pair "In total" $1}.
                $isArgument = $tag !== null && !$isQuoted && !$tag['isCondition'] && preg_match('/(?:[\s"}]|\?\?)$/', $before) && preg_match('/^(?:[\s"{}]|\?\?)/', $after);
                $isQuotedArgument = $isQuoted && !$tag['hasDefault'] && $text[$tag['pos'] + 1] == '$' && substr($before, -1) == '"' && substr($after, 0, 1) == '"';
                if (!$isArgument && !$isQuotedArgument || $index >= $count) continue;

                $value = null;
            }

            $literal = substr($text, $copiedPos, $pos - $copiedPos);
            $copiedPos = $endPos;
            if ($literal !== '')
            {
                $result .= $sender->Separator((string)$tail, $literal).$literal;
                $tail = $literal;
                $word = null;
            }

            if ($value === null)
            {
                $result .= $isQuoted ? '' : '$'.Tag::EscapeWord($index, '/\d+/');
                continue;
            }

            if ($tag !== null && $tag['pos'] == $pos - 1)
            {
                // E.g. {$0} for {@page.label "$price"}. A name can be written only in the template, it can't come from a value.
                $source = $sources[$key] ?? null;
                if (is_string($source) && preg_match('/^(?:\$(?!\d)|[@#\/])[^\s"{}]+(?:\s|$)/D', $source))
                {
                    $result .= $value;
                    $tail = null;
                    continue;
                }

                $outer = $openTags[count($openTags) - 2] ?? null;
                $hasDefault = preg_match('/\G\s*\?\?/', $text, $m, 0, $endPos) === 1;
                if (!$hasDefault && ($outer === null || $tags[$outer]['isQuoted']))
                {
                    // The braces are only a text
                    $openTags[count($openTags) - 1] = $outer;
                    $tag = $outer !== null ? $tags[$outer] : null;
                    $isQuoted = $outer !== null;
                }
                elseif ($hasDefault || preg_match('/^[\s}]/', $after))
                {
                    // Tag without a name, which only has a text in it, e.g. {#if {$0}} or {$0 ?? "guest"}
                    $result .= '$ '.Tag::QuoteValue($value);
                    $tail = null;
                    continue;
                }
            }

            $separator = $sender->Separator((string)($word ?? $tail), $value);
            if ($value !== '') $tail = $value;

            if ($isQuoted)
            {
                // Price, e.g. "$$0", and not a name of a variable
                if (substr($result, -1) == '$') $result = substr($result, 0, -1).Tag::EscapeWord('$', '/\$/');
                $value = Tag::EscapeQuotes($value);
            }
            elseif ($tag !== null)
            {
                // The value has to stay a single argument, e.g. {@page.nick $0} or {#if $0 == "admin"}, or a part of a word, e.g. {$prices.$0}
                $isArgument = $tag['isCondition']
                    ? preg_match('/[\s!=<>&|]$/', $before) && preg_match('/^[\s!=<>&|}]/', $after)
                    : preg_match('/(?:[\s"}]|\?\?)$/', $before) && preg_match('/^(?:[\s"{}]|\?\?)/', $after);
                if ($isArgument && !$tag['isUnclosed']) $value = Tag::QuoteValue($value);
                else
                {
                    // Only the names are without marks, see Separator()
                    $isName = preg_match('/(?:^|[\s"{}'.($tag['isCondition'] ? '!=<>&|' : '').'])(?:\$(?!\d)|[@#\/])[^\s"{}]*$/D', substr($text, $tag['pos'] + 1, $pos - $tag['pos'] - 1)) === 1;
                    if ($value !== '') $word = $value;
                    $value = Tag::EscapeWord($isName ? $sender->RemoveMarks($value) : $separator.$value);
                }
                $separator = '';
                $tail = $value;
            }

            $result .= $separator.$value;
        }

        $literal = (string)substr($text, $copiedPos);
        return $result.$sender->Separator((string)$tail, $literal).$literal;
    }

    /**
     * Load the resource file of a key once, even if the file or the key doesn't exist
     * @param mixed $sender ATMF engine
     * @param string $keyname Resource key, e.g. page.title
     */
    private static function LoadResource($sender, $keyname)
    {
        $state = self::GetState($sender);
        $resourcePath = self::ResourcePath($keyname);
        if (isset($state->loaded[$resourcePath])) return;

        $state->loaded[$resourcePath] = true;

        // Translations already in place (e.g. set with __('@page.title', ...)) are kept
        $resources = self::ResolveResources($sender, $keyname, null, $cultures);
        $state->cultures += array_diff_key($cultures, $state->translations);
        $state->translations += $resources;
    }

    /**
     * Get resource file path of a key, e.g. header/master for header/master.title
     * @param string $keyname Resource key
     * @return string Path relative to the culture folder, without extension
     */
    private static function ResourcePath($keyname)
    {
        $keypath = '';
        $divider = '';
        foreach(explode('/', $keyname) as $namespace)
        {
            $keypath .= $divider.explode('.', $namespace)[0];
            $divider = '/';
        }

        return $keypath;
    }

    /**
     * Read the resource file of a key
     * @param mixed $sender ATMF engine
     * @param string $keyname Resource key, e.g. page.title
     * @param string|null $locale Culture. The current one by default.
     * @return array All resources in the file, e.g. ['page.title' => 'Welcome', ...]
     */
    public static function ResolveCultureResource($sender, $keyname, $locale=null)
    {
        return self::ResolveResources($sender, $keyname, $locale, $cultures);
    }

    /**
     * @param array $cultures (Result) The cultures of the named plurals. A text in English is still in English when
     * the page in another language uses it for its missing translations.
     * @param array $extended The cultures which extend this one
     */
    private static function ResolveResources($sender, $keyname, $locale, &$cultures, $extended=[])
    {
        $settings = self::LoadSettings($sender);

        $cultures = [];
        $cultureResources = [];
        $localePath = (string)($locale ?? $sender->GetCulture());

        $localeData = $settings['locale'] ?? [];
        $default = $settings['default'] ?? '';
        $defaultLang = $localeData[$default] ?? [];
        // Without locale settings (culture.json), the culture folder is used as it is
        $langCode = isset($localeData[$localePath]) || empty($localeData) ? $localePath : $default;
        $lang = $localeData[$localePath] ?? $defaultLang;
        if (!isset($localeData[$langCode]) && !self::IsFolderName($langCode)) return [];

        // The cultures may extend each other in a circle
        $extended[$langCode] = true;
        $extend = $lang['extend'] ?? null;
        if (is_string($extend) && isset($localeData[$extend]) && !isset($extended[$extend]))
            $cultureResources = self::ResolveResources($sender, $keyname, $extend, $cultures, $extended);

        $keypath = self::ResourcePath($keyname);
        $translations = self::LoadJson($sender->GetCultureFolder().'/'.$langCode.'/'.$keypath) ?? [];

        foreach($translations as $key => $value)
        {
            $cultureResources[$keypath.'.'.$key] = $value;
            if (is_array($value) && Plurals::IsPlural($value)) $cultures[$keypath.'.'.$key] = $langCode;
        }

        return $cultureResources;
    }

    /**
     * Check if a culture can be set
     * @param mixed $sender ATMF engine
     * @param string $culture Culture to check
     * @return bool
     */
    public static function IsAllowed($sender, $culture)
    {
        $locales = self::LoadSettings($sender)['locale'] ?? [];
        return empty($locales) ? self::IsFolderName($culture) : isset($locales[$culture]);
    }

    /**
     * The culture is a name of a folder, so it can't lead to another one, e.g. ../uploads
     */
    private static function IsFolderName($culture)
    {
        return preg_match('/^[\p{L}\p{N}_](?:[\p{L}\p{M}\p{N}_.@+ -]*[\p{L}\p{M}\p{N}_])?$/Du', $culture) === 1;
    }

    /**
     * Load JSON file, through its PHP cache
     * @param string $path File path without extension
     * @return array|null NULL if the file doesn't exist
     */
    private static function LoadJson($path)
    {
        $jsonFile = $path.'.json';
        $cacheFile = $path.'.cache.php';
        $signature = null;
        $data = is_file($cacheFile) ? self::ReadCache($cacheFile, $signature) : null;
        if (!is_file($jsonFile)) return $data;

        // The dates of the files aren't enough, e.g. an update may bring a newer file with an older date
        $json = (string)file_get_contents($jsonFile);
        $newSignature = [self::$_cacheVersion, md5($json)];
        if ($data !== null && $signature === $newSignature) return $data;

        $error = null;
        $translations = self::ParseJson($json, $error);
        if ($translations === null)
        {
            // The last good version is better than a page without texts
            Engine::Warn('ATMF Error: Wrong JSON in '.$jsonFile.'! '.$error);
            return $data ?? [];
        }

        self::WriteCache($cacheFile, $translations, $newSignature);

        // Same values as the cache would return, even if it can't be written
        return self::Normalize($translations);
    }

    private static function ParseJson($json, &$error)
    {
        if (strncmp($json, "\u{FEFF}", 3) === 0) $json = substr($json, 3); // Some editors add it to the UTF-8 files

        $data = json_decode($json);
        if (is_array($data) || is_object($data)) return $data;

        $error = json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'There must be an object with texts';
        return null;
    }

    private static function ReadCache($cacheFile, &$signature)
    {
        $signature = null; // There isn't one in the files from the older versions
        try
        {
            $data = include($cacheFile);
        }
        catch (\ParseError $e)
        {
            // E.g. after a conflict in git. If there's a JSON file, it's written again.
            Engine::Warn('ATMF Error: Wrong PHP in '.$cacheFile.'! '.$e->getMessage());
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Write the PHP cache of a JSON file. The signature is only a variable in it, so the older versions can still read it.
     */
    private static function WriteCache($cacheFile, $translations, $signature)
    {
        $phpCache = '<?php'."\n".
            '$signature = ['.implode(', ', array_map(function($value) { return var_export($value, true); }, $signature)).'];'."\n".
            'return '.trim(self::Export($translations), ", \n").";";

        // Write through a temporary file, so concurrent requests never include a partial cache
        $tmpFile = $cacheFile.'.'.uniqid('', true).'.tmp';
        if (@file_put_contents($tmpFile, $phpCache) !== false && @rename($tmpFile, $cacheFile))
        {
            if (function_exists('opcache_invalidate')) @opcache_invalidate($cacheFile, true);
        }
        else @unlink($tmpFile);
    }

    private static function Export($value, $level=0) {
        $phpCache = '';
        $prefix = str_repeat("\t", $level);
        if (is_array($value) || is_object($value)) {
            $isPlural = Plurals::IsPlural(is_object($value) ? get_object_vars($value) : $value);
            $phpCache .= "[\n";
            foreach($value as $k => $v) {
                $phpCache .= $prefix;
                if (is_object($value)) $phpCache .= var_export((string)$k, true)." => ";
                $phpCache .= $isPlural && $v === null ? "null,\n" : self::Export($v, $level + 1);
            }
            $phpCache .= $prefix."],\n";
        }
        else $phpCache .= var_export((string)$value, true).",\n";

        return $phpCache;
    }

    private static function Normalize($value) {
        if (!is_array($value) && !is_object($value))
            return (string)$value;

        // A form of a named plural may be missing
        $isPlural = Plurals::IsPlural(is_object($value) ? get_object_vars($value) : $value);

        $result = [];
        foreach($value as $k => $v) {
            $result[$k] = $isPlural && $v === null ? null : self::Normalize($v);
        }

        return $result;
    }

    /**
     * Load the settings (culture.json) of an engine
     * @param mixed $sender ATMF engine
     * @return array|null
     */
    public static function LoadSettings($sender)
    {
        $state = self::GetState($sender);
        $isMain = $sender === Engine::$latestInstance || Engine::$latestInstance === null;
        $isChanged = self::$settings !== self::$_loadedSettings; // From the code of the project

        // A list from the code, which was there before the first file, is used instead of the file
        if (self::$settings === null || $isChanged && (self::$_loadedSettings === null || self::$_assignedSettings !== null))
            self::$_assignedSettings = self::$settings;

        if ($isMain && $isChanged)
        {
            $state->hasSettings = self::$settings !== null; // NULL is for reading the file again
            $state->settings = self::$settings;
        }
        if (!$state->hasSettings)
        {
            $state->hasSettings = true;
            $state->settings = ($isMain ? self::$_assignedSettings : null) ?? self::LoadJson($sender->GetCultureFolder() . '/culture')
                ?? ($isChanged ? self::$settings : null) ?? self::$_assignedSettings;
        }

        // Another engine, e.g. for the emails, doesn't replace the settings of the page
        if ($isMain || self::$settings === null) self::$settings = self::$_loadedSettings = $state->settings;

        return $state->settings;
    }
}

/**
 * Translations and settings of a single engine
 */
class CultureState
{
    public $settings = null;
    public $hasSettings = false;
    public $generation = 0;

    public $translations = [];
    public $cultures = []; // The cultures of the named plurals, see Plurals::Select()
    public $assigned = []; // The keys which are set with __('@page.title', ...)
    public $loaded = [];   // The files which are already read
    public $codeAliases = []; // The ones which are from the code, e.g. __('#use @page as p')
    public $aliases = [];  // The files of all {#use} tags by alias, in order of appearance

    public function Reset()
    {
        $this->translations = [];
        $this->cultures = [];
        $this->assigned = [];
        $this->loaded = [];
        $this->aliases = [];
        $this->codeAliases = [];
    }
}
