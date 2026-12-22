<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry as PatchEntry;

abstract class AbstractCheck
{
    /**
     * @var string
     */
    protected $appCodeFilepath;

    /**
     * @var Magento2Instance
     */
    protected $m2;

    /**
     * @var PatchEntry
     */
    protected $patchEntry;

    /**
     * @var array<string, array<string, string>>
     */
    protected $warnings;

    /**
     * @var array<string, array<string, string>>
     */
    protected $infos;

    /**
     * @var array<string, array<string, string>>
     */
    protected $ignored;

    /**
     * @var string[]
     */
    protected $vendorNamespaces;

    /**
     * @var string[]
     */
    private $ignoredNamespaces;

    /**
     * @param Magento2Instance $m2
     * @param PatchEntry $patchEntry
     * @param string $appCodeFilepath
     * @param array<string, array<string, string>> $warnings
     * @param array<string, array<string, string>> $infos
     * @param array<string, array<string, string>> $ignored
     * @param string[] $vendorNamespaces
     * @param string[] $ignoredNamespaces
     */
    public function __construct(
        Magento2Instance $m2,
        PatchEntry $patchEntry,
        string $appCodeFilepath,
        array &$warnings,
        array &$infos,
        array &$ignored,
        array $vendorNamespaces = [],
        array $ignoredNamespaces = []
    ) {
        $this->m2 = $m2;
        $this->patchEntry = $patchEntry;
        $this->appCodeFilepath = $appCodeFilepath;
        $this->warnings = &$warnings;
        $this->infos = &$infos;
        $this->ignored = &$ignored;
        $this->vendorNamespaces = $vendorNamespaces;
        $this->ignoredNamespaces = $ignoredNamespaces;
    }

    /**
     * Exclusions take precedence over explicitly included namespace prefixes.
     *
     * @param string $class
     * @return bool
     */
    protected function matchesNamespace(string $class): bool
    {
        foreach ($this->ignoredNamespaces as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return false;
            }
        }
        foreach ($this->vendorNamespaces as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }
        return !$this->vendorNamespaces;
    }

    /** Return the registered module owning the source file, if any. */
    protected function getSourceModule(): string
    {
        foreach ($this->patchEntry->getLookupPaths() as $path) {
            $module = $this->m2->getModuleFromPath($path);
            if ($module) {
                return $module;
            }
        }
        return '';
    }

    /**
     * @return bool
     */
    abstract public function canCheck();

    /**
     * @return void
     */
    abstract public function check();
}
