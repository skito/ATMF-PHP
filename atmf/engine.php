<?php

/**
 * ATMF Engine. Part of ATMF core.
 * @version: ATMF-PHP Engine 1.3
 * @license: Apache-2.0 License
 * @repository: https://github.com/skito/ATMF-PHP
 */

namespace ATMF {

    class Engine
    {
        public $vars = [];
        public $eVars = [];
        public $redundancyLimit = 32;
        public $nestingLimit = 500;
        public $allowGlobals = false;

        // Internal state, used by the core classes only
        public $_culture = null;    // Translations and settings, see CultureState
        public $_conditions = [];   // For every open {#if} - is it still waiting for {#elseif} or {#else}
        public $_scopes = [];       // For every rendered template with own {#use} tags
        public $_scope = null;      // The scope of the current tag. NULL when nothing is rendered.

        private $_templates = [];
        private $_cultureFolder = 'culture';
        private $_currentCulture = 'en-US';
        private $_templateDiscoveryPath = 'templates';
        private $_templateDiscoveryExtensions = ['tpl', 'html'];

        private $_callbacks = [];
        private $_markId = null;
        private $_marks = [];
        private $_nestingLevel = 0;

        public static $latestInstance = null;

        /**
         * Constructor
         * @param bool $linkGlobalSelectors Whether to link gloval selector functions __ with this instance
         */
        public function __construct($linkGlobalSelectors=true)
        {
            if ($linkGlobalSelectors) self::$latestInstance = $this;
        }

        /**
         * A copy has its own translations and settings
         */
        public function __clone()
        {
            if ($this->_culture !== null) $this->_culture = clone $this->_culture;
        }

        /**
         * Bind event callback
         * @param string $event - Event to bind for
         * @param callable $callback - Callable object
         * @return string Modified output depend on the event and input params
         */
        public function Bind($event, $callback)
        {
            if (!isset($this->_callbacks[$event]) || !is_array($this->_callbacks[$event]))
                $this->_callbacks[$event] = [];

            $this->_callbacks[$event][] = $callback;
        }

        /**
         * Parse ATMF markup
         * @param string $str ATMF markup (including mustage quotes)
         * @return string Processed markup
         */
        public function ParseMarkup($str)
        {
            return $this->RemoveMarks($this->ParseTags((string)$str));
        }

        /**
         * Replace the tags once. The result may have other tags and marks, see Mark().
         * @param string $str ATMF markup
         * @return string
         */
        private function ParseTags($str)
        {

            // ATMF Tags, without the ones escaped with backslash
            preg_match_all('/(?<!\\\\)\{(?=[$@#\/])/', $str, $matches, PREG_OFFSET_CAPTURE);

            $tags = [];
            $copiedPos = 0;
            $nextPos = 0;
            $openBlocks = 0;
            $disableParsing = 0;
            $indexEach = [];

            foreach($matches[0] as $match)
            {
                $startPos = $match[1];
                if ($startPos < $nextPos) continue; // Nested tag

                $endPos = Tag::FindClosingBracket($str, $startPos);
                if ($endPos === false)
                    throw new Exception('ATMF Error: Closing curly bracket expected!');
                elseif ($endPos - $startPos < 3) continue; // die('ATMF Error: Empty curly brackets detected!');

                // strip off top level brackets
                $blockStr = substr($str, $startPos + 1, $endPos - $startPos - 1);
                $nextPos = $endPos + 1;

                // Parse special functions
                if (strpos($blockStr, '#each') === 0 || strpos($blockStr, '#if') === 0)
                    $openBlocks++;

                if (strpos($blockStr, '#end') === 0 && strpos($blockStr, '#endlabel') !== 0)
                {
                    if (isset($indexEach[$openBlocks]))
                    {
                        if ($disableParsing > 0) $disableParsing--;
                        unset($indexEach[$openBlocks]);
                    }
                    $openBlocks--;
                }

                // Parse markup. The content of #each is parsed later for every row, when the loop variables are known.
                if ($disableParsing == 0)
                {
                    // Tags are built after the scan, in order of appearance
                    $tags[] = [substr($str, $copiedPos, $startPos - $copiedPos), Tag::ParseStr($blockStr)];
                    $copiedPos = $nextPos;
                }

                // Until the end of the last #each
                if (strpos($blockStr, '#each') === 0)
                {
                    $disableParsing++;
                    $indexEach[$openBlocks] = true;
                }
            }

            $scope = $this->_scope;
            $conditions = $this->_conditions;
            try
            {
                $output = '';
                foreach($tags as list($text, $tag))
                {
                    $this->EnterScope($text);
                    $output .= $text;
                    $output .= $this->CloseValue(Tag::ToString($tag->Build($this)), $output);
                }

                // IF blocks, resulted by ATMF operations
                return $this->ResolveBlocks($output.substr($str, $copiedPos));
            }
            finally
            {
                $this->_scope = $scope;
                $this->_conditions = $conditions;
            }
        }

        /**
         * (For internal use) Parsing of #each, #if, #else blocks
         * @param string $blockStr - As resulted from ParseMarkup operation
         * @return string - Processed markup
         */
        public function ParseBlocks($blockStr)
        {
            $content = substr($blockStr, strlen($this->Mark('block_start')), -strlen($this->Mark('block_end')));
            $showMark = $this->Mark('show');
            $eachMark = $this->Mark('each');

            if (strpos($content, $showMark) === 0)
            {
                return substr($content, strlen($showMark));
            }
            elseif (strpos($content, $eachMark) === 0)
            {
                $resultStr = '';
                $str = substr($content, strlen($eachMark));
                $endTagPos = strpos($str, '%>');
                $eachArgs = explode(':', substr($str, 3, $endTagPos - 3));
                $str = substr($str, $endTagPos + 2);
                if (count($eachArgs) == 2)
                {
                    $collection = Tag::UnescapeWord($eachArgs[0]);
                    $item = Tag::UnescapeWord($eachArgs[1]);

                    $rows = Variables::GetList(Variables::Select($this, $collection));
                    if ($rows !== null)
                    {
                        $count = count($this->eVars);
                        try
                        {
                            foreach($rows as $row)
                            {
                                $this->eVars[] = [$item => $row];
                                $row = $this->ParseNestedMarkup($str, 'scope'); // The rest is still needed on the page
                                $resultStr .= $this->Separator($resultStr, $row).$row;
                                array_splice($this->eVars, $count);
                            }
                        }
                        finally
                        {
                            array_splice($this->eVars, $count);
                        }
                    }
                }

                return $this->CloseValue($resultStr);
            }


            return '';
        }

        /**
         * (For internal use) Resolve the blocks resulted by #if, #else, #each and #label functions
         * @param string $str Markup with tags already built
         * @return string Processed markup
         */
        public function ResolveBlocks($str)
        {
            if ($this->_markId === null) return $str;

            $startMark = $this->Mark('block_start');
            $startPos = strpos($str, $startMark);
            if ($startPos === false) return $str;

            $resultStr = '';
            $copiedPos = 0;
            $endLength = strlen($this->Mark('block_end'));
            $showMark = $startMark.$this->Mark('show');
            while($startPos !== false)
            {
                $endPos = $this->FindBlockEnd($str, $startPos);
                if ($endPos === false)
                    throw new Exception('ATMF Error: Closing function block expected!');

                $blockStr = substr($str, $startPos, $endPos - $startPos + $endLength);
                $resultStr .= substr($str, $copiedPos, $startPos - $copiedPos);

                // Visible blocks may contain nested blocks
                if (strpos($blockStr, $showMark) === 0)
                    $resultStr .= $this->ResolveBlocks($this->ParseBlocks($blockStr));
                else
                    $resultStr .= $this->ParseBlocks($blockStr);

                $copiedPos = $endPos + $endLength;
                $startPos = strpos($str, $startMark, $copiedPos);
            }

            return $resultStr.substr($str, $copiedPos);
        }

        /**
         * Find the end of a block, including the nested ones
         * @return int|false Position of the matching end mark. FALSE if not found.
         */
        private function FindBlockEnd($str, $startPos)
        {
            $startMark = $this->Mark('block_start');
            $endMark = $this->Mark('block_end');

            $depth = 1;
            $nextStart = strpos($str, $startMark, $startPos + strlen($startMark));
            $nextEnd = strpos($str, $endMark, $startPos + strlen($startMark));
            while($nextEnd !== false)
            {
                if ($nextStart !== false && $nextStart < $nextEnd)
                {
                    $depth++;
                    $nextStart = strpos($str, $startMark, $nextStart + strlen($startMark));
                }
                else
                {
                    if (--$depth == 0) return $nextEnd;
                    $nextEnd = strpos($str, $endMark, $nextEnd + strlen($endMark));
                }
            }

            return false;
        }

        /**
         * (For internal use) Parse markup which can't wait for the next pass, e.g. the rows of #each need the loop variables
         * @param string $str ATMF markup
         * @param string $marks Which marks to remove at the end, see RemoveMarks()
         * @return string Processed markup
         */
        public function ParseNestedMarkup($str, $marks='scope|close')
        {
            if (!$this->HasMarkup($str)) return $this->RemoveMarks($str, $marks);

            // E.g. a template which includes itself in its own list
            if ($this->_nestingLevel >= $this->nestingLimit)
                throw new Exception('ATMF Error: Template nesting limit has reached!');

            $this->_nestingLevel++;
            try
            {
                for($i = 0; $i <= $this->redundancyLimit; $i++)
                {
                    $parsed = $this->ParseTags($str);
                    if ($parsed === $str) break;

                    $str = $parsed;
                    if (!$this->HasMarkup($str)) break;
                }
            }
            finally
            {
                $this->_nestingLevel--;
            }

            return $this->RemoveMarks($str, $marks);
        }

        /**
         * Check for ATMF tags which are not escaped
         * @param string $str Markup to check
         * @return bool
         */
        private function HasMarkup($str)
        {
            return preg_match('/(?<!\\\\)\{[$@#\/]/', $str) === 1;
        }

        /**
         * (For internal use) Mark of the engine inside the markup, e.g. for the start of a block.
         * It has a random part, so a value on the page can't contain it.
         * @param string $name Name of the mark
         * @param string $param Additional parameter
         * @return string
         */
        public function Mark($name, $param='')
        {
            if ($param === '' && isset($this->_marks[$name])) return $this->_marks[$name];
            // Only letters, because an extension may keep the digits of its arguments, e.g. for a phone number
            if ($this->_markId === null) $this->_markId = strtr(bin2hex(random_bytes(8)), '0123456789', 'ghijklmnop');

            $mark = '<%:'.$name.':'.$this->_markId.$param.'%>';
            if ($param === '') $this->_marks[$name] = $mark;
            return $mark;
        }

        /**
         * (For internal use) Remove the marks which are not for blocks
         * @param string $str Markup to clean
         * @param string $names Which marks to remove
         * @return string
         */
        public function RemoveMarks($str, $names='scope|close')
        {
            if ($this->_markId === null || strpos($str, $this->_markId) === false) return $str;
            return preg_replace('/<%:(?:'.$names.'):'.$this->_markId.'(?::\d+)?%>/', '', $str);
        }

        /**
         * (For internal use) Mark for a place where two texts would become a tag or escape one, which is not in any of them:
         * a folder before a tag - "C:\" and "{$name}", or a bracket before a value - "{" and "$name}"
         * @param string $before Text before the place
         * @param string $after Text after the place
         * @return string The mark or empty string if it's not needed
         */
        public function Separator($before, $after)
        {
            if ($this->_scope === null || $before === '' || $after === '') return '';

            // The tags between them may disappear, e.g. {#end}, so that's not only for "{" exactly before "$"
            $char = $before[strlen($before) - 1];
            $isJoined = $after[0] == '{' ? $char == '\\' || $char == '{' : strpos('{}>', $char) !== false && strpos('$@#/', $after[0]) !== false;
            return $isJoined ? $this->Mark('close') : '';
        }

        /**
         * Separate a value from the text around it, see Separator(). There may be marks of blocks between them.
         * @param string $value Value to close
         * @param string $before Text before the value
         * @return string
         */
        private function CloseValue($value, $before='{')
        {
            if ($this->_scope === null || $value === '') return $value;

            if (strpos('$@#/', $value[0]) !== false && in_array(substr($before, -1), ['{', '}', '>', "\x9F"], true)) // Also after a code, see Tag::EscapeQuotes()
                $value = $this->Mark('close').$value;

            return in_array(substr($value, -1), ['\\', '{'], true) ? $value.$this->Mark('close') : $value;
        }

        /**
         * (For internal use) Every template has its own {#use} tags. The marks show where it starts and where it ends.
         * @param string $template Source of the template
         * @return string
         */
        public function AddScope($template)
        {
            if ($this->_scope === null || strpos($template, '{#use') === false) return $template;

            $this->_scopes[] = ['aliases' => [], 'parent' => $this->_scope];
            return $this->Mark('scope', ':'.(count($this->_scopes) - 1)).$template.$this->Mark('scope', ':'.$this->_scope);
        }

        /**
         * Change the current scope, if there is a mark for it in the text
         * @param string $text Text before the next tag
         */
        private function EnterScope($text)
        {
            if (count($this->_scopes) < 2) return;

            $prefix = '<%:scope:'.$this->_markId.':';
            $pos = strrpos($text, $prefix);
            if ($pos !== false) $this->_scope = (int)substr($text, $pos + strlen($prefix), 20);
        }

        /**
         * (For internal use) Report a problem which doesn't stop the page
         * @param string $message Message for the log
         */
        public static function Warn($message)
        {
            // PHP doesn't escape the messages when it displays them
            trigger_error(str_replace('<', '&lt;', $message), E_USER_WARNING);
        }

        /**
         * Global selector
         * @param string $key - ATMF markup
         * @param mixed $val - Value for setting. NULL only reads, because it's the default value of the functions around this one
         * in many projects. The global __('$name', null) clears the value.
         * @return mixed Parsed ATMF markup if key only is provided. NONE/VOID if value is provided.
         */
        public function __($key, $val=null)
        {
            $tag = Tag::ParseStr($key);
            if ($tag == null) return;

            if ($val !== null)
            {
                $tag->Set($this, $val);
                return;
            }

            $value = $tag->Build($this);
            if (!is_string($value)) return $value;

            $value = $this->RemoveMarks($value);
            return $this->_scope === null ? Tag::ExportCodes($value) : $value;
        }

        /**
         * Converts mustages in applicable HTML characters
         * @param mixed $str String to escape or an array with strings
         * @return string|array Escaped string or array
         */
        public function __escape($str)
        {
            if (is_array($str)) return array_map([$this, '__escape'], $str);

            // Including the marks of the blocks, see Mark()
            return str_replace(['{', '}', '<%:'], ['&lcub;', '&rcub;', '&lt;%:'], Tag::ToString($str));
        }

        /**
         * Set culture folder path
         * @param mixed $path Path to the main culture folder
         */
        public function SetCultureFolder($path)
        {
            if ($this->_cultureFolder != $path)
            {
                $this->_cultureFolder = $path;
                Culture::ResetTranslations($this);
                $this->_culture = null; // Including the settings
            }
        }

        /**
         * Get the current culture folder
         * @return string Path to the current culture folder
         */
        public function GetCultureFolder()
        {
            return $this->_cultureFolder;
        }

        /**
         * Set current culture
         * @param mixed $culture The culture as described in the culture folder
         */
        public function SetCulture($culture='')
        {
            // It may come from the visitor, e.g. from a cookie
            $culture = is_scalar($culture) ? (string)$culture : '';
            if ($this->_currentCulture != $culture)
            {
                // Not supported or it can't be a name of a folder, e.g. "../uploads" from the address of the page
                if (!Culture::IsAllowed($this, $culture))
                    $culture = Culture::LoadSettings($this)['default'] ?? '';

                if ($culture === '' || $this->_currentCulture == $culture) return;

                $this->_currentCulture = $culture;
                Culture::ResetTranslations($this);
            }
        }

        /**
         * Check if a culture is supported
         * @param string $culture Culture to check
         * @param bool $forceDefault Force default culture if the culture is not supported
         * @return bool True if the culture is supported. False otherwise.
         */
        public function IsSupportedCulture(&$culture, $forceDefault=false)
        {
            $settings = Culture::LoadSettings($this);
            $isSupported = is_scalar($culture) && Culture::IsAllowed($this, (string)$culture);

            // Without a list in culture.json the cultures are the folders
            if ($isSupported && empty($settings['locale']))
                $isSupported = is_dir($this->_cultureFolder.'/'.$culture);

            if ($forceDefault && !$isSupported)
                $culture = $settings['default'] ?? (empty($settings['locale']) ? $this->_currentCulture : '');

            return $isSupported;
        }

        /**
         * Get current culture
         * @return string Current culture string
         */
        public function GetCulture()
        {
            return $this->_currentCulture;
        }

        /**
         * Get template by name
         * @param string $name Template name
         * @return mixed String if the template exists. FALSE otherwise.
         */
        public function GetTemplate($name)
        {
            $template = $this->_templates[$name] ?? false;
            if (!empty($template))
                return $template;

            if ($this->DiscoverTemplate($name))
                return $this->_templates[$name];

            // It may be empty, but it still exists
            return $template;
        }


        /**
         * Set template
         * @param mixed $name Name of the template
         * @param mixed $src Template source
         */
        public function SetTemplate($name, $src)
        {
            $this->_templates[$name] = $src;
        }

        /**
         * Set master template
         * @param mixed $src Template source
         */
        public function SetMasterTemplate($src)
        {
            $this->SetTemplate('master', $src);
        }

        /**
         * Set folder to auto discover templates
         * @param mixed $filepath Templates folder repository
         * @param mixed $extensions Extensions to loo for
         */
        public function SetTemplateDiscoveryPath($filepath=null, $extensions=['tpl', 'html'])
        {
            if (!is_array($extensions))
                $extensions = [$extensions];

            $this->_templateDiscoveryPath = $filepath;
            $this->_templateDiscoveryExtensions = $extensions;
        }

        public function DiscoverTemplate($name)
        {
            if ($this->_templateDiscoveryPath != null) {
                foreach($this->_templateDiscoveryExtensions as $ext) {
                    $filepath = $this->_templateDiscoveryPath.'/'.$name.'.'.$ext;
                    if (is_file($filepath)) {
                        $this->_templates[$name] = file_get_contents($filepath);
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Render specific template
         * @param string $name Name of the template
         * @param bool $capture Whether to return or write final output
         * @return string Final output
         */
        public function RendTemplate($name, $capture=false)
        {
            return $this->Rend($capture, $name);
        }

        /**
         * Render the final output
         * @param bool $capture Whether to return or write final output
         * @return string Final output
         */
        public function Rend($capture=false, $baseTemplate=null)
        {
            if (isset($this->_callbacks['beforerend']) && is_array($this->_callbacks['beforerend']))
            {
                foreach($this->_callbacks['beforerend'] as $callback)
                {
                    if (is_callable($callback))
                        $baseTemplate = call_user_func($callback, $baseTemplate, $capture);
                }
            }

            $output = $this->RendMarkup($this->GetBaseTemplate($baseTemplate));

            if (isset($this->_callbacks['afterrend']) && is_array($this->_callbacks['afterrend']))
            {
                foreach($this->_callbacks['afterrend'] as $callback)
                {
                    if (is_callable($callback))
                        $output = call_user_func($callback, $output, $baseTemplate, $capture);
                }
            }

            if ($capture) return $output;
            else echo $output;
        }

        /**
         * Get the template for rendering
         * @param string|null $name Name of the template. The master or the page template by default.
         * @return string Source of the template
         */
        private function GetBaseTemplate($name)
        {
            if ($name != null)
            {
                $template = $this->GetTemplate($name);
                if ($template === false)
                    throw new Exception('ATMF Warning: Rend failed! Template "'.$name.'" not found!');

                return (string)$template;
            }

            $master = $this->GetTemplate('master');
            if ($master) return (string)$master;

            $page = $this->GetTemplate('page');
            if ($master === false && $page === false)
                throw new Exception('ATMF Warning: Rend failed! Page and/or master template must be set!');

            return (string)($page !== false ? $page : $master);
        }

        /**
         * Parse the markup until there are no tags left
         * @param string $output Source of the template
         * @return string Final output
         */
        private function RendMarkup($output)
        {
            // Extensions may render other templates, so the current state is restored at the end, also after an error
            $scopesCount = count($this->_scopes);
            $eVarsCount = count($this->eVars);
            $scope = $this->_scope;
            $conditions = $this->_conditions;
            $nestingLevel = $this->_nestingLevel;

            if ($scope === null)
            {
                // New marks for every page
                $this->_markId = null;
                $this->_marks = [];
            }
            $this->_scopes[] = ['aliases' => [], 'parent' => $scope];
            $this->_scope = $scopesCount;
            $this->_conditions = [];
            try
            {
                $redundancy = 0;
                while($this->HasMarkup($output))
                {
                    if ($redundancy > $this->redundancyLimit)
                        throw new Exception('ATMF Warning: Template redundancy limit has reached!');

                    $parsed = $this->ParseTags($output);

                    // Nothing else can be resolved, e.g. "{$}" in plain text
                    if ($parsed === $output) break;

                    $output = $parsed;
                    $redundancy++;
                }

                // An extension may render a text without tags, but with a block from its arguments
                $output = $this->RemoveMarks($this->ResolveBlocks($output), '\w+');
            }
            finally
            {
                array_splice($this->_scopes, $scopesCount);
                array_splice($this->eVars, $eVarsCount);
                $this->_scope = $scope;
                $this->_conditions = $conditions;
                $this->_nestingLevel = $nestingLevel;
            }

            // Replace escaped tags
            $output = str_replace(['\{$', '\{@', '\{#', '\{/'], ['{$', '{@', '{#', '{/'], $output);

            // Values in tags which are only shown, e.g. after "\". Nothing is parsed after that.
            return $scope === null ? Tag::UnescapeWord($output) : $output;
        }

        /**
         * Load the ATMF engine dependencies
         * @param mixed $folder Folder path with .PHP dependencies
         */
        public static function LoadDependencies($folder='')
        {
            if (in_array(substr($folder, strlen($folder)-1), ['/', '\\']))
                $folder = substr($folder, 0, strlen($folder)-1);

            if (is_dir($folder))
            {
                foreach(scandir($folder) as $file)
                {
                    if (!in_array($file, ['.','..']))
                    {
                        $path = $folder.DIRECTORY_SEPARATOR.$file;
                        if (is_file($path) && strtolower(substr($path, -4)) == '.php')
                        {
                            require_once($path);
                        }
                        elseif (is_dir($path))
                        {
                            self::LoadDependencies($path);
                        }
                    }
                }
            }
        }
    }
}

namespace {

    \ATMF\Engine::LoadDependencies(__DIR__.'/core');
    \ATMF\Engine::LoadDependencies(__DIR__.'/ext');

    if (!function_exists('__')) {
        function __($key, $val=null) {
            if (\ATMF\Engine::$latestInstance == null)
                throw new \ATMF\Exception('No ATMF instances found.');

            // An explicit NULL clears the value
            if ($val === null && func_num_args() > 1)
            {
                $tag = \ATMF\Tag::ParseStr($key);
                if ($tag !== null) $tag->Set(\ATMF\Engine::$latestInstance, null);
                return;
            }

            return \ATMF\Engine::$latestInstance->__($key, $val);
        }
    }

    if (!function_exists('__escape')) {
        function __escape($str='') {
            if (\ATMF\Engine::$latestInstance == null)
                throw new \ATMF\Exception('No ATMF instances found.');

            return \ATMF\Engine::$latestInstance->__escape($str);
        }
    }
}
