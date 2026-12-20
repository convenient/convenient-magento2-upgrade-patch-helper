<?php

namespace Ampersand\PatchHelper\Helper\Magento2Instance;

/**
 * Magento stores plugin declarations separately from the compiled DI configuration for each area.
 * The first element of the compiled plugin list contains the declarations used by the plugin check.
 */
class CompiledPluginMetadata
{
    /**
     * Read the declaration map for one area, allowing for installations without a primary scope.
     *
     * @param string $area
     * @param callable(string): mixed[] $load
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function loadArea(string $area, callable $load): array
    {
        $scope = $area === 'global' ? 'global' : 'global|' . $area;
        $metadata = $load('primary|' . $scope . '|plugin-list');
        if ($metadata === []) {
            $metadata = $load($scope . '|plugin-list');
        }
        if (!isset($metadata[0]) || !is_array($metadata[0])) {
            throw new \UnexpectedValueException('plugin declarations are missing or invalid');
        }

        foreach ($metadata[0] as $target => $plugins) {
            if (!is_string($target) || !is_array($plugins)) {
                throw new \UnexpectedValueException('a plugin target is invalid');
            }
            foreach ($plugins as $plugin) {
                if (
                    !is_array($plugin)
                    || (array_key_exists('instance', $plugin) && !is_string($plugin['instance']))
                    || (array_key_exists('disabled', $plugin) && !is_bool($plugin['disabled']))
                ) {
                    throw new \UnexpectedValueException("a declaration for $target is invalid");
                }
            }
        }
        return $metadata[0];
    }
}
