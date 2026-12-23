<?php

/**
 * ATMF conditions of #if and #elseif, e.g. {#if $total >= 10 && !$disabled || $isAdmin}. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Conditions
{
    private static $_comparisonOperators = ['==', '!=', '>=', '<=', '>', '<'];

    private static $_operatorPattern = '/\G(?:&&|\|\||[=!]==?|[<>]=?|!)/';

    // Name of a tag or a word. The last one may have a single | or & inside, e.g. AT&T
    private static $_wordPattern = '/\G(?:[$@\/](?:[a-z0-9_.$@#\/\-]|!(?!=)|\x{EF}\x{B7}\x{9F})*+|(?:[a-z0-9_.$@#\/\-]|!(?!=)|\x{EF}\x{B7}\x{9F})++(?:[|&](?:[a-z0-9_.$@#\/\-]|!(?!=)|\x{EF}\x{B7}\x{9F})++)*+)/i';

    /**
     * Parse condition
     * @param string $str Source of the tag
     * @param int $pos Position of the condition in it
     * @return array List of the parts between ||. Every part is a list of comparisons - [operand, operator, operand].
     */
    public static function Parse($str, $pos)
    {
        $tokens = self::ParseTokens($str, $pos);
        if ($tokens === null) return [];

        // && takes precedence over ||
        $parts = [];
        $part = [];
        $tokens[] = '||';
        foreach($tokens as $token)
        {
            if ($token !== '||')
            {
                $part[] = $token;
                continue;
            }

            $comparisons = self::ParseComparisons($part, $str);
            if (!empty($comparisons)) $parts[] = $comparisons;
            $part = [];
        }

        return $parts;
    }

    /**
     * Check condition
     * @param mixed $sender ATMF engine
     * @param array $parts Condition as resulted from Parse()
     * @return bool Condition result
     */
    public static function Evaluate($sender, $parts)
    {
        foreach($parts as $comparisons)
        {
            $result = true;
            foreach($comparisons as list($left, $operator, $right))
            {
                if ($operator === null) $result = (bool)self::OperandValue($sender, $left, false);
                else $result = self::Compare(self::OperandValue($sender, $left, true), $operator, self::OperandValue($sender, $right, true));

                if (!$result) break; // The rest doesn't matter
            }

            if ($result) return true;
        }

        return false;
    }

    /**
     * Operators are resulted as strings and operands as [type, value] pairs
     * @return array|null NULL if the syntax is wrong
     */
    private static function ParseTokens($str, $pos)
    {
        $tokens = [];
        $length = strlen($str);
        while($pos < $length)
        {
            $char = $str[$pos];

            // Including the spaces which can't be seen in the template: U+00A0, U+202F, U+3000 and U+FEFF
            if (preg_match('/\G(?:\s++|\xC2\xA0|\xE2\x80\xAF|\xE3\x80\x80|\xEF\xBB\xBF)++/', $str, $match, 0, $pos))
            {
                $pos += strlen($match[0]);
                continue;
            }

            // Nested tag, e.g. {#if {$count ?? 0} > 5}
            if ($char == '{' && ($endPos = Tag::FindClosingBracket($str, $pos)) !== false)
            {
                $tokens[] = ['block', Tag::ParseStr(substr($str, $pos + 1, $endPos - $pos - 1))];
                $pos = $endPos + 1;
            }
            // Quoted text, e.g. {#if $role == "admin"}
            elseif ($char == '"' && ($endPos = Tag::FindClosingQuote($str, $pos)) !== false)
            {
                $tokens[] = ['text', substr($str, $pos + 1, $endPos - $pos - 1)];
                $pos = $endPos + 1;
            }
            elseif (preg_match(self::$_operatorPattern, $str, $match, 0, $pos))
            {
                $tokens[] = substr($match[0], 0, 2); // === is the same as ==
                $pos += strlen($match[0]);
            }
            elseif (preg_match(self::$_wordPattern, $str, $match, 0, $pos))
            {
                $tag = $char != '#' ? Tag::ParseStr($match[0]) : null;
                $tokens[] = $tag !== null ? ['tag', $tag] : ['word', Tag::UnescapeWord($match[0])];
                $pos += strlen($match[0]);
            }
            else
            {
                // Without this part the condition would have another meaning, e.g. {#if $role == 'admin'}. It's better to be false.
                preg_match('/\G(?:[\x00-\x7F]|[\xC0-\xFF][\x80-\xBF]*|.)/s', $str, $match, 0, $pos);
                $code = strlen($match[0]) > 1 ? ' ('.trim((string)json_encode($match[0], JSON_INVALID_UTF8_SUBSTITUTE), '"').')' : ''; // It may be invisible
                self::Warn('Unexpected '.$match[0].$code, $str);
                return null;
            }
        }

        return $tokens;
    }

    /**
     * Parse the values and the comparisons between two ||
     * @return array|null NULL if the syntax is wrong
     */
    private static function ParseComparisons($tokens, $str)
    {
        $comparisons = [];
        $pos = 0;
        $count = count($tokens);
        while($pos < $count)
        {
            // The operands without && between them are joined with it too
            if ($tokens[$pos] === '&&')
            {
                $pos++;
                continue;
            }

            $left = self::ReadOperand($tokens, $pos);
            $operator = null;
            $right = null;
            if (in_array($tokens[$pos] ?? null, self::$_comparisonOperators, true))
            {
                $operator = $tokens[$pos++];
                $right = self::ReadOperand($tokens, $pos);
            }

            if ($left === null || $operator !== null && $right === null)
            {
                self::Warn('There must be a value on both sides of '.implode(' ', self::$_comparisonOperators), $str);
                return null;
            }

            // Unquoted text is only for comparisons
            if ($operator === null && $left['type'] == 'value' && is_string($left['value']))
            {
                self::Warn('Unexpected '.$left['value'], $str);
                $left['value'] = false;
            }

            $comparisons[] = [$left, $operator, $right];
        }

        return $comparisons;
    }

    private static function ReadOperand($tokens, &$pos)
    {
        $isNegated = false;
        for(; ($tokens[$pos] ?? null) === '!'; $pos++) $isNegated = !$isNegated;

        $token = $tokens[$pos] ?? null;
        if (!is_array($token)) return null;

        $pos++;
        list($type, $value) = $token;
        if ($type == 'word')
        {
            $type = 'value';
            $value = self::WordValue($value);
        }

        return ['type' => $type, 'value' => $value, 'isNegated' => $isNegated];
    }

    /**
     * Value of unquoted word - number, true, false, null or text
     */
    private static function WordValue($word)
    {
        if (is_numeric($word))
        {
            // A longer number, e.g. of a card, would lose its last digits
            $number = $word + 0;
            return is_float($number) && ctype_digit($word) ? $word : $number;
        }

        switch(strtolower($word))
        {
            case 'true': return true;
            case 'false': return false;
            case 'null': return null;
        }

        return $word;
    }

    private static function OperandValue($sender, $operand, $isCompared)
    {
        $value = $operand['value'];
        switch($operand['type'])
        {
            case 'text':
                $value = Tag::BuildText($sender, $value);
                break;
            case 'tag':
            case 'block':
                // The tags in the text matter only for a comparison
                $value = $value !== null ? $value->Build($sender, $isCompared || $operand['type'] == 'block') : '';
                break;
        }

        if (is_string($value)) $value = $sender->RemoveMarks($value);

        return $operand['isNegated'] ? !$value : $value;
    }

    private static function Compare($left, $operator, $right)
    {
        $cmp = self::CompareValues($left, $right);
        switch($operator)
        {
            case '==': return $cmp === 0;
            case '!=': return $cmp !== 0;
            case '>': return $cmp !== null && $cmp > 0;
            case '<': return $cmp !== null && $cmp < 0;
            case '>=': return $cmp !== null && $cmp >= 0;
            case '<=': return $cmp !== null && $cmp <= 0;
        }

        return false;
    }

    /**
     * Compare two values, consistently across PHP versions
     * @return int|null Negative, zero or positive. NULL if the values can't be compared.
     */
    private static function CompareValues($left, $right)
    {
        if (is_object($left) && method_exists($left, '__toString')) $left = (string)$left;
        if (is_object($right) && method_exists($right, '__toString')) $right = (string)$right;

        // Collections compared to numbers use the count of items, e.g. {#if $items > 0}
        if (is_numeric($right)) $left = Variables::Count($left) ?? $left;
        if (is_numeric($left)) $right = Variables::Count($right) ?? $right;

        if (is_numeric($left) && is_numeric($right))
            return $left <=> $right;

        if (is_bool($left) || is_bool($right))
            return (bool)$left <=> (bool)$right;

        $leftIsScalar = is_scalar($left) || $left === null;
        $rightIsScalar = is_scalar($right) || $right === null;
        if ($leftIsScalar && $rightIsScalar)
            return strcmp((string)$left, (string)$right);

        if (!$leftIsScalar && !$rightIsScalar)
            return $left == $right ? 0 : null;

        return null;
    }

    private static function Warn($message, $str)
    {
        Engine::Warn('ATMF Error: Wrong condition! '.$message.' in {'.Tag::UnescapeWord($str).'}');
    }
}
