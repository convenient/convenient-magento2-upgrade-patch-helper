<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry as PatchEntry;
use Ampersand\PatchHelper\Patchfile\Entry\InterceptablePhpFunctions;
use Magento\Framework\ObjectManager\NoninterceptableInterface;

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
        $class = substr($this->appCodeFilepath, strlen('app/code/'), -strlen('.php'));
        $class = str_replace('/', '\\', $class);
        $areas = $this->m2->getAreaConfig();
        $removed = $this->patchEntry->fileWasRemoved();
        if (!$areas) {
            return;
        }

        $original = $removed ? $this->patchEntry->getRemovedPhpTarget($class) : null;
        $ancestors = $original['ancestors'] ?? [];
        if (!$removed && !class_exists($class, false) && !interface_exists($class, false)) {
            $ancestors = $this->patchEntry->getDeclaredPhpAncestors($class);
            if (!$ancestors && !$this->hasDirectPlugins($class, $areas)) {
                return;
            }
        }
        $target = null;
        try {
            if (!$removed && (class_exists($class) || interface_exists($class, false))) {
                $target = new \ReflectionClass($class);
            }
        } catch (\Throwable $error) {
            // A missing parent prevents reflection, but the patch still identifies changes to direct targets.
            $loadError = $error->getMessage();
        }

        // Reflection gives us the full hierarchy. If autoloading failed, use only the declared parents
        // and interfaces so unrelated failures (e.g. Magento's test framework) stay quiet.
        if ($target && $target->isFinal()) {
            // Becoming final disables the original hooks. Already-final classes have no interceptable methods.
            $original = $this->patchEntry->getRemovedPhpTarget($class);
            $ancestors = $original['ancestors'];
        } elseif ($target) {
            $ancestors = $this->getAncestorTypes($target);
        }
        if (in_array(NoninterceptableInterface::class, $ancestors, true)) {
            return;
        }
        $plugins = $this->getPluginClasses(array_merge($ancestors, [$class]), $areas);
        if (!$plugins) {
            return;
        }

        $added = !$removed && $this->patchEntry->fileWasAdded();
        if (!$removed && !$target && ($added || $ancestors || isset($loadError))) {
            $reason = $loadError ?? 'class could not be loaded.';
            $this->patchEntry->addDiagnostic("Could not inspect plugin target $class: $reason");
            if ($added) {
                return;
            }
        }
        if ($original !== null) {
            $type = Checks::TYPE_METHOD_PLUGIN_DISABLED;
            $targetMethods = $this->getRemovedMethods($class, $original);
        } elseif ($added) {
            $type = Checks::TYPE_METHOD_PLUGIN_ENABLED;
            $targetMethods = $this->getInterceptableMethods($target);
        } else {
            $type = Checks::TYPE_METHOD_PLUGIN;
            $targetMethods = $this->patchEntry->getAffectedInterceptablePhpFunctions();
        }
        if (!$targetMethods) {
            return;
        }

        // Match before, after and around hooks to the affected public methods on the target.
        foreach ($plugins as $plugin) {
            foreach ($this->getPluginMethods($plugin, $class) as $method) {
                if (!preg_match('/^(before|after|around)(.+)$/', $method, $matches)) {
                    continue;
                }
                if (empty($targetMethods[strtolower($matches[2])])) {
                    continue;
                }
                if ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                    $this->ignored[$type][] = "$plugin::$method";
                } else {
                    $this->warnings[$type][] = "$plugin::$method";
                }
            }
        }
    }

    /**
     * Only follow original parents and traits for matched plugins. A child can inherit save()
     * from Magento\Framework\Model\AbstractModel without declaring it in the deleted file.
     *
     * @param array{ancestors: string[], parents: string[], methods: array<string, bool>} $target
     * @return array<string, bool>
     */
    private function getRemovedMethods(string $class, array $target): array
    {
        $methods = [];
        $seen = [$class => true];
        $pending = [[$class, $this->patchEntry->getPath(), $target]];
        while ($pending) {
            list($class, $file, $target) = array_pop($pending);
            $methods += $target['methods'];
            foreach ($target['parents'] as $parent) {
                if (isset($seen[$parent])) {
                    continue;
                }
                $seen[$parent] = true;
                $path = $this->getParentVendorPath($class, $file, $parent);
                if ($path !== null) {
                    $pending[] = [$parent, $path, $this->patchEntry->getRemovedPhpTarget($parent, $path)];
                }
            }
        }
        return $methods;
    }

    /** Resolve the parent's vendor path so the patch entry can read it from the original tree. */
    private function getParentVendorPath(string $class, string $file, string $parent): ?string
    {
        $parts = explode('/', str_replace('\\', '/', $parent), 3);
        if (!isset($parts[2])) {
            return null;
        }
        list($vendor, $module, $relative) = $parts;
        // A removed module has no registered path. Its files still share a root.
        $namespace = "$vendor\\$module\\";
        $suffix = str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
        if (str_starts_with($class, $namespace) && str_ends_with($file, $suffix)) {
            $root = substr($file, 0, -strlen($suffix));
        } else {
            $root = array_search("{$vendor}_$module", $this->m2->getListOfPathsToModules(), true)
                ?: array_search(strtolower("$vendor/$module"), $this->m2->getListOfPathsToLibrarys(), true);
        }
        return $root && str_starts_with($root, 'vendor/') ? $root . $relative . '.php' : null;
    }

    /**
     * Only autoload direct targets and types that could inherit plugins. Composer can also
     * resolve files that declare no class, such as Magento's Phrase/__.php.
     *
     * @param string $class
     * @param array<string, array<string, mixed>> $areas
     * @return bool
     */
    private function hasDirectPlugins(string $class, array $areas): bool
    {
        foreach ($areas as $config) {
            if (isset($config[$class]['plugins']) || isset($config["\\$class"]['plugins'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Merge declarations by plugin name in each area so a child can override or disable an inherited plugin.
     * Report the same plugin class only once when it applies in multiple areas.
     *
     * @param string[] $types
     * @param array<string, array<string, mixed>> $areas
     * @return string[]
     */
    private function getPluginClasses(array $types, array $areas): array
    {
        $plugins = [];
        $global = $areas['global'] ?? [];
        $globalPlugins = [];
        foreach ($types as $type) {
            $globalPlugins[$type] = $this->getDeclarations($type, $global);
        }
        foreach ($areas as $area => $config) {
            $declarations = [];
            foreach ($types as $type) {
                $declarations = array_replace_recursive(
                    $declarations,
                    $globalPlugins[$type],
                    $area === 'global' ? [] : $this->getDeclarations($type, $config)
                );
            }
            foreach ($declarations as $declaration) {
                if (!empty($declaration['disabled']) || !isset($declaration['instance'])) {
                    continue;
                }
                // In the test module's di.xml, somethingVirtualPlugin maps to
                // Ampersand\Test\Plugin\AdobeImsUserProfileVirtual. Filtering the alias
                // first would discard this plugin when using --vendor-namespaces Ampersand.
                $plugin = $this->resolveVirtualType($declaration['instance'], $config, $global);
                if ($this->matchesNamespace($plugin)) {
                    $plugins[$plugin] = $plugin;
                }
            }
        }
        return array_values($plugins);
    }

    /**
     * Magento's PluginListGenerator::merge() strips leading backslashes in declaration order.
     * Only inspect the order of the full config when both spellings occur in the same scope.
     *
     * @param string $type
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function getDeclarations(string $type, array $config): array
    {
        $prefixed = "\\$type";
        if (!isset($config[$type]['plugins'], $config[$prefixed]['plugins'])) {
            return $config[$type]['plugins'] ?? $config[$prefixed]['plugins'] ?? [];
        }
        $entries = array_intersect_key($config, [$type => true, $prefixed => true]);
        return array_replace_recursive(...array_column($entries, 'plugins'));
    }

    /**
     * Follow the parent and interface order used by Magento\Framework\Code\Reader\ClassReader::getParents().
     *
     * @param \ReflectionClass<object> $target
     * @return string[]
     */
    private function getAncestorTypes(\ReflectionClass $target): array
    {
        $types = [];
        $interfaces = $target->getInterfaceNames();
        if ($parent = $target->getParentClass()) {
            $types = $this->getAncestorTypes($parent);
            $types[] = $parent->getName();
            $interfaces = array_diff($interfaces, $parent->getInterfaceNames());
        }
        return array_merge($types, $interfaces);
    }

    /**
     * Follow virtual types to the concrete plugin class, stopping if an alias repeats.
     *
     * @param string $plugin
     * @param array<string, mixed> $config
     * @param array<string, mixed> $global
     * @return string
     */
    private function resolveVirtualType(string $plugin, array $config, array $global): string
    {
        $plugin = ltrim($plugin, '\\');
        $seen = [];
        // Compiled DI stores virtual types in instanceTypes, while uncompiled DI uses type.
        while (!isset($seen[$plugin])) {
            $seen[$plugin] = true;
            $type = $config['instanceTypes'][$plugin] ?? $config[$plugin]['type']
                ?? $global['instanceTypes'][$plugin] ?? $global[$plugin]['type'] ?? null;
            if (!is_string($type) || $type === '') {
                break;
            }
            $plugin = ltrim($type, '\\');
        }
        return $plugin;
    }

    /**
     * Default to third-party plugins unless the user selected specific vendor namespaces.
     *
     * @param string $plugin
     * @return bool
     */
    private function matchesNamespace(string $plugin): bool
    {
        if ($this->vendorNamespaces === []) {
            return !str_starts_with($plugin, 'Magento');
        }
        foreach ($this->vendorNamespaces as $namespace) {
            if ($namespace !== '' && str_starts_with($plugin, $namespace)) {
                return true;
            }
        }
        return false;
    }

    /**
     * For a newly added target, match the public methods Magento can generate an interceptor for.
     *
     * @param \ReflectionClass<object> $target
     * @return array<string, bool>
     */
    private function getInterceptableMethods(\ReflectionClass $target): array
    {
        $methods = [];
        foreach ($target->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                !$method->isInternal() && !$method->isFinal() && !$method->isStatic()
                && InterceptablePhpFunctions::isInterceptableName($method->getName())
            ) {
                $methods[strtolower($method->getName())] = true;
            }
        }
        return $methods;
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
