<?php

namespace Ampersand\PatchHelper\Patchfile;

use Ampersand\PatchHelper\Helper\Magento2Instance;

/**
 * Walk the same installed files for contributor indexing and empty-baseline analysis.
 */
class InstalledFiles
{
    /** @var string */
    private $root;

    /** @var array<string, array{path: string, module: string|null}> Indexed by real directory. */
    private $registered = [];

    /** @var array<string, true> */
    private $disabledDirectories = [];

    /** @var array<string, string> Module names keyed by the project paths visited during the scan. */
    private $modulePaths = [];

    /** @var (callable(string): void)|null */
    private $report;

    /**
     * @param string $projectDir
     * @param (callable(string): void)|null $report
     * @param Magento2Instance|null $magento
     */
    public function __construct(string $projectDir, ?callable $report, ?Magento2Instance $magento = null)
    {
        $root = realpath($projectDir);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException("Invalid project directory: $projectDir");
        }
        $this->root = $root;
        $this->report = $report;
        if ($magento) {
            $this->disabledDirectories = array_fill_keys(array_filter($magento->getDisabledModules()), true);
            foreach ($magento->getListOfPathsToModules() as $path => $name) {
                $this->register("$root/$path", 'app/code/' . str_replace('_', '/', $name), $name);
            }
            foreach ($magento->getListOfThemeCodesToPaths() as $id => $path) {
                $this->register($path, "app/design/$id");
            }
        }
    }

    /**
     * Prefer the registered directory over aliases. If Magento registered packages/foo,
     * prefer its conventional app path only when that link points to the same directory.
     *
     * @param string $directory
     * @param string $localPath
     * @param string|null $module
     * @return void
     */
    private function register(string $directory, string $localPath, ?string $module = null): void
    {
        $resolved = realpath($directory);
        if (!$resolved) {
            return;
        }
        $path = rtrim(sanitize_filepath($this->root, $directory), '/');
        if (!preg_match('#^(vendor|app/code|app/design)/#', $path)) {
            $path = realpath("$this->root/$localPath") === $resolved ? $localPath : '';
        }
        $this->registered[$resolved] = ['path' => $path, 'module' => $module];
    }

    /**
     * Return the same module paths used by the scan, including linked modules.
     *
     * @return array<string, string>
     */
    public function getModulePaths(): array
    {
        return $this->modulePaths;
    }

    /** @return \Generator<int, Entry> */
    public function iterateFiles(): \Generator
    {
        foreach ($this->iteratePaths() as $path) {
            // diff -N skips empty files. Each check decides which files it supports.
            if (filesize("$this->root/$path") === 0) {
                continue;
            }
            // An empty original path treats each installed file as an addition.
            yield new Entry($this->root, $path, '');
        }
    }

    /**
     * Keep aliases out of both the report and the contributor lists.
     *
     * @return \Generator<int, string>
     */
    public function iteratePaths(): \Generator
    {
        $this->modulePaths = [];
        // Skip disabled module roots through any symlink before indexing their files.
        $seen = $this->disabledDirectories;
        $ancestors = [$this->root => true];
        yield from $this->walk('vendor', $ancestors, $seen);
        foreach (['app/code', 'app/design', 'app/etc/db_schema.xml'] as $path) {
            if (file_exists("$this->root/$path") || is_link("$this->root/$path")) {
                yield from $this->walk($path, $ancestors, $seen);
            }
        }
    }

    /**
     * Use real paths to identify registered directories, aliases and cycles.
     * Keep the project path for the report and contributor indexes.
     *
     * @param string $path
     * @param array<string, true> $ancestors
     * @param array<string, true> $seen
     * @return \Generator<int, string>
     */
    private function walk(string $path, array $ancestors, array &$seen): \Generator
    {
        $resolved = realpath($this->root . '/' . $path);
        if ($resolved === false || !is_readable($resolved)) {
            $this->skip($path, 'missing or unreadable');
            return;
        }
        if (isset($ancestors[$resolved])) {
            $this->skip($path, 'directory symlink cycle');
            return;
        }
        if (!str_starts_with($resolved, $this->root . '/')) {
            $this->skip($path, 'outside the project');
            return;
        }
        $preferred = $this->registered[$resolved]['path'] ?? null;
        if ($preferred !== null && $preferred !== '' && $path !== $preferred) {
            return;
        }
        if ($preferred === null && preg_match('#^app/(?:code/[^/]+|design/[^/]+/[^/]+)/[^/]+$#', $path)) {
            return;
        }
        if (is_dir($resolved)) {
            if (isset($seen[$resolved])) {
                return;
            }
            $seen[$resolved] = true;
            $children = @scandir($resolved);
            if ($children === false) {
                $this->skip($path, 'cannot read directory');
                return;
            }
            if (isset($this->registered[$resolved]['module'])) {
                $this->modulePaths["$path/"] = $this->registered[$resolved]['module'];
            }
            $ancestors[$resolved] = true;
            foreach ($children as $child) {
                if ($child !== '.' && $child !== '..') {
                    yield from $this->walk("$path/$child", $ancestors, $seen);
                }
            }
            return;
        }
        if ($path === 'vendor') {
            throw new \RuntimeException('Audit requires vendor/ to be a directory.');
        }

        if (is_file($resolved)) {
            yield $path;
        }
    }

    /**
     * @param string $path
     * @param string $reason
     */
    private function skip(string $path, string $reason): void
    {
        if ($path === 'vendor') {
            throw new \RuntimeException("Cannot scan vendor/: $reason.");
        }
        if ($this->report) {
            ($this->report)("Audit skipped $path ($reason).");
        }
    }
}
