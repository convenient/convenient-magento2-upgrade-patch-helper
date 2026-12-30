<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Patchfile\Entry\InterceptablePhpFunctions;
use Magento\Framework\App\ActionInterface;
use Magento\Framework\App\Area;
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
                // A newly final class can drop the parent that supplied its plugin in the same upgrade.
                $previous = $this->patchEntry->fileWasModified()
                    ? $this->patchEntry->getRemovedPhpTarget($class) : null;
                if (empty($previous['ancestors'])) {
                    return;
                }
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
            $original = $previous ?? $this->patchEntry->getRemovedPhpTarget($class);
            $ancestors = $original['ancestors'];
        } elseif ($target) {
            $ancestors = $this->getAncestorTypes($target);
        }
        // For removed or newly final classes, the original file only names the immediate parents and interfaces.
        // Follow them to find plugins registered higher up the hierarchy.
        if ($original !== null && $ancestors) {
            $base = $original['parents'][0] ?? null;
            $ancestors = $this->getOriginalAncestors($class, $this->patchEntry->getPath(), $ancestors, $base);
        }
        if (in_array(NoninterceptableInterface::class, $ancestors, true)) {
            return;
        }
        $actionArea = ($removed || ($target && $target->isInstantiable()))
            && in_array(ActionInterface::class, $ancestors, true)
            ? $this->getActionArea($class, $areas)
            : null;
        $plugins = $this->getPluginClasses(array_merge($ancestors, [$class]), $areas, $actionArea);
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
            $targetMethods = $this->getRemovedMethods($class, $this->patchEntry->getPath(), $original);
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
        foreach ($plugins as $plugin => $registrations) {
            $direct = isset($registrations[$class]);
            foreach ($this->getPluginMethods($plugin, $class) as $method) {
                if (!preg_match('/^(before|after|around)(.+)$/', $method, $matches)) {
                    continue;
                }
                $name = strtolower($matches[2]);
                if (!isset($targetMethods[$name])) {
                    continue;
                }
                $change = $targetMethods[$name];
                if (!$direct && ($added || $removed)) {
                    // One registration can expose a new hook even if another already declares the method.
                    $implementationOnly = false;
                    foreach (array_keys($registrations) as $owner) {
                        if ($removed) {
                            // The registered type may have changed or disappeared in the upgrade too.
                            $path = $this->getParentVendorPath($class, $this->patchEntry->getPath(), $owner);
                            if ($path === null) {
                                continue;
                            }
                            $source = $this->patchEntry->getRemovedPhpTarget($owner, $path);
                            if (
                                !empty($source['missing'])
                                || isset($this->getRemovedMethods($owner, $path, $source, true)[$name])
                            ) {
                                continue;
                            }
                        } elseif (method_exists($owner, $name) && (new \ReflectionMethod($owner, $name))->isPublic()) {
                            continue;
                        }
                        $implementationOnly = true;
                        break;
                    }
                    if (!$implementationOnly) {
                        continue;
                    }
                }
                // For a before hook, only the body matters when the return type also changes.
                if ($matches[1] === 'before' && $change === InterceptablePhpFunctions::RETURN_TYPE_AND_BODY) {
                    $change = InterceptablePhpFunctions::BODY_ONLY;
                }
                if (
                    !$direct && $change === InterceptablePhpFunctions::BODY_ONLY
                    && !$this->isPreferredImplementation($class, $registrations, $areas)
                ) {
                    continue;
                }
                // Before hooks never receive the result.
                if (!$direct && $matches[1] === 'before' && $change === InterceptablePhpFunctions::RETURN_TYPE) {
                    continue;
                }
                if (!$change) {
                    $this->ignored[$type][] = "$plugin::$method";
                } else {
                    $this->warnings[$type][] = "$plugin::$method";
                }
            }
        }
    }

    /**
     * Check whether Magento selects this implementation in an area where the inherited plugin applies.
     *
     * @param string $class Changed class
     * @param array<string, string[]> $registrations Active areas by registration type
     * @param array<string, array<string, mixed>> $areas
     * @return bool
     */
    private function isPreferredImplementation(string $class, array $registrations, array $areas): bool
    {
        $global = $this->m2->getConfig()->getPreferences();
        foreach ($registrations as $owner => $scopes) {
            foreach ($scopes as $area) {
                $preferences = $areas[$area]['preferences'] ?? [];
                $preference = $owner;
                $seen = [];
                // Each link can override a global preference in this area.
                while (!isset($seen[$preference])) {
                    $seen[$preference] = true;
                    $next = $this->getDiType($preference, $preferences) ?? $global[$preference] ?? null;
                    if (!$next) {
                        $preference = $this->resolveVirtualType(
                            $preference,
                            $areas[$area] ?? [],
                            $areas['global'] ?? []
                        );
                        if ($preference === $class || $preference === "$class\\Interceptor") {
                            return true;
                        }
                        break;
                    }
                    $preference = ltrim($next, '\\');
                }
            }
        }
        return false;
    }

    /**
     * Find plugins declared further up the original class or interface hierarchy.
     *
     * @param string $class Original class or interface name
     * @param string $file Vendor path of its declaration
     * @param string[] $parents Direct parents and interfaces
     * @param string|null $base Parent class, if present
     * @param array<string, bool> $seen Types on the current inheritance path
     * @return string[] Ancestors in Magento's plugin merge order
     */
    private function getOriginalAncestors(
        string $class,
        string $file,
        array $parents,
        ?string $base,
        array $seen = []
    ): array {
        $seen[$class] = true;
        $types = $interfaces = [];
        foreach ($parents as $parent) {
            if (isset($seen[$parent])) {
                continue;
            }
            $path = $this->getParentVendorPath($class, $file, $parent);
            if ($path !== null) {
                $target = $this->patchEntry->getRemovedPhpTarget($parent, $path);
                $nextBase = $parent === $base ? ($target['parents'][0] ?? null) : null;
                $inherited = $this->getOriginalAncestors($parent, $path, $target['ancestors'], $nextBase, $seen);
                if ($parent === $base) {
                    $types = $inherited;
                } else {
                    // class_implements() lists direct interfaces first, then each interface's parents in reverse.
                    $interfaces = array_merge($interfaces, array_reverse($inherited));
                }
            }
            $types[] = $parent;
        }
        return array_unique(array_merge($types, $interfaces));
    }

    /**
     * Only follow original parents and traits for matched plugins. A child can inherit save()
     * from Magento\Framework\Model\AbstractModel without declaring it in the deleted file.
     *
     * @param array{ancestors: string[], parents: string[], methods: array<string, bool>} $target
     * @param bool $forOwner Include interface methods such as ActionInterface::execute() on the registered type.
     * @return array<string, bool>
     */
    private function getRemovedMethods(string $class, string $file, array $target, bool $forOwner = false): array
    {
        $methods = [];
        $seen = [$class => true];
        $pending = [[$class, $file, $target]];
        while ($pending) {
            list($class, $file, $target) = array_pop($pending);
            $methods += $target['methods'];
            $parents = $target['parents'];
            if ($forOwner) {
                $parents = array_merge($target['ancestors'], $parents);
            }
            foreach ($parents as $parent) {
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
        // Keep excluded overrides until they have masked any interceptable parent method.
        return array_filter($methods);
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
     * Infer whether a controller runs on the storefront or in the admin so we only check plugins
     * that apply there. If the class name is ambiguous, return null to keep checking all areas.
     *
     * Magento's ActionList expands underscores into nested namespaces (product_compare becomes Product\Compare).
     * The backend router prefixes the controller path with Adminhtml.
     *
     * @param string $class Fully qualified controller class name
     * @param array<string, array<string, mixed>> $areas
     * @return string|null The inferred area code, or null when the area is unknown.
     */
    private function getActionArea(string $class, array $areas): ?string
    {
        $parts = explode('\\', $class);
        if (count($parts) < 5) {
            return null;
        }
        [, , $directory, $prefix] = $parts;
        if ($directory !== 'Controller') {
            return null;
        }
        $prefix = strtolower($prefix);
        if ($prefix === Area::AREA_ADMINHTML) {
            return Area::AREA_ADMINHTML;
        }
        // A registered custom area could be using its own router prefix.
        return isset($areas[$prefix]) ? null : Area::AREA_FRONTEND;
    }

    /**
     * Merge declarations by plugin name in each area so a child can override or disable an inherited plugin.
     * Report the same plugin class only once when it applies in multiple areas.
     *
     * @param string[] $types Ancestors followed by the target class or interface
     * @param array<string, array<string, mixed>> $areas
     * @param string|null $actionArea
     * @return array<string, array<string, string[]>> Active areas by plugin class and registration type.
     */
    private function getPluginClasses(array $types, array $areas, ?string $actionArea): array
    {
        $plugins = [];
        $global = $areas['global'] ?? [];
        if ($actionArea !== null) {
            // Merge global declarations into the action's area only. A separate global pass undoes named disables.
            $areas = [$actionArea => $areas[$actionArea] ?? []];
        }
        $globalPlugins = [];
        foreach ($types as $type) {
            $globalPlugins[$type] = $this->getDeclarations($type, $global);
        }
        foreach ($areas as $area => $config) {
            $declarations = [];
            $areaPlugins = [];
            foreach ($types as $type) {
                $areaPlugins[$type] = $area === 'global' ? [] : $this->getDeclarations($type, $config);
                $declarations = array_replace_recursive($declarations, $globalPlugins[$type], $areaPlugins[$type]);
            }
            foreach ($declarations as $name => $declaration) {
                if (!empty($declaration['disabled']) || !isset($declaration['instance'])) {
                    continue;
                }
                // In the test module's di.xml, somethingVirtualPlugin maps to
                // Ampersand\Test\Plugin\AdobeImsUserProfileVirtual. Filtering the alias
                // first would discard this plugin when using --vendor-namespaces Ampersand.
                $plugin = $this->resolveVirtualType($declaration['instance'], $config, $global);
                if (!$this->vendorNamespaces && str_starts_with($plugin, 'Magento')) {
                    continue;
                }
                if ($this->matchesNamespace($plugin)) {
                    // The last type to supply the instance wins, even if a child only changes the sort order.
                    foreach (array_reverse($types) as $type) {
                        if (
                            isset($globalPlugins[$type][$name]['instance'])
                            || isset($areaPlugins[$type][$name]['instance'])
                        ) {
                            $plugins[$plugin][$type][] = $area;
                            break;
                        }
                    }
                }
            }
        }
        return $plugins;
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
     * Look up a preference or virtual type using Magento's last declaration for either spelling of the name.
     *
     * @param string $name
     * @param array<string, mixed> $config
     * @param bool $virtual Virtual types store the target under "type" instead of mapping directly to it.
     * @return string|null
     */
    private function getDiType(string $name, array $config, bool $virtual = false): ?string
    {
        $prefixed = "\\$name";
        if (isset($config[$name], $config[$prefixed])) {
            $entries = array_intersect_key($config, [$name => true, $prefixed => true]);
            if ($virtual) {
                $entries = array_column($entries, 'type');
            }
            return end($entries) ?: null;
        }
        $entry = $config[$name] ?? $config[$prefixed] ?? null;
        return $virtual ? ($entry['type'] ?? null) : $entry;
    }

    /**
     * Follow virtual types to the concrete class, stopping if an alias repeats.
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
            $type = $config['instanceTypes'][$plugin] ?? $this->getDiType($plugin, $config, true)
                ?? $global['instanceTypes'][$plugin] ?? $this->getDiType($plugin, $global, true)
                // Includes aliases loaded separately from app/etc/di.xml.
                ?? $this->m2->getConfig()->getVirtualTypes()[$plugin] ?? null;
            if (!is_string($type) || $type === '') {
                break;
            }
            $plugin = ltrim($type, '\\');
        }
        return $plugin;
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
