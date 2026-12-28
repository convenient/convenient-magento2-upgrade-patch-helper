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

    /**
     * A warning replaces the upgrade finding. For installed application files, keep
     * the declaration in the local INFO list as well as reporting the warning.
     *
     * @param string $type
     * @param string $identity
     * @return void
     */
    protected function removePromotedInfo(string $type, string $identity): void
    {
        if ($this->patchEntry->getOriginalPath() !== '' || !str_starts_with($this->patchEntry->getPath(), 'app/')) {
            unset($this->infos[$type][$identity]);
        }
    }

    /**
     * @return string
     */
    protected function getViewArea(): string
    {
        $file = $this->patchEntry->getPath();
        return $this->m2->getThemeArea($this->m2->getMagentoRoot() . '/' . $file)
            ?? (str_contains($file, '/adminhtml/') ? 'adminhtml' : 'frontend');
    }

    /**
     * Magento's Fallback\Rule\Theme walks from child to parent, never back to a child or sibling.
     * A Hyvä fallback is a separate theme, so compare theme files across those two hierarchies.
     *
     * @param string $override
     * @param bool $hyvaFallback
     * @return bool
     */
    protected function isThemeOverride(string $override, bool $hyvaFallback = false): bool
    {
        $source = $this->patchEntry->getPath();
        if (str_ends_with($override, $source)) {
            return false;
        }
        if ((realpath($override) ?: $override) === $this->patchEntry->getRealPath()) {
            return false;
        }
        $children = $this->getChildThemeDirectories();
        if ($children === null) {
            return true;
        }
        $themeId = $this->m2->getThemeId($override);
        return $themeId !== null && ($hyvaFallback || isset($children[$themeId]));
    }

    /**
     * @return array<string, string>|null Descendants keyed by theme ID, or null outside a theme.
     */
    protected function getChildThemeDirectories(): ?array
    {
        $source = $this->m2->getMagentoRoot() . '/' . $this->patchEntry->getPath();
        return $this->m2->getChildThemeDirectories($source);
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
