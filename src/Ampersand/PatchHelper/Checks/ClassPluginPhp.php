<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry as PatchEntry;

/**
 * Find plugins that may need updating when an upgrade changes the class they intercept.
 * Magento's DI configuration tells us which plugins target a class. The public methods
 * on each plugin tell us which methods of that class it intercepts.
 *
 * For example, if Magento\AdobeIms\Model\UserProfile::getUpdatedAt() changes, report
 * beforeGetUpdatedAt(), aroundGetUpdatedAt() and afterGetUpdatedAt() on its plugins.
 * A change to another method on UserProfile alone would not affect those three hooks.
 *
 * If the whole target disappears, we can still read the plugin declaration and methods.
 * For example, removing Ampersand\Removed\Model\Target disables RemovedTarget::beforeExecute().
 */
class ClassPluginPhp extends AbstractCheck
{
    /**
     * @var string[] $vendorNamespaces
     */
    private $vendorNamespaces = [];

    /**
     * @param Magento2Instance $m2
     * @param PatchEntry $patchEntry
     * @param string $appCodeFilepath
     * @param array<string, array<string, string>> $warnings
     * @param array<string, array<string, string>> $infos
     * @param array<string, array<string, string>> $ignored
     * @param array<int, string> $vendorNamespaces
     */
    public function __construct(
        Magento2Instance $m2,
        PatchEntry $patchEntry,
        string $appCodeFilepath,
        array &$warnings,
        array &$infos,
        array &$ignored,
        array $vendorNamespaces
    ) {
        $this->vendorNamespaces = $vendorNamespaces;
        parent::__construct($m2, $patchEntry, $appCodeFilepath, $warnings, $infos, $ignored);
    }

    /**
     * @return bool
     */
    public function canCheck()
    {
        return pathinfo($this->patchEntry->getPath(), PATHINFO_EXTENSION) === 'php';
    }

    /**
     * Check for plugins on modified methods within this class
     *
     * @return void
     */
    public function check()
    {
        $vendorNamespaces = $this->vendorNamespaces;
        $file = $this->appCodeFilepath;

        $class = ltrim($file, 'app/code/');
        $class = preg_replace('/\\.[^.\\s]{3,4}$/', '', $class);
        $class = str_replace('/', '\\', $class);

        /*
         * Collect a list of non-magento plugins on the given class
         */
        $nonMagentoPlugins = [];

        $areaConfig = $this->m2->getAreaConfig();
        foreach (array_keys($areaConfig) as $area) {
            $tmpClass = $class;
            if (!isset($areaConfig[$area][$tmpClass]['plugins'])) {
                //Search with and without the preceding slash
                $tmpClass = "\\$tmpClass";
            }
            if (isset($areaConfig[$area][$tmpClass]['plugins'])) {
                foreach ($areaConfig[$area][$tmpClass]['plugins'] as $pluginName => $pluginConf) {
                    if (isset($pluginConf['disabled']) && $pluginConf['disabled']) {
                        continue;
                    }
                    if (!isset($pluginConf['instance'])) {
                        continue;
                    }
                    $pluginClass = ltrim($pluginConf['instance'], '\\');

                    // In the test module's di.xml, somethingVirtualPlugin maps to
                    // Ampersand\Test\Plugin\AdobeImsUserProfileVirtual. Filtering the alias
                    // first would discard this plugin when using --vendor-namespaces Ampersand.
                    $pluginClass = $areaConfig[$area][$pluginClass]['type'] ?? $pluginClass;

                    if (!empty($vendorNamespaces)) {
                        foreach ($vendorNamespaces as $vendorNamespace) {
                            if (str_starts_with($pluginClass, $vendorNamespace)) {
                                $nonMagentoPlugins[$pluginClass] = $pluginClass;
                            }
                        }
                    } elseif (!str_starts_with($pluginClass, 'Magento')) {
                        $nonMagentoPlugins[$pluginClass] = $pluginClass;
                    }
                }
            }
        }

        if (empty($nonMagentoPlugins)) {
            return;
        }

        if ($this->patchEntry->fileWasAdded() || $this->patchEntry->fileWasRemoved()) {
            if ($this->patchEntry->fileWasAdded()) {
                try {
                    $tmpMethods = get_class_methods($class);
                    if (is_array($tmpMethods)) {
                        $targetClassMethods = [];
                        foreach ($tmpMethods as $targetClassMethod) {
                            $targetClassMethods[strtolower($targetClassMethod)] = strtolower($targetClassMethod);
                        }
                    }
                    unset($tmpMethods);
                } catch (\Throwable $throwable) {
                    // do nothing
                }
            }

            foreach ($nonMagentoPlugins as $nonMagentoPlugin) {
                // These plugins target a deleted class, all methods need reported
                foreach ($this->getPluginMethods($nonMagentoPlugin, $class) as $method) {
                    $methodName = false;
                    if (str_starts_with($method, 'before')) {
                        $methodName = strtolower(substr($method, 6));
                    }
                    if (str_starts_with($method, 'after')) {
                        $methodName = strtolower(substr($method, 5));
                    }
                    if (str_starts_with($method, 'around')) {
                        $methodName = strtolower(substr($method, 6));
                    }
                    if (!$methodName) {
                        continue;
                    }
                    if (isset($targetClassMethods) && is_array($targetClassMethods) && !empty($targetClassMethods)) {
                        if (isset($targetClassMethods[$methodName])) {
                            if ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                                $this->ignored[Checks::TYPE_METHOD_PLUGIN_ENABLED][] = "$nonMagentoPlugin::$method";
                            } else {
                                $this->warnings[Checks::TYPE_METHOD_PLUGIN_ENABLED][] = "$nonMagentoPlugin::$method";
                            }
                        }
                    } else {
                        // deleted handling
                        if ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                            $this->ignored[Checks::TYPE_METHOD_PLUGIN_DISABLED][] = "$nonMagentoPlugin::$method";
                        } else {
                            $this->warnings[Checks::TYPE_METHOD_PLUGIN_DISABLED][] = "$nonMagentoPlugin::$method";
                        }
                    }
                }
            }
            return;
        }

        /*
         * For this patch entry under examination, get a list of all public functions which could be intercepted
         */
        $affectedInterceptableMethods = $this->patchEntry->getAffectedInterceptablePhpFunctions();
        if (empty($affectedInterceptableMethods)) {
            return;
        }

        foreach ($nonMagentoPlugins as $plugin) {
            /*
             * Gather the list of interception methods in this plugin
             */
            $methodsIntercepted = [];
            foreach ($this->getPluginMethods($plugin, $class) as $method) {
                if (str_starts_with($method, 'before')) {
                    $methodName = strtolower(substr($method, 6));
                    if (!isset($methodsIntercepted[$methodName])) {
                        $methodsIntercepted[$methodName] = [];
                    }
                    $methodsIntercepted[$methodName][] = $method;
                    continue;
                }
                if (str_starts_with($method, 'after')) {
                    $methodName = strtolower(substr($method, 5));
                    if (!isset($methodsIntercepted[$methodName])) {
                        $methodsIntercepted[$methodName] = [];
                    }
                    $methodsIntercepted[$methodName][] = $method;
                    continue;
                }
                if (str_starts_with($method, 'around')) {
                    $methodName = strtolower(substr($method, 6));
                    if (!isset($methodsIntercepted[$methodName])) {
                        $methodsIntercepted[$methodName] = [];
                    }
                    $methodsIntercepted[$methodName][] = $method;
                    continue;
                }
            }

            /*
             * Cross reference them with the methods affected in the patch, if there's an intersection the patch
             * has updated a public method which has a plugin against it
             */
            $intersection = array_filter(array_intersect_key($methodsIntercepted, $affectedInterceptableMethods));

            if (!empty($intersection)) {
                foreach ($intersection as $methods) {
                    foreach ($methods as $method) {
                        if ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                            $this->ignored[Checks::TYPE_METHOD_PLUGIN][] = "$plugin::$method";
                        } else {
                            $this->warnings[Checks::TYPE_METHOD_PLUGIN][] = "$plugin::$method";
                        }
                    }
                }
            }
        }
    }

    /**
     * A plugin can remain in DI after its class or a dependency has been removed.
     * For example, if one plugin on UserProfile extends a missing parent, autoloading it
     * throws. Record which plugin failed and return no methods for that plugin so we
     * can still inspect the other plugins on UserProfile.
     *
     * @return string[]
     */
    private function getPluginMethods(string $plugin, string $class): array
    {
        try {
            if (class_exists($plugin) || interface_exists($plugin, false)) {
                return get_class_methods($plugin);
            }
            $reason = 'class could not be loaded.';
        } catch (\Throwable $error) {
            $reason = $error->getMessage();
        }
        $this->patchEntry->addDiagnostic("Could not inspect plugin $plugin for $class: $reason");
        return [];
    }
}
