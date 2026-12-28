<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class WebTemplateHtml extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        return pathinfo($this->patchEntry->getPath(), PATHINFO_EXTENSION) === 'html';
    }

    /**
     * Knockout html files live in web directory.
     * Check for overrides/extensions to files like Magento_Ui::view/base/web/templates/block-loader.html
     *
     * @return void
     */
    public function check()
    {
        $file = $this->appCodeFilepath;
        $parts = explode('/', $file);
        $module = $parts[2] . '_' . $parts[3];

        /**
         * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/issues/1#issuecomment-444599616
         */
        // Magento's RulePool also checks <module>/web/i18n/<locale> before <module>/web.
        $templatePath = '/web/(?:i18n/[^/]+/)?templates?/';
        if (!preg_match('#' . $templatePath . '(.+)$#', $file, $matches)) {
            return;
        }
        $pattern = '#/' . preg_quote($module, '#') . $templatePath . preg_quote($matches[1], '#') . '$#';

        $potentialOverrides = array_filter(
            $this->m2->getListOfHtmlFiles(),
            function ($potentialFilePath) use ($pattern) {
                $validFile = true;

                if (!preg_match($pattern, $potentialFilePath)) {
                    // Match the module and web template path so same-named email templates are excluded.
                    $validFile = false;
                }
                if (str_contains($potentialFilePath, 'vendor/magento/')) {
                    // This file path is a magento core override, not looking at core<->core modifications
                    $validFile = false;
                }
                return $validFile;
            }
        );

        foreach ($potentialOverrides as $override) {
            if (!str_ends_with($override, $this->patchEntry->getPath())) {
                if ($this->patchEntry->isRedundantOverride($override)) {
                    $this->warnings[Checks::TYPE_REDUNDANT_OVERRIDE][] = $override;
                } elseif ($this->patchEntry->vendorChangeIsNotMeaningful()) {
                    $this->ignored[Checks::TYPE_FILE_OVERRIDE][] = $override;
                } else {
                    $this->warnings[Checks::TYPE_FILE_OVERRIDE][] = $override;
                }
            }
        }
    }
}
