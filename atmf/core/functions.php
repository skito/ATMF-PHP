<?php

/**
 * ATMF functions handler. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Functions
{
    // Not used any more, the conditions are in the engine. It's here for the projects which reset it with reflection.
    private static $_lastConditionResults = [];

    public static function ProcessTag($sender, $tagName, $args)
    {
        switch($tagName)
        {
            case '#template':
                $name = Tag::ToString($args[0] ?? '');
                $label = Tag::ToString($args[1] ?? '');
                $template = (string)$sender->GetTemplate($name);
                if ($template != '' && $label != '')
                {
                    preg_match_all('/\{\#label\s+([a-z0-9-_\.]+)(?:\s+hidden)?\s*\}(.*)\{\#endlabel\}/imsxU', $template, $labels);
                    foreach($labels[0] as $key => $match)
                    {
                        $lblname = $labels[1][$key];
                        if ($lblname == $label)
                            return $sender->AddScope($labels[2][$key]);
                    }
                    return '';
                }
                return $sender->AddScope($template);
            case '#label':
                $hidden = $args[1] ?? '';
                return self::StartBlock($sender, $hidden != 'hidden');
            case '#endlabel':
                return $sender->Mark('block_end');
            case '#use':
                $path = Tag::ToString($args[0] ?? '');
                $operator = isset($args[1]) ? Tag::ToString($args[1]) : 'as';
                if ($path != '' && $operator == 'as')
                {
                    $keypath = (strlen($path) > 1) ? trim(substr($path, 1)) : '';
                    $alias = isset($args[2]) ? Tag::ToString($args[2]) : $keypath;
                    if ($keypath != '')
                    {
                        Culture::AddAlias($sender, $alias, $keypath);
                        return '';
                    }
                }
                return '';
            case '#if':
                $result = Conditions::Evaluate($sender, $args);
                $sender->_conditions[] = !$result;
                return self::StartBlock($sender, $result);
            case '#endif':
            case '#end':
                array_pop($sender->_conditions);
                return $sender->Mark('block_end');
            case '#elseif':
                // Shown only if no previous branch is shown and the condition is true
                $last = count($sender->_conditions) - 1;
                $result = $last >= 0 && $sender->_conditions[$last] && Conditions::Evaluate($sender, $args);
                if ($result) $sender->_conditions[$last] = false;
                return $sender->Mark('block_end').self::StartBlock($sender, $result);
            case '#else':
                // The condition doesn't matter there
                if (($args[0] ?? '') === 'if')
                    Engine::Warn('ATMF Error: Wrong #else syntax! Use {#elseif} for another condition.');

                $last = count($sender->_conditions) - 1;
                return $sender->Mark('block_end').self::StartBlock($sender, $last >= 0 && $sender->_conditions[$last]);
            case '#each':
                $sender->_conditions[] = false; // Hollow push, it will be removed at #end match
                $args = array_map([Tag::class, 'ToString'], $args);
                if (count($args) == 3 && in_array(trim($args[1]), ['as', 'in']))
                {
                    $operator = trim($args[1]);
                    $collection = trim($operator == 'as' ? $args[0] : $args[2]);
                    $item = trim($operator == 'as' ? $args[2] : $args[0]);

                    if (strlen($collection) < 2 || strlen($item) < 2) throw new Exception('ATMF Error: Wrong #each syntax!');

                    $names = Tag::EscapeWord(substr($collection, 1)).':'.Tag::EscapeWord(substr($item, 1));

                    // The rows are parsed after the other tags, but they still belong to the same template
                    $scope = $sender->_scope > 0 ? $sender->Mark('scope', ':'.$sender->_scope) : '';
                    return $sender->Mark('block_start').$sender->Mark('each').'<%:'.$names.'%>'.$scope;
                }
                else throw new Exception('ATMF Error: Wrong #each syntax!');
        }

        return '';
    }

    private static function StartBlock($sender, $isShown)
    {
        return $sender->Mark('block_start').$sender->Mark($isShown ? 'show' : 'hide');
    }

    public static function SetTag($sender, $tagName, $args, $value)
    {
        switch($tagName)
        {
            case '#template':
                $name = Tag::ToString($args[0] ?? '');
                if ($name != '')
                {
                    $sender->SetTemplate($name, $value);
                    return true;
                }
                else return false;
        }

        return false;
    }
}
