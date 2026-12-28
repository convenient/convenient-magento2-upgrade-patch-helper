<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Patchfile\Entry\SystemConfigDefinitions;

class SystemConfigXml extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        return SystemConfigDefinitions::isSystemConfigFilePath($this->patchEntry->getPath())
            || SystemConfigDefinitions::isSystemConfigFilePath($this->patchEntry->getOriginalPath());
    }

    /**
     * Add INFO notices when system configuration fields are added, removed or changed.
     *
     * @return void
     */
    public function check()
    {
        try {
            $originalDefinitions = $this->patchEntry->getSystemConfigDefinitionsFromOriginalFile();
            $newDefinitions = $this->patchEntry->getSystemConfigDefinitionsFromNewFile();

            foreach ($originalDefinitions as $path => $definition) {
                if (!isset($newDefinitions[$path])) {
                    $this->infos[Checks::TYPE_SYSTEM_CONFIG_REMOVED][$path] = $path;
                    continue;
                }
                if ($newDefinitions[$path] !== $definition) {
                    $this->infos[Checks::TYPE_SYSTEM_CONFIG_CHANGED][$path] = $path;
                }
            }

            foreach ($newDefinitions as $path => $definition) {
                if (!isset($originalDefinitions[$path])) {
                    $this->infos[Checks::TYPE_SYSTEM_CONFIG_ADDED][$path] = $path;
                }
            }
        } catch (\Throwable $throwable) {
            throw new \InvalidArgumentException('adminhtml/system.xml not parseable: ' . $throwable->getMessage());
        }
    }
}
