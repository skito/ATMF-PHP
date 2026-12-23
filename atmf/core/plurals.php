<?php

/**
 * ATMF named plurals, e.g. { "one": "$0 file", "other": "$0 files" }. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Plurals
{
    private static $_forms = ['zero', 'one', 'two', 'few', 'many', 'other'];
    private static $_languages = null;

    // The languages with the same rules, see SelectForm(). All others have "one" for 1 and "other" for the rest.
    private static $_rules = [
        'none' => 'bm bo dz hnj id ig ii in ja jbo jv jw kde kea km ko lkt lo ms my nqo osa sah ses sg su th to tpi vi wo yo yue zh',
        'zeroOne' => 'ak bho csw guw ln mg nso pa ti wa',
        'upToOne' => 'am as bn doi fa gu hi kn kok pcm zu',
        'belowTwo' => 'ff hy kab',
        'french' => 'fr pt',
        'romance' => 'ca es it lld pt-pt scn vec',
        'eastSlavic' => 'be ru uk',
        'polish' => 'pl',
        'southSlavic' => 'bs cnr hr sh sr',
        'czech' => 'cs sk',
        'slovenian' => 'sl',
        'sorbian' => 'dsb hsb',
        'macedonian' => 'mk',
        'lithuanian' => 'lt',
        'samogitian' => 'sgs',
        'latvian' => 'lv prg',
        'romanian' => 'mo ro',
        'icelandic' => 'is',
        'danish' => 'da',
        'hebrew' => 'he iw',
        'arabic' => 'ar ars',
        'maltese' => 'mt',
        'irish' => 'ga',
        'scottish' => 'gd',
        'welsh' => 'cy',
        'breton' => 'br',
        'manx' => 'gv',
        'cornish' => 'kw',
        'oneTwo' => 'iu naq sat se sma smi smj smn sms',
        'zeroOneOther' => 'blo cv ksh',
        'langi' => 'lag',
        'tachelhit' => 'shi',
        'sinhala' => 'si',
        'tamazight' => 'tzm',
        'filipino' => 'ceb fil tl',
    ];

    /**
     * Check for a translation with named plurals. All other objects aren't translations, also { "one": "First", "two": "Second" }.
     * @param mixed $resource Resource as read from the culture file
     * @return bool
     */
    public static function IsPlural($resource)
    {
        if (!is_array($resource) || !array_key_exists('other', $resource) && !array_key_exists('many', $resource)) return false;

        foreach($resource as $name => $text)
        {
            if (!in_array($name, self::$_forms, true) || is_array($text) || is_object($text)) return false;
        }

        return true;
    }

    /**
     * Select the text for a number
     * @param array $resource Resource with named plurals
     * @param int|float|null $number The number. Without it, it's the text for one, the same as in the lists.
     * @param string $culture Culture of the resource
     * @return string|null
     */
    public static function Select($resource, $number, $culture)
    {
        $form = $number === null ? 'one' : self::GetForm($number, $culture);
        foreach([$number == 0 && $number !== null ? 'zero' : $form, $form, 'other', 'many'] as $name)
        {
            if (isset($resource[$name])) return $resource[$name];
        }

        return null;
    }

    /**
     * Get the name of the form, e.g. "few" for 22 in "pl-PL"
     * @param int|float $number The number
     * @param string $culture Culture, e.g. pl-PL
     * @return string
     */
    public static function GetForm($number, $culture)
    {
        if (self::$_languages === null)
        {
            self::$_languages = [];
            foreach(self::$_rules as $rule => $languages) self::$_languages += array_fill_keys(explode(' ', $languages), $rule);
        }

        $name = str_replace('_', '-', strtolower((string)$culture));
        $rule = self::$_languages[$name] ?? self::$_languages[explode('-', $name)[0]] ?? '';

        // For 12.05: n = 12.05, i = 12, f = 5 and digits = 2
        $n = abs($number);
        if (is_float($n) && floor($n) == $n && $n < PHP_INT_MAX) $n = (int)$n;
        $fraction = is_int($n) ? '' : (explode('.', (string)$n)[1] ?? '');
        if (!ctype_digit($fraction)) $fraction = ''; // E.g. 1.0E+25

        return self::SelectForm($rule, $n, floor($n), (int)$fraction, strlen($fraction));
    }

    /**
     * The rules of Unicode (CLDR)
     * @param string $rule Name of the rule
     * @param int|float $n Absolute value of the number
     * @param int|float $i Its integer part
     * @param int $f The digits after the point as a number, without the zeros at the end
     * @param int $digits Count of these digits
     * @return string
     */
    private static function SelectForm($rule, $n, $i, $f, $digits)
    {
        switch($rule)
        {
            case 'none':
                return 'other';
            case 'zeroOne':
                return self::IsIn($n, 0, 1) ? 'one' : 'other';
            case 'upToOne':
                return $n <= 1 ? 'one' : 'other';
            case 'belowTwo':
                return $n < 2 ? 'one' : 'other';
            case 'french':
                return $n < 2 ? 'one' : (self::IsMillion($n) ? 'many' : 'other');
            case 'romance':
                return $n == 1 ? 'one' : (self::IsMillion($n) ? 'many' : 'other');
            case 'polish':
                if ($n == 1) return 'one';
                if (self::IsOne($n)) return 'many';
                // The rest is the same
            case 'eastSlavic':
                if ($f) return 'other';
                return self::IsOne($n) ? 'one' : (self::IsFew($n) ? 'few' : 'many');
            case 'southSlavic':
                return self::IsOne($f ?: $i) ? 'one' : (self::IsFew($f ?: $i) ? 'few' : 'other');
            case 'czech':
                if ($f) return 'many';
                return $n == 1 ? 'one' : (self::IsIn($n, 2, 4) ? 'few' : 'other');
            case 'slovenian':
                return $f ? 'few' : self::SelectSorbian($n);
            case 'sorbian':
                return self::SelectSorbian($f ?: $i);
            case 'macedonian':
            case 'icelandic':
                return self::IsOne($f ?: $i) ? 'one' : 'other';
            case 'samogitian':
            case 'lithuanian':
                if ($f) return 'many';
                if ($rule == 'samogitian' && $n == 2) return 'two';
                if (self::IsIn(self::Mod($n, 100), 11, 19) || self::Mod($n, 10) == 0) return 'other';
                return self::Mod($n, 10) == 1 ? 'one' : 'few';
            case 'latvian':
                $number = $digits == 0 || $digits == 2 ? ($f ?: $i) : $f % 10;
                if ($digits != 1 && self::IsIn(self::Mod($number, 100), 11, 19) || $digits == 0 && self::Mod($n, 10) == 0) return 'zero';
                return self::Mod($number, 10) == 1 ? 'one' : 'other';
            case 'romanian':
                if ($n == 1) return 'one';
                return $f || $n == 0 || self::IsIn(self::Mod($n, 100), 1, 19) ? 'few' : 'other';
            case 'danish':
                return $n == 1 || $f && $i <= 1 ? 'one' : 'other';
            case 'hebrew':
                return $n == 1 || $f && $i == 0 ? 'one' : ($n == 2 ? 'two' : 'other');
            case 'arabic':
                if ($n == 0) return 'zero';
                if ($n == 1) return 'one';
                if ($n == 2) return 'two';
                return self::IsIn(self::Mod($n, 100), 3, 10) ? 'few' : (self::IsIn(self::Mod($n, 100), 11, 99) ? 'many' : 'other');
            case 'maltese':
                if ($n == 1) return 'one';
                if ($n == 2) return 'two';
                if ($n == 0 || self::IsIn(self::Mod($n, 100), 3, 10)) return 'few';
                return self::IsIn(self::Mod($n, 100), 11, 19) ? 'many' : 'other';
            case 'irish':
                if ($n == 1) return 'one';
                if ($n == 2) return 'two';
                return self::IsIn($n, 3, 6) ? 'few' : (self::IsIn($n, 7, 10) ? 'many' : 'other');
            case 'scottish':
                if ($n == 1 || $n == 11) return 'one';
                if ($n == 2 || $n == 12) return 'two';
                return self::IsIn($n, 3, 19) ? 'few' : 'other';
            case 'welsh':
                foreach([0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'few', 6 => 'many'] as $number => $form)
                    if ($n == $number) return $form;
                return 'other';
            case 'breton':
                $isTeen = in_array((int)(self::Mod($n, 100) / 10), [1, 7, 9]);
                foreach([1 => 'one', 2 => 'two', 3 => 'few', 4 => 'few', 9 => 'few'] as $number => $form)
                    if (!$isTeen && self::Mod($n, 10) == $number) return $form;
                return self::IsMillion($n) ? 'many' : 'other';
            case 'manx':
                if ($f) return 'many';
                if (self::Mod($n, 10) == 1) return 'one';
                return self::Mod($n, 10) == 2 ? 'two' : (self::Mod($n, 20) == 0 ? 'few' : 'other');
            case 'cornish':
                if ($n == 0) return 'zero';
                if ($n == 1) return 'one';
                if ($n < 1) return 'other';
                $thousands = self::Mod($n, 100000);
                $isThousand = self::Mod($n, 1000) == 0 && (self::IsIn($thousands, 1000, 20000) || in_array($thousands, [40000, 60000, 80000]));
                if ($isThousand || self::Mod($n, 1000000) == 100000) return 'two';
                foreach([1 => 'many', 2 => 'two', 3 => 'few'] as $number => $form)
                    if (self::IsIn(self::Mod($n, 100), 0, 83) && self::Mod($n, 20) == $number) return $form;
                return 'other';
            case 'oneTwo':
                return $n == 1 ? 'one' : ($n == 2 ? 'two' : 'other');
            case 'zeroOneOther':
                return $n == 0 ? 'zero' : ($n == 1 ? 'one' : 'other');
            case 'langi':
                return $n == 0 ? 'zero' : ($n < 2 ? 'one' : 'other');
            case 'tachelhit':
                return $n <= 1 ? 'one' : (self::IsIn($n, 2, 10) ? 'few' : 'other');
            case 'sinhala':
                return self::IsIn($n, 0, 1) || $i == 0 && $f == 1 ? 'one' : 'other';
            case 'tamazight':
                return self::IsIn($n, 0, 1) || self::IsIn($n, 11, 99) ? 'one' : 'other';
            case 'filipino':
                return !$f && self::IsIn($n, 1, 3) || !in_array(self::Mod($f ?: $i, 10), [4, 6, 9]) ? 'one' : 'other';
        }

        return $n == 1 ? 'one' : 'other';
    }

    private static function SelectSorbian($number)
    {
        foreach([1 => 'one', 2 => 'two', 3 => 'few', 4 => 'few'] as $rest => $form)
            if (self::Mod($number, 100) == $rest) return $form;

        return 'other';
    }

    // The number has to be a whole one, so 2.5 isn't between 2 and 4
    private static function IsIn($number, $from, $to)
    {
        return floor($number) == $number && $number >= $from && $number <= $to;
    }

    // 1, 21, 31... but not 11
    private static function IsOne($number)
    {
        return self::Mod($number, 10) == 1 && self::Mod($number, 100) != 11;
    }

    // 2-4, 22-24... but not 12-14
    private static function IsFew($number)
    {
        return self::IsIn(self::Mod($number, 10), 2, 4) && !self::IsIn(self::Mod($number, 100), 12, 14);
    }

    private static function IsMillion($number)
    {
        return $number > 0 && self::Mod($number, 1000000) == 0;
    }

    private static function Mod($number, $divisor)
    {
        return is_int($number) ? $number % $divisor : fmod($number, $divisor);
    }
}
