<?php

namespace Magento\Framework\Config;

class ConfigOptionsListConstants
{
    public const KEY_MODULES = 'modules';
}

namespace Magento\Framework\Component;

class ComponentRegistrar
{
    public const THEME = 'theme';
    public const LIBRARY = 'library';
}

namespace Magento\Framework\App;

define('BP', dirname(__DIR__));

class Area
{
    public const AREA_FRONTEND = 'frontend';
    public const AREA_ADMINHTML = 'adminhtml';
}

// Supply the unfiltered module list and deployment config to the real Magento2Instance.
class Bootstrap
{
    public static function create() { return new self(); }
    public function getObjectManager() { return $this; }
    public function getRoot() { return BP; }
    public function getNames() { return ['Example_Enabled', 'Example_Disabled', 'Example_Unlisted']; }
    public function getDir($name) { return BP . '/vendor/' . strtolower(str_replace('_', '/', $name)); }

    public function get($key, $default = null)
    {
        if ($key === 'modules') {
            return ['Example_Enabled' => 1, 'Example_Disabled' => 0];
        }
        return $key === \Magento\Framework\View\Design\Theme\ThemeList::class ? [] : $this;
    }

    public function load() { return []; }
    public function getCodes() { return []; }
    public function getPaths() { return []; }
    public function getStores() { return []; }
}
