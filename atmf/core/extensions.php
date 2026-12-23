<?php

/**
 * ATMF extensions manager. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

class Extensions
{
    private static $_extensions = [];
    private static $_parameters = [];

    /**
     * Register custom ATMF extension
     * @param string $name ATMF tag name which will trigger the extension
     * @param mixed $handler Extension handler
     * @param bool $isDefault Whether to keep the extension which already has this name
     */
    public static function Register($name, $handler, $isDefault=false)
    {
        if (trim($name) == '') throw new Exception('ATMF extension handler must have a name!');
        if ($isDefault && self::GetByName(trim($name)) !== null) return;

        if ($handler instanceof Extension)
            self::$_extensions[trim($name)] = $handler;
        else throw new Exception('ATMF extension handler must inherit the Extension interface!');
    }

    /**
     * Get all extensions enabled
     * @return Extension[]
     */
    public static function GetAll()
    {
        return self::$_extensions;
    }

    /**
     * Get extension by name
     * @param string $name Extension name
     * @return Extension|null Extension object if found. NULL otherwise.
     */
    public static function GetByName($name)
    {
        if (isset(self::$_extensions[$name]))
            return self::$_extensions[$name];
        else return null;
    }

    /**
     * Process extension tag
     * @param mixed $sender ATMF engine
     * @param mixed $tagName Extension name
     * @param mixed $args Args passed to the extension
     * @param Tag|null $tag The tag itself
     * @return mixed
     */
    public static function ProcessTag($sender, $tagName, $args, $tag=null)
    {

        $extname = substr($tagName, 1);
        $handler = self::GetByName($extname);
        if ($handler == null) return '';

        switch(self::CountParameters($handler))
        {
            case 1: return $handler->Get($args, $sender, $tag); // The extensions of the engine read the last two with func_get_args()
            case 2: return $handler->Get($args, $sender);
            default: return $handler->Get($args);
        }
    }

    /**
     * How many parameters of Get() are for the engine: the arguments and optionally the engine itself, e.g. Get($args, $atmf=null)
     * @return int 0 if there's something else, e.g. Get($args, $isShort=false) or Get(...$args)
     */
    private static function CountParameters($handler)
    {
        $class = get_class($handler);
        if (!isset(self::$_parameters[$class]))
        {
            $parameters = method_exists($handler, 'Get') ? (new \ReflectionMethod($handler, 'Get'))->getParameters() : [];
            $parameter = $parameters[1] ?? null;
            if ($parameter === null) $count = isset($parameters[0]) && $parameters[0]->isVariadic() ? 0 : 1;
            else
            {
                $type = $parameter->getType();
                $isEngine = $parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === null
                    && ($type === null || preg_match('/(?:^|[?|])(?:'.preg_quote(Engine::class).'|object|mixed)(?:$|\|)/', (string)$type) === 1);
                $count = $isEngine ? 2 : 0;
            }
            self::$_parameters[$class] = $count;
        }

        return self::$_parameters[$class];
    }

    /**
     * Send value to extension tag
     * @param mixed $sender ATMF engine
     * @param mixed $tagName Extension name
     * @param mixed $args Args passed to the extension
     * @param mixed $value Value to set
     * @return mixed
     */
    public static function SetTag($sender, $tagName, $args, $value)
    {
        $extname = substr($tagName, 1);
        $handler = self::GetByName($extname);
        if ($handler == null) return false;

        return $handler->Set($args, $value);
    }
}

/**
 * Extensinsion interface for custom ATMF extensions.
 */
interface Extension
{
    public function Get($args);
    public function Set($args, $value);
}