<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Service\HyvaCompatModuleResolver;

class FrontendFilePhtml extends AbstractCheck
{
    /**
     * @var string
     */
    protected $type = 'template';

    /**
     * @return bool
     */
    public function canCheck()
    {
        return pathinfo($this->patchEntry->getPath(), PATHINFO_EXTENSION) === 'phtml';
    }

    /**
     * Search the app and vendor directory for layout files with the same name, for the same module.
     * Check for overrides/extensions to files like Maento_Catalog::view/frontend/layout/catalog_category_view.xml
     *
     * @return void
     */
    public function check()
    {
        $file = $this->appCodeFilepath;
        $removed = $this->patchEntry->fileWasRemoved();
        $key = $this->type === 'static' ? '/web/' : '/templates/';
        if (preg_match('#^app/code/[^/]+/[^/]+/view/(frontend|adminhtml|base)' . $key . '#', $file, $matches)) {
            $area = $matches[1];
        } elseif ($removed) {
            return;
        } else {
            $area = $this->getViewArea();
        }

        if ($area !== 'base') {
            $this->checkArea($area, $key, $removed);
            return;
        }
        // Magento's RulePool checks view/<area> before view/base for both templates and static files.
        foreach (['frontend', 'adminhtml'] as $area) {
            $path = preg_replace('#/view/base/#', "/view/$area/", $this->patchEntry->getPath(), 1);
            if ($removed || !is_file($this->m2->getMagentoRoot() . '/' . $path)) {
                $this->checkArea($area, $key, $removed);
            }
        }
    }

    /**
     * @param string $area The theme area to check (frontend or adminhtml).
     * @param non-empty-string $key The /templates/ or /web/ directory that precedes the relative filename.
     * @param bool $removed Whether the upgrade removed the original file.
     * @return void
     */
    private function checkArea(string $area, string $key, bool $removed): void
    {
        $file = $this->appCodeFilepath;
        $type = $this->type;
        $hyvaBaseThemes = $area === 'adminhtml' ? [] : $this->m2->getHyvaBaseThemes();
        $patchEntryFileIsHyvaBased = false;
        $patchEntryFileIsHyvaFallbackThemeBased = false;
        $isMagentoSource = str_starts_with($this->patchEntry->getPath(), 'vendor/magento/');

        $parts = explode('/', $file);
        $sourceModule = '';
        if ($hyvaBaseThemes) {
            $sourceModule = $this->getSourceModule();
            $patchEntryFileIsHyvaBased = $this->patchEntry->isInDirectories($this->m2->getListOfHyvaThemeDirectories());
            $patchEntryFileIsHyvaFallbackThemeBased = !$patchEntryFileIsHyvaBased
                && $this->patchEntry->isInDirectories($this->m2->getListOfHyvaThemeFallbackDirectories());
        }

        $warnings = [];
        $compatResolver = null;

        $module = $parts[2] . '_' . $parts[3];
        $name = explode($key, $file, 2)[1] ?? '';
        $themes = $this->m2->getCustomThemes($area);
        foreach ($themes as $theme) {
            $hyvaBase = $hyvaBaseThemes[$theme->getCode()] ?? null;
            // Keep normal resolution, then adjust module-file attribution for Hyva themes.
            $paths = array_filter([$this->resolve($type, $name, $area, $theme, $module)]);
            if ($hyvaBase && $sourceModule) {
                $compatResolver = $compatResolver ?? new HyvaCompatModuleResolver(
                    $this->m2,
                    $this->patchEntry,
                    $type,
                    \Closure::fromCallable([$this, 'resolve'])
                );
                $paths = $compatResolver->resolveOverrides($module, $name, $area, $theme, $paths);
            }
            if (!$paths) {
                continue; // Could not resolve a path
            }

            if ($patchEntryFileIsHyvaBased && !$hyvaBase) {
                // hyva -> magento comparison
                // We should not allow this
                continue;
            }

            if (
                $hyvaBase && !$patchEntryFileIsHyvaBased
                && ($isMagentoSource || (!$sourceModule && !$patchEntryFileIsHyvaFallbackThemeBased))
            ) {
                // Magento can resolve the base theme back to the module itself. Only a theme file replaces it.
                $resolved = $this->resolve($type, $name, $area, $hyvaBase, $module);
                if ($resolved && $this->m2->getThemeArea($resolved) !== null) {
                    continue;
                }
            }

            $hyvaFallback = $hyvaBase && $patchEntryFileIsHyvaFallbackThemeBased;
            // don't output the exact same file more than once
            // (can happen when you have multiple custom theme inheritance and when you don't overwrite a certain
            // file in the deepest theme)
            foreach ($paths as $path) {
                // Magento may resolve foo.js to foo.min.js. Identify the override by its theme directory.
                if ($removed && !str_contains($path, '/' . $module . $key)) {
                    continue; // A module fallback is not a surviving theme override.
                }
                if (str_contains($path, 'vendor/magento/')) {
                    continue; // This is a magento file, do not report magento<->magento overrides
                }
                if (!in_array($path, $warnings, true) && $this->isThemeOverride($path, $hyvaFallback)) {
                    $warnings[] = $path;
                }
            }
        }

        foreach ($warnings as $override) {
            if ($removed) {
                $this->warnings[Checks::TYPE_OVERRIDE_TARGET_REMOVED][] = $override;
            } elseif ($this->patchEntry->isRedundantOverride($override)) {
                $this->warnings[Checks::TYPE_REDUNDANT_OVERRIDE][] = $override;
            } elseif ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                $this->ignored[Checks::TYPE_FILE_OVERRIDE][] = $override;
            } else {
                $this->warnings[Checks::TYPE_FILE_OVERRIDE][] = $override;
            }
        }
    }

    /**
     * @param string $type
     * @param string $name
     * @param string $area
     * @param \Magento\Framework\View\Design\ThemeInterface $theme
     * @param string $module
     * @return string|false
     */
    private function resolve($type, $name, $area, $theme, $module)
    {
        try {
            /**
             * @see ./vendor/magento/framework/View/Asset/Minification.php
             *
             * This can try and access the database for minification information, which can fail.
             */
            $path = $this->m2->getMinificationResolver()->resolve($type, $name, $area, $theme, null, $module);
        } catch (\Exception $exception) {
            $path = $this->m2->getSimpleResolver()->resolve($type, $name, $area, $theme, null, $module);
        }
        if (!is_file($path)) {
            return false;
        }
        return $path;
    }
}
