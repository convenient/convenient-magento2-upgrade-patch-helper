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

    /** @var array<string, string>|null Composer package links keyed by real directory. */
    private $composerLinks;

    /** @var array<string, true> */
    private $disabledDirectories = [];

    /** @var array<string, string> Module names keyed by the project paths visited during the scan. */
    private $modulePaths = [];

    /** @var (callable(string): void)|null */
    private $report;

    /**
     * @param string $projectDir
     * @param (callable(string): void)|null $report
     * @param Magento2Instance $magento
     */
    public function __construct(string $projectDir, ?callable $report, Magento2Instance $magento)
    {
        $root = realpath($projectDir);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException("Invalid project directory: $projectDir");
        }
        $vendor = realpath("$root/vendor");
        if ($vendor === false || !is_dir($vendor) || !is_readable($vendor)) {
            throw new \RuntimeException('Cannot scan vendor/: missing or unreadable.');
        }
        if (!str_starts_with($vendor, $root . '/')) {
            throw new \RuntimeException('Cannot scan vendor/: outside the project.');
        }

        $this->root = $root;
        $this->report = $report;
        $this->disabledDirectories = array_fill_keys(array_filter($magento->getDisabledModules()), true);
        foreach ($magento->getListOfPathsToModules() as $path => $name) {
            $this->register("$root/$path", 'app/code/' . str_replace('_', '/', $name), $name);
        }
        foreach (array_keys($magento->getListOfPathsToLibrarys()) as $path) {
            $this->register("$root/$path");
        }
        foreach ($magento->getListOfThemeCodesToPaths() as $id => $path) {
            $this->register($path, "app/design/$id");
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
    private function register(string $directory, string $localPath = '', ?string $module = null): void
    {
        $resolved = realpath($directory);
        if (!$resolved || !str_starts_with($resolved, $this->root . '/')) {
            return;
        }
        $path = rtrim(sanitize_filepath($this->root, $directory), '/');
        if (!str_starts_with($path, 'vendor/') && !str_starts_with($path, 'app/')) {
            $path = $localPath !== '' && realpath("$this->root/$localPath") === $resolved
                ? $localPath
                : $this->composerPath($resolved);
        }
        $this->registered[$resolved] = ['path' => $path, 'module' => $module];
    }

    /**
     * Composer can link a whole package while Magento registers a directory inside it.
     * Keep the vendor.patch spelling without scanning unrelated dependencies.
     */
    private function composerPath(string $resolved): string
    {
        if ($this->composerLinks === null) {
            $this->composerLinks = [];
            $file = "$this->root/vendor/composer/installed.json";
            $installed = is_readable($file) ? json_decode((string)file_get_contents($file), true) : [];
            // Composer 1 uses a flat list, Composer 2 wraps it in packages.
            foreach ($installed['packages'] ?? $installed ?? [] as $package) {
                $name = $package['name'] ?? '';
                if (!is_string($name) || !preg_match('#^[a-z0-9_-][a-z0-9_.-]*/[a-z0-9_-][a-z0-9_.-]*$#iD', $name)) {
                    continue;
                }
                $link = "$this->root/vendor/$name";
                if (is_link($link) && ($target = realpath($link))) {
                    $this->composerLinks[$target] = "vendor/$name";
                }
            }
        }
        for ($dir = $resolved; $dir !== $this->root; $dir = dirname($dir)) {
            if (isset($this->composerLinks[$dir])) {
                return $this->composerLinks[$dir] . substr($resolved, strlen($dir));
            }
        }
        return substr($resolved, strlen($this->root) + 1);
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
        $roots = array_column($this->registered, 'path');
        if (file_exists("$this->root/app/etc/db_schema.xml") || is_link("$this->root/app/etc/db_schema.xml")) {
            $roots[] = 'app/etc/db_schema.xml';
        }
        sort($roots);
        foreach ($roots as $path) {
            yield from $this->walk($path, $ancestors, $seen);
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
        if ($preferred !== null && $path !== $preferred) {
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
        if ($this->report) {
            ($this->report)("Audit skipped $path ($reason).");
        }
    }
}
