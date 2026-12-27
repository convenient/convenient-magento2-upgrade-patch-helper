<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class LayoutFileXml extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        if (str_contains($this->patchEntry->getPath(), '/etc/')) {
            return false;
        }
        if (str_contains($this->patchEntry->getPath(), '/ui_component/')) {
            return false;
        }
        if (str_contains($this->patchEntry->getPath(), 'vendor/hyva-themes/magento2-reset-theme/')) {
            return false;
        }
        return pathinfo($this->patchEntry->getPath(), PATHINFO_EXTENSION) === 'xml';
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
        $parts = explode('/', $file);
        $area = $this->getViewArea();
        $module = $parts[2] . '_' . $parts[3];

        // Ensure layout file is like "/foo.xml" for matching against complete filenames
        $layoutFile = '/' . end($parts);

        $potentialOverrides = array_filter(
            $this->m2->getListOfXmlFiles(),
            function ($potentialFilePath) use ($module, $area, $layoutFile) {
                if (!str_ends_with($potentialFilePath, $layoutFile)) {
                    return false;
                }
                if (!str_contains($potentialFilePath, "/$module/")) {
                    // Magento_Catalog and Magento_CatalogInventory can both declare catalog_product_view.xml.
                    return false;
                }
                if (str_contains($potentialFilePath, 'vendor/magento/')) {
                    return false; // Skip Magento core overrides.
                }
                $themeArea = $this->m2->getThemeArea($potentialFilePath);
                return $themeArea === null ? str_contains($potentialFilePath, $area) : $themeArea === $area;
            }
        );

        // TODO for later, would be good to do similar hyva filtering checks as in FrontendFilePhtml::check

        foreach ($potentialOverrides as $override) {
            if ($this->isThemeOverride($override)) {
                if ($this->patchEntry->isRedundantOverride($override)) {
                    if ($this->isExplicitLayoutOverride($override, $module, $layoutFile)) {
                        $this->warnings[Checks::TYPE_REDUNDANT_OVERRIDE][] = $override;
                    }
                } elseif ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                    $this->ignored[Checks::TYPE_FILE_OVERRIDE][] = $override;
                } else {
                    $this->warnings[Checks::TYPE_FILE_OVERRIDE][] = $override;
                }
            }
        }
    }

    /**
     * Magento merges ordinary layout extensions. Only an explicit override replaces this file.
     *
     * @param string $override
     * @param string $module
     * @param string $layoutFile
     * @return bool
     */
    private function isExplicitLayoutOverride(string $override, string $module, string $layoutFile): bool
    {
        // Magento's app/etc/di.xml defines override/base and override/theme for layout and page_layout.
        $source = $this->m2->getMagentoRoot() . '/' . $this->patchEntry->getPath();
        $theme = $this->m2->getThemeId($source);
        $target = $theme === null ? 'base' : 'theme/' . explode('/', $theme, 2)[1];
        $directory = basename(dirname($this->appCodeFilepath));

        return in_array($directory, ['layout', 'page_layout'], true)
            && str_ends_with($override, "/$module/$directory/override/$target$layoutFile");
    }
}
