<?php

/**
 * ATMF tags handler. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Tag
{
    public $name;
    public $args;
    public $defaults;
    public $text = null; // The source of a word which is a tag only if there is such extension, e.g. /terms

    // The characters of a value which would end the word or the quotes around it are replaced with their codes between
    // two of these Unicode noncharacters, until the tag is parsed. There's a random part too, so a value can't contain it.
    const CODE_MARK = "\u{FDDF}";
    private static $_codeStart = null;

    private static $_cache = [];
    private static $_cacheLimit = 4096;
    private static $_conditionTags = ['#if', '#elseif'];
    private static $_nonResolvingTags = ['#use', '#each'];
    private static $_wordCharacters = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.$@#/_-!|&';

    /**
     * Constructor
     * @param string $name Tag name, e.g. $var, @resource, #function or /extension
     * @param array $args Tag arguments
     * @param array $defaults Fallback expressions, as set with the ?? operator
     */
    function __construct($name='', $args=[], $defaults=[]) {
        $this->name = $name;
        $this->args = $args;
        $this->defaults = $defaults;
    }

    private function BuildArgValues($sender, $isFinal=false, &$hasBrace=false)
    {
        $prefix = $this->name[0] ?? '';
        $argValues = [];
        $hasBlocks = false;
        foreach($this->args as $arg)
        {
            // The extensions work with the final text, e.g. {/upper {@page.title}} where the title has other tags
            $value = self::BuildArg($sender, $arg, $prefix == '/' || $isFinal && $prefix == '$');

            // The extensions and the functions need the text only
            if (is_string($value) && ($prefix == '/' || $prefix == '#'))
            {
                $text = $sender->RemoveMarks($value);
                if ($text !== $value && strpos($value, '{'.$sender->Mark('close')) !== false) $hasBrace = true;
                $value = $text;

                if ($prefix == '/')
                {
                    if ($arg instanceof Tag && $arg->name[0] == '#') $hasBlocks = true;
                    else $value = $sender->ResolveBlocks($value);
                }
            }

            $argValues[] = $value;
        }

        return $hasBlocks ? $this->ResolveArgBlocks($sender, $argValues) : $argValues;
    }

    /**
     * Only the visible arguments of an extension, e.g. {/upper Tea {#if $isNew} new {#end}}
     */
    private function ResolveArgBlocks($sender, $argValues)
    {
        $result = [];
        $blocks = []; // Whether the open ones are shown
        $showMark = $sender->Mark('show');
        foreach($this->args as $index => $arg)
        {
            $value = $argValues[$index];
            switch($arg instanceof Tag ? $arg->name : '')
            {
                case '#each':
                    return $argValues; // The rows are shown later on the page
                case '#end':
                case '#endif':
                case '#endlabel':
                case '#else':
                case '#elseif':
                    if (empty($blocks)) return $argValues;
                    array_pop($blocks);
                    if (strpos($arg->name, '#end') === 0) break;
                    // The next branch starts here
                case '#if':
                case '#label':
                    $blocks[] = substr($value, -strlen($showMark)) === $showMark;
                    break;
                default:
                    if (!in_array(false, $blocks, true)) $result[] = $value;
            }
        }

        return empty($blocks) ? $result : $argValues;
    }

    private static function BuildArg($sender, $arg, $isFinal)
    {
        if ($arg instanceof Tag) return $arg->Build($sender, $isFinal);
        if ($isFinal) return self::BuildText($sender, $arg instanceof Literal ? $arg->source : $arg);
        return $arg instanceof Literal ? $arg->value : $arg;
    }

    /**
     * (For internal use) Build a quoted text, including the tags in it, e.g. "Hello, {$name}"
     * @param mixed $sender ATMF engine
     * @param string $text Text without the quotes
     * @return string
     */
    public static function BuildText($sender, $text)
    {
        // The tags are replaced before the values from the page are decoded, so the values are only a text
        $text = self::ParseQuotes($sender->ParseNestedMarkup($text, 'scope'));
        return $text instanceof Literal ? $text->value : $text;
    }

    private function BuildValue($sender, $isFinal)
    {
        // The values in a condition are read one by one, until the result is known
        if (in_array($this->name, self::$_conditionTags, true))
            return Functions::ProcessTag($sender, $this->name, $this->args);

        $value = '';
        $argValues = $this->BuildArgValues($sender, $isFinal, $hasBrace);
        switch($this->name[0] ?? '')
        {
            case '$':
                return Variables::ProcessTag($sender, $this->name, $argValues);
            case '/':
                if ($this->text !== null && Extensions::GetByName(substr($this->name, 1)) === null) return $this->text;
                $value = Extensions::ProcessTag($sender, $this->name, $argValues, $this);

                // There's a value directly after a brace in the arguments, e.g. {/upper "x {{$name}}"}. It's still only a text.
                return $hasBrace && is_string($value) ? preg_replace('/\{(?=[$@#\/])/', '{'.$sender->Mark('close'), $value) : $value;
            case '@':
                $value = Culture::ProcessTag($sender, $this->name, $argValues, $this->args);
                break;
            case '#':
                $value = Functions::ProcessTag($sender, $this->name, $argValues);
                break;
        }

        return $isFinal && is_string($value) ? $sender->ParseNestedMarkup($value, 'scope') : $value;
    }

    /**
     * Build fallback expression. Values are appended, just like the variable arguments.
     */
    private function BuildExpression($sender, $args, $isFinal)
    {
        $values = [];
        foreach($args as $arg) $values[] = self::BuildArg($sender, $arg, $isFinal);

        // Single value keeps its type, e.g. an array passed to an extension
        return count($values) == 1 ? $values[0] : Variables::Join($sender, $values);
    }

    /**
     * Build the value of the tag
     * @param mixed $sender ATMF engine
     * @param bool $isFinal Whether to build also the tags in the text, e.g. in a translation. The page does it later, but the
     * extensions and the comparisons need it at once. The tags in the value of a variable stay as they are, because
     * it may come from a visitor and go to e.g. {/json_encode $data}.
     * @return mixed
     */
    public function Build($sender, $isFinal=false)
    {
        $value = $this->BuildValue($sender, $isFinal);

        // Default operator, e.g. {$var ?? "default"}
        foreach($this->defaults as $default)
        {
            if (!self::IsEmpty($value)) break;
            $value = $this->BuildExpression($sender, $default, $isFinal);
        }

        return $value;
    }

    public function Set($sender, $value)
    {
        $argValues = $this->BuildArgValues($sender);
        switch(substr($this->name, 0, 1))
        {
            case '$':
                return Variables::SetTag($sender, $this->name, $argValues, $value);
            case '@':
                return Culture::SetTag($sender, $this->name, $argValues, $value);
            case '#':
                return Functions::SetTag($sender, $this->name, $argValues, $value);
            case '/':
                return Extensions::SetTag($sender, $this->name, $argValues, $value);
        }

        return false;
    }

    /**
     * Check whether a value is empty for the ?? operator
     * @param mixed $value Value to check
     * @return bool TRUE for NULL, empty string, FALSE or empty list. Zero is not empty.
     */
    public static function IsEmpty($value)
    {
        return $value === null || $value === '' || $value === false || Variables::Count($value) === 0;
    }

    /**
     * Convert value to string for the output, without errors
     * @param mixed $value Value to convert
     * @return string
     */
    public static function ToString($value)
    {
        if (is_array($value))
        {
            // Lists only, the names of the other values would be lost
            if (count(array_filter(array_keys($value), 'is_string')) == 0)
                return implode(',', array_map([self::class, 'ToString'], $value));

            Engine::Warn('ATMF Warning: An array with names can\'t be printed as a text. Use {$name.key} or {#each}.');
            return '';
        }

        if (is_object($value) && !method_exists($value, '__toString'))
        {
            Engine::Warn('ATMF Warning: An object of '.get_class($value).' can\'t be printed as a text. Use {$name.key} or {#each}.');
            return '';
        }

        return (string)$value;
    }

    public static function ParseStr($str='')
    {
        if (!is_string($str) || strlen($str) < 2 || !in_array(substr($str, 0, 1), ['#','$','@', '/']))
            return null;

        // Usually there's a long text from the page in it, which won't be repeated
        if (strlen($str) > 1000) return self::Parse($str);

        // Parsed tags are immutable, so the same markup (e.g. inside #each) is parsed once
        if (isset(self::$_cache[$str]))
            return self::$_cache[$str];

        if (count(self::$_cache) >= self::$_cacheLimit)
            self::$_cache = [];

        return self::$_cache[$str] = self::Parse($str);
    }

    private static function Parse($str)
    {
        // The name ends with the first whitespace or ?? operator
        preg_match('/^\S(?:\?(?!\?)|[^\s?]++)*+/', $str, $match);

        $tag = new Tag(self::UnescapeWord($match[0]));
        $pos = strlen($match[0]);
        $length = strlen($str);
        if (in_array($tag->name, self::$_conditionTags, true))
        {
            $tag->args = Conditions::Parse($str, $pos);
            return $tag;
        }

        $type = substr($tag->name, 0, 1);
        $resolve = !in_array($tag->name, self::$_nonResolvingTags, true);

        // Arguments, followed by the fallback expressions of the ?? operator
        $segments = [[]];
        $segment = 0;
        $isAfterBlock = false; // The previous argument is a nested tag or a quoted text
        while($pos < $length)
        {
            $char = $str[$pos];

            // Nested tag, e.g. {@page.hello {$name}}
            if ($char == '{' && ($endPos = self::FindClosingBracket($str, $pos)) !== false)
            {
                $segments[$segment][] = self::ParseStr(substr($str, $pos + 1, $endPos - $pos - 1)) ?? '';
                $pos = $endPos + 1;
                $isAfterBlock = true;
                continue;
            }

            // Quoted text, e.g. {@page.hello "John Smith"}
            if ($char == '"' && ($endPos = self::FindClosingQuote($str, $pos)) !== false)
            {
                $source = substr($str, $pos + 1, $endPos - $pos - 1);
                $text = self::ParseQuotes($source);

                // Quoted variable, e.g. {$firstName "$lastName"}, but not a price, e.g. {$label "$50"}
                $isVariable = $type == '$' && $segment == 0 && preg_match('/^\$(?!\x{EF}\x{B7}\x{9F})\D/', $source);
                $segments[$segment][] = $isVariable ? new Tag(is_string($text) ? $text : $text->value) : $text;
                $pos = $endPos + 1;
                $isAfterBlock = true;
                continue;
            }

            // Default value, e.g. {$name ?? "Guest"}
            $isOperator = $type != '#' && substr($str, $pos, 2) == '??';
            if ($isOperator)
            {
                $segments[++$segment] = [];
                $pos += 2;
                $isAfterBlock = false;
                continue;
            }

            // Word, e.g. {@page.hello John} or {@page.hello $name}
            $wordEnd = self::FindWordEnd($str, $pos);
            if ($wordEnd > $pos)
            {
                $word = substr($str, $pos, $wordEnd - $pos);
                $pos = $wordEnd + strspn($str, " \t\n\r\v\f", $wordEnd);
                $isOperator = $type != '#' && substr($str, $pos, 2) == '??';
                if ($pos === $wordEnd && $pos < $length && !$isOperator) continue; // Only a part of a word, e.g. "a" in "a,b"

                $segments[$segment][] = self::ParseWord($word, $type, $resolve, $isAfterBlock);
                $isAfterBlock = false;
                continue;
            }

            $pos++;
        }

        $tag->args = array_shift($segments);
        $tag->defaults = $segments;

        return $tag;
    }

    /**
     * Find the end of a word. A long one has too many codes for a pattern without the JIT of PCRE.
     * @return int The same position if there isn't a word
     */
    private static function FindWordEnd($str, $pos)
    {
        do
        {
            $startPos = $pos;
            $pos += strspn($str, self::$_wordCharacters, $pos);
            if (substr_compare($str, self::CODE_MARK, $pos, 3) === 0) $pos += 3;
        }
        while($pos > $startPos);

        return $pos;
    }

    /**
     * Parse word argument
     * @param string $word Word to parse
     * @param string $type The first character of the tag name
     * @param bool $resolve Whether the names are tags
     * @param bool $isAfterBlock Whether the previous argument is a nested tag or a quoted text
     * @return Tag|Literal|string
     */
    private static function ParseWord($word, $type, $resolve, $isAfterBlock)
    {
        // After a block there are texts which only look like a tag, e.g. {@page.terms "Terms of use" /terms} or {@page.total "In total" $50}
        $isText = false;
        if ($isAfterBlock)
        {
            switch($word[0])
            {
                case '#':
                    $isText = true;
                    break;
                case '$':
                    $isText = $type != '$' && ctype_digit(substr($word, 1, 1));
                    break;
            }
        }

        $tag = $resolve && !$isText ? self::ParseStr($word) : null;
        if ($tag !== null)
        {
            // The extensions may be registered later, so it's decided when the tag is built
            if ($isAfterBlock && $word[0] == '/')
            {
                $tag = clone $tag;
                $tag->text = $tag->name;
            }
            return $tag;
        }

        $text = self::UnescapeWord($word);
        return $text === $word ? $word : new Literal($text, self::EscapeQuotes($text));
    }

    /**
     * Parse text in quotes
     * @param string $text Text without the quotes
     * @return Literal|string Literal if there is a value inside, see EscapeQuotes()
     */
    public static function ParseQuotes($text)
    {
        if (!self::HasCodes($text)) return $text;

        $result = '';
        foreach(self::SplitText($text) as $index => $part)
        {
            $result .= $index % 2 == 0 ? self::UnescapeWord($part) : $part;
        }

        return new Literal($result, $text);
    }

    /**
     * Find the closing curly bracket, including the nested ones
     * @return int|false Position of the matching bracket. FALSE if not found.
     */
    public static function FindClosingBracket($str, $startPos)
    {
        $depth = 0;
        $length = strlen($str);
        $pos = $startPos;
        while(($pos += strcspn($str, '{}', $pos)) < $length)
        {
            if ($str[$pos] == '{') $depth++;
            elseif (--$depth == 0) return $pos;
            $pos++;
        }

        return false;
    }

    /**
     * Find the closing quote. The tags inside may have quotes too, e.g. "Dear {$name ?? "guest"}"
     * @return int|false Position of the matching quote. FALSE if not found.
     */
    public static function FindClosingQuote($str, $startPos)
    {
        $length = strlen($str);
        $pos = $startPos + 1;
        while(($pos += strcspn($str, '"{', $pos)) < $length)
        {
            if ($str[$pos] == '"') return $pos;
            if (self::IsTagStart($str, $pos)) $pos = self::FindClosingBracket($str, $pos) ?: $pos;
            $pos++;
        }

        return false;
    }

    private static function IsTagStart($str, $pos)
    {
        return isset($str[$pos + 1]) && $str[$pos] == '{' && strpos('$@#/', $str[$pos + 1]) !== false;
    }

    /**
     * Check for a text which is a single tag, e.g. {$name}
     * @param string $text Text to check
     * @return bool
     */
    public static function IsTag($text)
    {
        return self::IsTagStart($text, 0) && self::FindClosingBracket($text, 0) === strlen($text) - 1;
    }

    /**
     * Split text by the tags in it
     * @param string $text Text to split
     * @return string[] Text, tag, text, tag, text...
     */
    private static function SplitText($text)
    {
        // The matching brackets are found at once, because the text may come from a visitor and have thousands of them
        $endPositions = [];
        $openPositions = [];
        $length = strlen($text);
        for($pos = strcspn($text, '{}'); $pos < $length; $pos += 1 + strcspn($text, '{}', $pos + 1))
        {
            if ($text[$pos] == '{') $openPositions[] = $pos;
            elseif (!empty($openPositions)) $endPositions[array_pop($openPositions)] = $pos;
        }
        ksort($endPositions);

        $parts = [];
        $copiedPos = 0;
        foreach($endPositions as $pos => $endPos)
        {
            if ($pos < $copiedPos || !self::IsTagStart($text, $pos)) continue; // Nested tag or only a text

            $parts[] = substr($text, $copiedPos, $pos - $copiedPos);
            $parts[] = substr($text, $pos, $endPos - $pos + 1);
            $copiedPos = $endPos + 1;
        }
        $parts[] = substr($text, $copiedPos);

        return $parts;
    }

    /**
     * Value as a single argument of a tag
     * @param string $value Value to quote
     * @param bool $keepTags Whether the tags in the value are still tags
     * @return string
     */
    public static function QuoteValue($value, $keepTags=true)
    {
        if ($keepTags && self::IsTag($value)) return $value;
        return '"'.self::EscapeQuotes($value, $keepTags).'"';
    }

    /**
     * Value as a part of a quoted text. It can't end the quotes or the tag and it can't become a quoted variable.
     * @param string $value Value to escape
     * @param bool $keepTags Whether the tags in the value are still tags
     * @return string
     */
    public static function EscapeQuotes($value, $keepTags=true)
    {
        $result = '';
        foreach($keepTags ? self::SplitText($value) : [$value] as $index => $part)
        {
            // Including the codes which are already there, so every parsing decodes only its own ones
            $result .= $index % 2 == 0 ? self::EscapeWord($part, '/(?:["{}]++|\x{EF}\x{B7}\x{9F})++|^[$@#\/]/') : $part;
        }

        return $result;
    }

    /**
     * Value as a part of a word, e.g. "Green tea" in {$prices.$0}. It can't start another tag, e.g. {/upper "Dear "$0}.
     * @param string $value Value to escape
     * @param string $pattern Pattern of the characters which are not allowed there
     * @return string
     */
    public static function EscapeWord($value, $pattern='/[^a-zA-Z0-9_.\-$@#\/]+|^[$@#\/]/')
    {
        if (self::$_codeStart === null) self::$_codeStart = self::CODE_MARK.bin2hex(random_bytes(8)).'x';

        return preg_replace_callback($pattern, function($match) {
            return self::$_codeStart.bin2hex($match[0]).self::CODE_MARK;
        }, $value);
    }

    /**
     * Decode the characters replaced by EscapeWord()
     * @param string $word Word to decode
     * @return string
     */
    public static function UnescapeWord($word)
    {
        if (!self::HasCodes($word)) return $word;

        return preg_replace_callback('/'.self::$_codeStart.'([0-9a-f]++)'.self::CODE_MARK.'/', function($match) {
            return hex2bin($match[1]);
        }, $word);
    }

    /**
     * The result of __() may be saved for another page, which doesn't know the codes. In quotes only the first character of
     * a value needs one, if there are no quotes or braces in it, so it becomes a tag with a text, e.g. "{$ "/"}profile".
     * @param string $text Text with tags
     * @return string
     */
    public static function ExportCodes($text)
    {
        if (!self::HasCodes($text)) return $text;

        return preg_replace_callback('/"'.self::$_codeStart.'(24|40|23|2f)'.self::CODE_MARK.'/', function($match) {
            return '"{$ "'.hex2bin($match[1]).'"}';
        }, $text);
    }

    private static function HasCodes($text)
    {
        return self::$_codeStart !== null && strpos($text, self::$_codeStart) !== false;
    }
}

/**
 * Text which comes from a value and not from the template, e.g. $0 in the tags of a translation
 */
class Literal
{
    public $value;
    public $source; // With the characters replaced by EscapeQuotes()

    function __construct($value=null, $source='') {
        $this->value = $value;
        $this->source = $source;
    }
}
