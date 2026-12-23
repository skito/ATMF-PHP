<?php

/**
 * ATMF exception. Part of ATMF core.
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF;

/**
 * Thrown for every problem which stops the page, e.g. missing template or {#if} without {#end}
 */
class Exception extends \RuntimeException {}
