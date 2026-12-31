<?php

namespace Ampersand\PatchHelper\Helper\Magento2Instance;

use Ampersand\PatchHelper\Helper\Magento2Instance;

/** Resolve plugin registrations and preferred implementations in Magento's global and area DI configuration. */
class PluginConfiguration
{
    /** @var Magento2Instance */
    private $m2;

    public function __construct(Magento2Instance $m2)
    {
        $this->m2 = $m2;
    }

    /**
     * Check for direct plugin declarations before attempting to autoload the target.
     *
     * @param string $class
     * @return bool
     */
    public function hasDirectPlugins(string $class): bool
    {
        foreach ($this->m2->getAreaConfig() as $config) {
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
     * @param string[] $types Ancestors followed by the target class or interface
     * @param string|null $actionArea
     * @return array<string, array<string, string[]>> Active areas by plugin class and registration type.
     */
    public function getPluginClasses(array $types, ?string $actionArea): array
    {
        $areas = $this->m2->getAreaConfig();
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
                $plugin = $this->resolveVirtualType($declaration['instance'], $config, $global);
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
        return $plugins;
    }

    /**
     * Check whether Magento selects this implementation in an area where the inherited plugin applies.
     *
     * @param string $class Changed class
     * @param array<string, string[]> $registrations Active areas by registration type
     * @return bool
     */
    public function isPreferredImplementation(string $class, array $registrations): bool
    {
        $areas = $this->m2->getAreaConfig();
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
}
