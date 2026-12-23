<?php

/**
 * ATMF encoding core extensions. Part of ATMF core.
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF\CoreExtensions;

class JsonEncode implements \ATMF\Extension
{
    public function __construct() {}
    public function Get($args)
    {
        $obj = $args[0] ?? null;
        $tag = func_get_args()[2] ?? null; // Not in the declaration, so the classes which extend this one may have Get($args)

        // E.g. {/json_encode $items ?? "null"}
        if ($tag !== null && !empty($tag->defaults) && \ATMF\Tag::IsEmpty($obj)) return null;

        return $this->Encode($obj, $args[1] ?? '');
    }

    protected function Encode($obj, $flags)
    {
        $flags = explode('|', \ATMF\Tag::ToString($flags));

        // The result is safe inside <script>, where "</script>" or "<!--" in a text would end the code
        $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

        // Escape unicode, unless "unicode" flag
        if (in_array('unicode', $flags))
            $jsonFlags |= JSON_UNESCAPED_UNICODE;

        // The tags in the data are only a text. The brackets of the JSON itself are never followed by these characters.
        return preg_replace('/\{(?=[$@#\/])/', '\u007B', (string)json_encode($obj, $jsonFlags));
    }

    public function Set($args, $value) {return false;}
}
\ATMF\Extensions::Register('json_encode', new JsonEncode(), true);

class JsonEncodeBase64 extends JsonEncode
{
    public function Get($args)
    {
        // A missing value is an empty text, so the scripts can check for it before they decode it
        $obj = $args[0] ?? '';
        if ($obj === '') return '';

        return base64_encode((string)parent::Get(...func_get_args()));
    }
}
\ATMF\Extensions::Register('json_encode_base64', new JsonEncodeBase64(), true);

class Base64Encode implements \ATMF\Extension
{
    public function __construct() {}
    public function Get($args)
    {
        $str = \ATMF\Tag::ToString($args[0] ?? '');
        $trim = ($args[1] ?? '') == 'trim';

        if ($str != '')
            return $trim ? str_replace('=', '',base64_encode($str)) : base64_encode($str);
        else
            return '';
    }

    public function Set($args, $value) {return false;}
}
\ATMF\Extensions::Register('base64_encode', new Base64Encode(), true);

class UrlEncode implements \ATMF\Extension
{
    public function __construct() {}
    public function Get($args)
    {
        $str = \ATMF\Tag::ToString($args[0] ?? '');
        if ($str != '')
            return urlencode($str);
        else
            return '';
    }

    public function Set($args, $value) {return false;}
}
\ATMF\Extensions::Register('urlencode', new UrlEncode(), true);
