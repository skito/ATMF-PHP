<?php

/**
 * ATMF variables handler. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Variables
{
    public static function ProcessTag($sender, $tagName, $args)
    {
        $value = self::Select($sender, substr($tagName, 1));
        if (empty($args)) return $value;

        // Append the arguments, e.g. {$firstName " " $lastName}
        return self::Join($sender, array_merge([$value], array_values($args)));
    }

    public static function SetTag($sender, $tagName, $args, $value)
    {
        $varname = substr($tagName, 1);
        $sender->vars[$varname] = $value;
        return true;
    }

    /**
     * All values as one text
     * @param mixed $sender ATMF engine
     * @param array $values Values to join
     * @return string
     */
    public static function Join($sender, $values)
    {
        $text = '';
        foreach($values as $value)
        {
            $value = Tag::ToString($value);
            $text .= $sender->Separator($text, $value).$value;
        }

        return $text;
    }

    public static function Select($sender, $varname)
    {
        $var = null;
        for($i=count($sender->eVars);$i > 0;$i--)
        {
            $eVars = $sender->eVars[$i-1];
            if (self::SelectQuery($eVars, $varname, $var)) return $var;

            // The loop variables hide the others with the same name, even if they don't have this property
            if (self::HasPrefix($eVars, $varname)) return $var;
        }

        if (self::SelectQuery($sender->vars, $varname, $var)) {}
        elseif ($sender->allowGlobals && self::SelectQuery($GLOBALS, $varname, $var)) {}

        return $var;
    }

    /**
     * Check for a loop variable in the beginning of the name, e.g. "user" for user.address.city
     */
    private static function HasPrefix($eVars, $varname)
    {
        foreach($eVars as $name => $value)
        {
            if (strpos($varname.'.', $name.'.') === 0) return true;
        }

        return false;
    }

    public static function SelectQuery($collection, $selector, &$var)
    {
        if (is_string($selector))
            $selector = explode('.', $selector);

        // Keys containing dots, e.g. $vars['user.name']
        if (count($selector) > 1 && is_array($collection))
        {
            $selectorStr = implode('.', $selector);
            if (isset($collection[$selectorStr]))
            {
                $var = $collection[$selectorStr];
                return true;
            }
        }

        $isFound = self::SelectKey($collection, $selector[0], $value);

        if (count($selector) > 1)
        {
            if ($isFound && (is_array($value) || is_object($value)))
                return self::SelectQuery($value, array_slice($selector, 1), $var);
            else return false;
        }
        elseif ($isFound)
        {
            $var = $value;
            return true;
        }

        $var = '';
        return false;
    }

    /**
     * Select single key of an array or an object (including ArrayAccess objects)
     * @return bool TRUE if the key is set
     */
    private static function SelectKey($collection, $key, &$value)
    {
        if (is_array($collection))
        {
            if (!isset($collection[$key])) return false;
            $value = $collection[$key];
            return true;
        }
        elseif (is_object($collection) && $key !== '')
        {
            if (isset($collection->$key))
                $value = $collection->$key;
            elseif ($collection instanceof \ArrayAccess && isset($collection[$key]))
                $value = $collection[$key];
            else return false;

            return true;
        }

        return false;
    }

    /**
     * Get the items of a list
     * @param mixed $value Array, object with items (e.g. ArrayIterator) or a plain object (e.g. from json_decode)
     * @return iterable|null NULL for everything else
     */
    public static function GetList($value)
    {
        if (is_array($value) || $value instanceof \Traversable) return $value;
        return $value instanceof \stdClass ? get_object_vars($value) : null;
    }

    /**
     * Count the items of a list
     * @param mixed $value Value to check
     * @return int|null NULL if it's not a list or if it can't be counted without reading all of the items
     */
    public static function Count($value)
    {
        if (is_array($value) || $value instanceof \Countable) return count($value);
        return $value instanceof \stdClass ? count(get_object_vars($value)) : null;
    }
}
