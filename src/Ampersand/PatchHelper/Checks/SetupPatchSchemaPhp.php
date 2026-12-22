<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class SetupPatchSchemaPhp extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        $path = $this->patchEntry->getPath();
        return str_contains($path, '/Setup/Patch/Schema/') &&
            pathinfo($path, PATHINFO_EXTENSION) === 'php' &&
            $this->patchEntry->vendorChangeIsMeaningful();
    }

    /**
     * Use the object manager to check for preferences
     *
     * @return void
     */
    public function check()
    {
        $file = $this->appCodeFilepath;

        $class = ltrim($file, 'app/code/');
        $class = preg_replace('/\\.[^.\\s]{3,4}$/', '', $class);
        $class = str_replace('/', '\\', $class);

        if (!$this->matchesNamespace($class)) {
            return;
        }

        if (!class_exists($class)) {
            return;
        }

        $classImplements = class_implements($class);
        if (!isset($classImplements[\Magento\Framework\Setup\Patch\SchemaPatchInterface::class])) {
            return;
        }
        $this->infos[Checks::TYPE_SETUP_PATCH_SCHEMA][] = $class;
    }
}
