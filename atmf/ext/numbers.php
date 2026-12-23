<?php

/**
 * ATMF math core extensions. Part of ATMF core.
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF\CoreExtensions;

/**
 * Math with all arguments, e.g. {/sum $price $delivery 5}. Without a result, e.g. for a text or for division by zero,
 * it prints nothing, so a default value may be used - {/divide $total $count ?? 0}
 */
abstract class MathOperation implements \ATMF\Extension
{
    public function __construct() {}

    public function Get($args)
    {
        $result = null;
        foreach($args as $arg)
        {
            $number = $this->ToNumber($arg);
            if ($number === null) return null;

            $result = $result === null ? $number : $this->Calculate($result, $number);
            if ($result === null || !is_finite($result)) return null;
        }

        // Otherwise 100 - 99.99 is 0.010000000000005
        return is_float($result) ? round($result, 10) + 0 : $result ?? 0;
    }

    abstract protected function Calculate($a, $b);

    /**
     * @return int|float|null NULL if it's not a number. An empty value is zero.
     */
    private function ToNumber($value)
    {
        if ($value === null || $value === '' || is_bool($value)) return (int)$value;
        if (is_object($value) && method_exists($value, '__toString')) $value = (string)$value;

        return is_numeric($value) ? $value + 0 : null;
    }

    public function Set($args, $value) {return false;}
}

class MathSum extends MathOperation
{
    protected function Calculate($a, $b) {return $a + $b;}
}
\ATMF\Extensions::Register('sum', new MathSum(), true);

class MathSub extends MathOperation
{
    protected function Calculate($a, $b) {return $a - $b;}
}
\ATMF\Extensions::Register('sub', new MathSub(), true);

class MathMultiply extends MathOperation
{
    protected function Calculate($a, $b) {return $a * $b;}
}
\ATMF\Extensions::Register('multiply', new MathMultiply(), true);

class MathDivide extends MathOperation
{
    protected function Calculate($a, $b) {return $b == 0 ? null : $a / $b;}
}
\ATMF\Extensions::Register('divide', new MathDivide(), true);
