<?php

namespace Ampersand\PatchHelper\Helper;

use Ampersand\PatchHelper\Helper\Magento2Instance\CompiledPluginMetadata;
use Ampersand\PatchHelper\Helper\Magento2Instance\DatabaseSchemaDefinitions;
use Ampersand\PatchHelper\Helper\Magento2Instance\GraphQlSchemaDefinitions;
use Ampersand\PatchHelper\Helper\Magento2Instance\HyvaCmsDefinitions;
use Ampersand\PatchHelper\Helper\Magento2Instance\WebApiRestDefinitions;
use Ampersand\PatchHelper\Patchfile\InstalledFiles;
use Ampersand\PatchHelper\Service\ConsoleCommandCompatibility;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager\ConfigLoader\Compiled;
use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Config\ConfigOptionsListConstants;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Interception\PluginListGenerator;
use Magento\Framework\ObjectManager\ConfigInterface;
use Magento\Framework\View\Design\FileResolution\Fallback\Resolver\Minification;
use Magento\Framework\View\Design\FileResolution\Fallback\Resolver\Simple;
use Magento\Framework\View\Design\Theme\ThemeList;
use Magento\Store\Model\StoreManagerInterface;

class Magento2Instance
{
    /** @var \Magento\Framework\ObjectManagerInterface $objectManager */
    private $objectManager;

    /** @var \Magento\Framework\ObjectManager\ConfigInterface */
    private $config;

    /** @var array<string, string> */
    private $listOfThemeCodesToPaths = [];

    /** @var \Magento\Framework\View\Design\ThemeInterface[] */
    private $hyvaBaseThemes = [];

    /** @var \Magento\Theme\Model\Theme[] */
    private $customFrontendThemes = [];

    /** @var \Magento\Theme\Model\Theme[] */
    private $customAdminThemes = [];

    /** @var  \Magento\Framework\View\Design\FileResolution\Fallback\Resolver\Minification */
    private $minificationResolver;

    /** @var \Magento\Framework\View\Design\FileResolution\Fallback\Resolver\Simple */
    private $simpleResolver;

    /** @var  string[] */
    private $listOfXmlFiles = [];

    /** @var  string[] */
    private $listOfHtmlFiles = [];

    /** @var string[] */
    private $listOfGraphQlSchemaFiles = [];

    /** @var array<string, array<int, string>>  */
    private $dbSchemaThirdPartyAlteration = [];

    /** @var  array<string, string> */
    private $dbSchemaPrimaryDefinition = [];

    /** @var array<string, array<int, string>> */
    private $webApiRestRouteDefinitions = [];

    /** @var array<string, array<int, string>> */
    private $graphQlRootFieldDefinitions = [];

    /** @var array<string, array<string, mixed>> */
    private $hyvaCmsComponentDefinitions = [];

    /** @var array<string, string> */
    private $hyvaCmsIncludePaths = [];

    /** @var array<string, array<string, mixed>> */
    private $hyvaCmsFragments = [];

    /** @var  array<string, array<string, mixed>> */
    private $areaConfig = [];

    /** @var  array<string, string> */
    private $listOfPathsToModules = [];

    /** @var array<string, string|null> Disabled module names and their directories, if still installed. */
    private $disabledModules = [];

    /** @var  array<string, string> */
    private $listOfPathsToLibrarys = [];

    /** @var  array<string, string> */
    private $listOfThemeDirectories = [];

    /** @var array<string, string> */
    private $themeIds = [];

    /** @var array<string, array<string, string>> */
    private $childThemeDirectories = [];

    /** @var  array<string, string> */
    private $listOfHyvaThemeDirectories = [];

    /** @var  array<string, string> */
    private $listOfHyvaThemeFallbackDirectories = [];

    /** @var \Throwable[]  */
    private $bootErrors = [];

    /**
     * @param string $path
     * @param bool $includeDisabledModules
     */
    public function __construct(string $path, bool $includeDisabledModules = false)
    {
        require_once rtrim($path, '/') . '/app/bootstrap.php';

        // Uncompiled DI can autoload console commands while checking for plugins.
        // Symfony 7 rejects commands missing execute(): int even if they never run.
        $loader = ConsoleCommandCompatibility::register($path);
        try {
            $bootstrap = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
        } finally {
            // Limit the workaround to bootstrap, even if it throws.
            if ($loader !== null) {
                spl_autoload_unregister($loader);
            }
        }
        $objectManager = $bootstrap->getObjectManager();
        $this->objectManager = $objectManager;

        $this->config = $objectManager->get(ConfigInterface::class);

        // Frontend theme
        $this->minificationResolver = $objectManager->get(Minification::class);
        $this->simpleResolver = $objectManager->get(Simple::class);

        // Config per area
        $configLoader = $objectManager->get(\Magento\Framework\ObjectManager\ConfigLoaderInterface::class);
        $this->areaConfig['adminhtml'] = $configLoader->load('adminhtml');
        $this->areaConfig['frontend'] = $configLoader->load('frontend');
        $this->areaConfig['graphql'] = $configLoader->load('graphql');
        $this->areaConfig['crontab'] = $configLoader->load('crontab');
        $this->areaConfig['webapi_rest'] = $configLoader->load('webapi_rest');
        $this->areaConfig['webapi_soap'] = $configLoader->load('webapi_soap');
        $this->areaConfig['global'] = $configLoader->load('global');

        // Load custom areas, some customisations can be quite the surprise
        foreach ($objectManager->get(\Magento\Framework\App\AreaList::class)->getCodes() as $areaCode) {
            if (!isset($this->areaConfig[$areaCode])) {
                $this->areaConfig[$areaCode] = $configLoader->load($areaCode);
            }
        }
        if ($configLoader instanceof Compiled) {
            // Compiled area config already contains preferences. Magento stores plugin declarations separately.
            $this->loadCompiledPluginDeclarations();
        }

        // Keep disabled names even when only the original module.xml remains.
        if (!$includeDisabledModules) {
            $states = $objectManager->get(DeploymentConfig::class)->get(ConfigOptionsListConstants::KEY_MODULES, []);
            foreach ($states as $name => $state) {
                if (in_array($state, [0, '0', false], true)) {
                    $this->disabledModules[$name] = null;
                }
            }
        }

        $dirList = $objectManager->get(DirectoryList::class);
        // List of modules and their relative paths
        foreach ($objectManager->get(\Magento\Framework\Module\FullModuleList::class)->getNames() as $moduleName) {
            $dir = $objectManager->get(\Magento\Framework\Module\Dir::class)->getDir($moduleName);
            if (array_key_exists($moduleName, $this->disabledModules)) {
                $this->disabledModules[$moduleName] = realpath($dir) ?: null;
                continue;
            }
            $dir = sanitize_filepath($dirList->getRoot(), $dir) . '/';
            $this->listOfPathsToModules[$dir] = $moduleName;
        }

        ksort($this->listOfPathsToModules);

        $componentRegistrar = $objectManager->get(ComponentRegistrar::class);
        $this->listOfThemeCodesToPaths = $componentRegistrar->getPaths(ComponentRegistrar::THEME);
        foreach ($componentRegistrar->getPaths(ComponentRegistrar::LIBRARY) as $lib => $libPath) {
            $libPath = sanitize_filepath($dirList->getRoot(), $libPath) . '/';
            $this->listOfPathsToLibrarys[$libPath] = $lib;
        }

        $modulePaths = $this->listProjectFiles();
        try {
            $this->prepareDbSchemaXmlData();
        } catch (\Throwable $throwable) {
            $this->bootErrors[] = $throwable;
        }
        try {
            $this->prepareWebApiRestXmlData();
        } catch (\Throwable $throwable) {
            $this->bootErrors[] = $throwable;
        }
        try {
            $this->prepareGraphQlSchemaData();
        } catch (\Throwable $throwable) {
            $this->bootErrors[] = $throwable;
        }

        try {
            $this->prepareHyvaCmsData($modulePaths);
        } catch (\Throwable $throwable) {
            $this->bootErrors[] = $throwable;
        }

        $this->prepareThemes();
    }

    /**
     * Prepare theme configuration with additional support for Hyva handling
     *
     * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/issues/75
     *
     * - Get path of all theme directories so we know whether to handle a file diff
     * - Collect lists of
     *     - admin themes
     *     - frontend themes
     *         - normal magento frontend themes
     *         - hyva base themes (starting with Hyva/
     *         - extensions to hyva base themes (with a Hyva/ theme in the parent chain
     *
     * @return void
     */
    private function prepareThemes()
    {
        $themeList = $this->objectManager->get(ThemeList::class);
        foreach ($themeList as $theme) {
            // ignore Magento themes
            if (str_starts_with($theme->getCode(), 'Magento/')) {
                continue;
            }
            switch ($theme->getArea()) {
                case Area::AREA_FRONTEND:
                    $this->customFrontendThemes[$theme->getCode()] = $theme;
                    break;
                case Area::AREA_ADMINHTML:
                    $this->customAdminThemes[$theme->getCode()] = $theme;
                    break;
            }
        }
        unset($theme);

        /*
         * Collect a list of hyva fallback themes
         *
         * If we fail to connect to the database just assume any non-core magento theme can be a fallback for reporting
         * we would rather over-report than under-report
         */
        try {
            $themeFallbackPaths = [];
            $scopeConfig = $this->objectManager->get(ScopeConfigInterface::class);
            $stores = $this->objectManager->get(StoreManagerInterface::class)->getStores();
            if (empty($stores)) {
                throw new \RuntimeException('Store configuration is unavailable');
            }
            foreach ($stores as $store) {
                if (!$scopeConfig->isSetFlag('hyva_theme_fallback/general/enable', 'store', $store->getCode())) {
                    continue;
                }
                $themeFallbackPaths[] = $scopeConfig->getValue(
                    'hyva_theme_fallback/general/theme_full_path',
                    'store',
                    $store->getCode()
                );
            }
        } catch (\Throwable $throwable) {
            $themeFallbackPaths = null;
        }
        $this->collectThemeDirectories($themeFallbackPaths);
    }

    /**
     * Registered roots cover every module subdirectory. Magento's fallback rules also return
     * non-theme paths such as lib/web and module directories.
     *
     * @param string[]|null $fallbackPaths Configured fallback themes, or null when stores are unavailable.
     * @return void
     */
    private function collectThemeDirectories(?array $fallbackPaths): void
    {
        $root = $this->getMagentoRoot() . '/';
        $paths = $this->getListOfThemeCodesToPaths();
        foreach ($paths as $id => $path) {
            if (str_starts_with($path, $root)) {
                $this->listOfThemeDirectories[$id] = rtrim(substr($path, strlen($root)), '/') . '/';
                $this->themeIds[realpath($path) ?: $path] = $id;
            }
        }

        foreach (['frontend', 'adminhtml'] as $area) {
            foreach ($this->getCustomThemes($area) as $theme) {
                $code = $theme->getCode();
                $childId = "$area/$code";
                if (!isset($this->listOfThemeDirectories[$childId])) {
                    continue;
                }
                $child = $paths[$childId];
                $dirs = [];
                $base = null;
                for ($current = $theme; $current; $current = $current->getParentTheme()) {
                    $id = $area . '/' . $current->getCode();
                    if (!isset($this->listOfThemeDirectories[$id])) {
                        continue;
                    }
                    $dirs[$id] = $this->listOfThemeDirectories[$id];
                    if ($id !== $childId) {
                        $this->childThemeDirectories[$id][$childId] = $child;
                    }
                    // Hyva/default and Hyva/default-csp can provide different templates.
                    if (!$base && str_starts_with($current->getCode(), 'Hyva/')) {
                        $base = $current;
                    }
                }
                if ($area !== 'frontend') {
                    continue;
                }
                if ($base) {
                    $this->hyvaBaseThemes[$code] = $base;
                    $this->listOfHyvaThemeDirectories += $dirs;
                } elseif ($fallbackPaths === null || in_array($childId, $fallbackPaths, true)) {
                    $this->listOfHyvaThemeFallbackDirectories += $dirs;
                }
            }
        }
    }

    /**
     * @return \Magento\Framework\ObjectManagerInterface
     */
    public function getObjectManager()
    {
        return $this->objectManager;
    }

    /**
     * Index contributors once, using the same logical paths as the installed file scan.
     *
     * @return array<string, string> Scanned module paths and names.
     */
    private function listProjectFiles(): array
    {
        $root = $this->getMagentoRoot();
        $files = new InstalledFiles($root, null, $this);
        foreach ($files->iteratePaths() as $path) {
            if (str_ends_with($path, '.xml')) {
                $this->listOfXmlFiles[] = "$root/$path";
            } elseif (str_ends_with($path, '.html')) {
                $this->listOfHtmlFiles[] = "$root/$path";
            } elseif (
                str_ends_with($path, '/schema.graphqls')
                && !str_contains($path, '/tests/') && !str_contains($path, '/dev/tools/')
            ) {
                $this->listOfGraphQlSchemaFiles[] = "$root/$path";
            }
        }
        sort($this->listOfXmlFiles);
        sort($this->listOfHtmlFiles);
        sort($this->listOfGraphQlSchemaFiles);
        return $files->getModulePaths();
    }

    /**
     * Prepare the db schema xml data so we have a map of tables to their primary definitions, and alterations
     * @return void
     */
    private function prepareDbSchemaXmlData()
    {
        $definitions = new DatabaseSchemaDefinitions($this->objectManager, $this->getListOfXmlFiles());
        $definitions->prepare();
        $this->dbSchemaThirdPartyAlteration = $definitions->getThirdPartyAlterations();
        $this->dbSchemaPrimaryDefinition = $definitions->getPrimaryDefinitions();
    }

    /**
     * Restore the plugin declarations absent from compiled DI. If one area cannot be read,
     * report incomplete coverage through getBootErrors() and continue with the remaining areas.
     *
     * @return void
     */
    private function loadCompiledPluginDeclarations(): void
    {
        try {
            if (!class_exists(PluginListGenerator::class)) {
                throw new \RuntimeException('the installed Magento version has no plugin metadata loader');
            }
            $generator = $this->objectManager->get(PluginListGenerator::class);
        } catch (\Throwable $error) {
            $this->bootErrors[] = new \RuntimeException(
                'Compiled plugin coverage is incomplete: ' . $error->getMessage(),
                0,
                $error
            );
            return;
        }
        foreach (array_keys($this->areaConfig) as $area) {
            try {
                foreach (CompiledPluginMetadata::loadArea($area, [$generator, 'load']) as $class => $plugins) {
                    $this->areaConfig[$area][$class]['plugins'] = $plugins;
                }
            } catch (\Throwable $error) {
                $this->bootErrors[] = new \RuntimeException(
                    "Compiled plugin coverage is incomplete for $area: " . $error->getMessage(),
                    0,
                    $error
                );
            }
        }
    }

    /**
     * @return array<string, string>
     */
    public function getDbSchemaPrimaryDefinition()
    {
        return $this->dbSchemaPrimaryDefinition;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getDbSchemaThirdPartyAlteration()
    {
        return $this->dbSchemaThirdPartyAlteration;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getWebApiRestRouteDefinitions()
    {
        return $this->webApiRestRouteDefinitions;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getGraphQlRootFieldDefinitions()
    {
        return $this->graphQlRootFieldDefinitions;
    }

    /** @return array<string, array<string, mixed>> */
    public function getHyvaCmsComponentDefinitions()
    {
        return $this->hyvaCmsComponentDefinitions;
    }

    /** @return array<string, string> */
    public function getHyvaCmsIncludePaths()
    {
        return $this->hyvaCmsIncludePaths;
    }

    /** @return array<string, array<string, mixed>> */
    public function getHyvaCmsFragments()
    {
        return $this->hyvaCmsFragments;
    }

    /**
     * @param array<string, string> $modulePaths
     * @return void
     */
    private function prepareHyvaCmsData(array $modulePaths)
    {
        $definitions = new HyvaCmsDefinitions($this->getMagentoRoot(), $modulePaths);
        $definitions->prepare();
        $this->hyvaCmsComponentDefinitions = $definitions->getComponents();
        $this->hyvaCmsIncludePaths = $definitions->getIncludePaths();
        $this->hyvaCmsFragments = $definitions->getFragments();
    }

    /**
     * Prepare a map of REST route identities to every webapi.xml that contributes to them.
     *
     * @return void
     */
    private function prepareWebApiRestXmlData()
    {
        $rootDir = $this->getMagentoRoot();
        $definitions = new WebApiRestDefinitions($rootDir, $this->getListOfXmlFiles());
        $this->bootErrors = array_merge($this->bootErrors, $definitions->prepare());
        $this->webApiRestRouteDefinitions = $definitions->getRouteDefinitions();
    }

    /**
     * Prepare a map of GraphQL field identities to every schema.graphqls that contributes to them.
     *
     * @return void
     */
    private function prepareGraphQlSchemaData()
    {
        $rootDir = $this->getMagentoRoot();
        $definitions = new GraphQlSchemaDefinitions($rootDir, $this->listOfGraphQlSchemaFiles);
        $this->bootErrors = array_merge($this->bootErrors, $definitions->prepare());
        $this->graphQlRootFieldDefinitions = $definitions->getRootFieldDefinitions();
    }

    /**
     * @return string[]
     */
    public function getListOfHtmlFiles()
    {
        return $this->listOfHtmlFiles;
    }

    /**
     * @return string[]
     */
    public function getListOfThemeDirectories()
    {
        return $this->listOfThemeDirectories;
    }

    /**
     * @return string[]
     */
    public function getListOfHyvaThemeDirectories()
    {
        return $this->listOfHyvaThemeDirectories;
    }

    /**
     * @return string[]
     */
    public function getListOfHyvaThemeFallbackDirectories()
    {
        return $this->listOfHyvaThemeFallbackDirectories;
    }

    /**
     * @return array|\Throwable[]
     */
    public function getBootErrors()
    {
        return $this->bootErrors;
    }

    /**
     * @return string[]
     */
    public function getListOfXmlFiles()
    {
        return $this->listOfXmlFiles;
    }

    /**
     * @return Minification
     */
    public function getMinificationResolver()
    {
        return $this->minificationResolver;
    }

    /**
     * @return Simple
     */
    public function getSimpleResolver()
    {
        return $this->simpleResolver;
    }

    /**
     * @return \Magento\Theme\Model\Theme[]
     */
    public function getCustomThemes(string $area)
    {
        switch ($area) {
            case Area::AREA_FRONTEND:
                return $this->customFrontendThemes;
            case Area::AREA_ADMINHTML:
                return $this->customAdminThemes;
        }

        return  [];
    }

    /**
     * @return \Magento\Framework\View\Design\ThemeInterface[] Nearest Hyva base keyed by storefront theme code.
     */
    public function getHyvaBaseThemes()
    {
        return $this->hyvaBaseThemes;
    }

    /**
     * @return string[]
     */
    public function getListOfThemeCodesToPaths()
    {
        return $this->listOfThemeCodesToPaths;
    }

    /**
     * @param string $file
     * @return string|null
     */
    public function getThemeId(string $file): ?string
    {
        // Resolve linked theme directories, but keep a linked file in the theme that declares it.
        $directory = dirname($file);
        $directory = (realpath($directory) ?: $directory) . '/';
        foreach ($this->themeIds as $dir => $id) {
            if (str_starts_with($directory, $dir . '/')) {
                return $id;
            }
        }
        return null;
    }

    /**
     * A registered admin theme can live anywhere, e.g. vendor/magento/theme-adminhtml-backend.
     *
     * @param string $file
     * @return string|null
     */
    public function getThemeArea(string $file): ?string
    {
        $id = $this->getThemeId($file);
        return $id === null ? null : explode('/', $id, 2)[0];
    }

    /**
     * @param string $source
     * @return array<string, string>|null Descendants keyed by theme ID, or null outside a theme.
     */
    public function getChildThemeDirectories(string $source): ?array
    {
        $id = $this->getThemeId($source);
        // A theme with no children still owns its files. Its parent cannot override them.
        return $id === null ? null : ($this->childThemeDirectories[$id] ?? []);
    }

    /**
     * @return ConfigInterface
     */
    public function getConfig()
    {
        return $this->config;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getAreaConfig()
    {
        return $this->areaConfig;
    }

    /**
     * @return string[]
     */
    public function getListOfPathsToModules()
    {
        return $this->listOfPathsToModules;
    }

    /**
     * @return array<string, string|null>
     */
    public function getDisabledModules(): array
    {
        return $this->disabledModules;
    }

    /**
     * @param string $path
     * @return string
     */
    public function getModuleFromPath(string $path)
    {
        $root = rtrim($this->getMagentoRoot(), '/') . '/';
        $path = str_replace($root, '', $path);

        $module = '';
        foreach ($this->getListOfPathsToModules() as $modulePath => $moduleName) {
            if (str_starts_with($path, $modulePath)) {
                $module = $moduleName;
                break;
            }
        }
        return $module;
    }

    /**
     * @return string
     */
    public function getMagentoRoot()
    {
        return $this->objectManager->get(DirectoryList::class)->getRoot();
    }

    /**
     * @return string[]
     */
    public function getListOfPathsToLibrarys(): array
    {
        return $this->listOfPathsToLibrarys;
    }
}
