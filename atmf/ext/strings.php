<?php

/**
 * ATMF string core extensions. Part of ATMF core.
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF\CoreExtensions;

/**
 * Change of a text. The arguments are joined, e.g. {/upper $firstName " " $lastName}
 */
abstract class StrOperation implements \ATMF\Extension
{
    public function __construct() {}

    public function Get($args)
    {
        $sender = func_get_args()[1] ?? null; // Not in the declaration, so the classes which extend this one may have Get($args)
        $texts = [];
        $isFirst = true;
        foreach($args as $arg)
        {
            $text = \ATMF\Tag::ToString($arg);
            if ($text === '') continue;

            $texts[] = $this->Change($text, $isFirst);
            $isFirst = false;
        }

        return $sender !== null ? \ATMF\Variables::Join($sender, $texts) : implode('', $texts);
    }

    /**
     * @param string $text Text of an argument, it's never empty
     * @param bool $isFirst Whether the whole text begins with it
     * @return string
     */
    abstract protected function Change($text, $isFirst);

    public function Set($args, $value) {return false;}
}

class StrUppercase extends StrOperation
{
    protected function Change($text, $isFirst) {return mb_strtoupper($text);}
}
\ATMF\Extensions::Register('upper', new StrUppercase(), true);


class StrLowercase extends StrOperation
{
    protected function Change($text, $isFirst) {return mb_strtolower($text);}
}
\ATMF\Extensions::Register('lower', new StrLowercase(), true);


class StrUcfirst extends StrOperation
{
    protected function Change($text, $isFirst)
    {
        return $isFirst ? mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;
    }
}
\ATMF\Extensions::Register('ucfirst', new StrUcfirst(), true);


class StrLcfirst extends StrOperation
{
    protected function Change($text, $isFirst)
    {
        return $isFirst ? mb_strtolower(mb_substr($text, 0, 1)).mb_substr($text, 1) : $text;
    }
}
\ATMF\Extensions::Register('lcfirst', new StrLcfirst(), true);
