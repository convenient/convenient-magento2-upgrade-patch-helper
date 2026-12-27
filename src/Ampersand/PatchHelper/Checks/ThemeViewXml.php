<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class ThemeViewXml extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        return str_ends_with($this->patchEntry->getPath(), '/etc/view.xml');
    }

    /**
     * @return void
     */
    public function check()
    {
        foreach ($this->getChildThemeDirectories() ?? [] as $dir) {
            $override = $dir . '/etc/view.xml';
            if (!is_file($override) || realpath($override) === $this->patchEntry->getRealPath()) {
                continue;
            }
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
