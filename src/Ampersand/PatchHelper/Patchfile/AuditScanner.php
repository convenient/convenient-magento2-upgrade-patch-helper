<?php

namespace Ampersand\PatchHelper\Patchfile;

/** Stream installed files through the same Entry interface as the unified-diff reader. */
class AuditScanner
{
    /** @var string */
    private $root;

    /** @var callable(string): void */
    private $report;

    /**
     * @param string $projectDir
     * @param callable(string): void $report
     */
    public function __construct(string $projectDir, callable $report)
    {
        $root = realpath($projectDir);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException("Invalid project directory: $projectDir");
        }
        $this->root = $root;
        $this->report = $report;
    }

    /** @return \Generator<int, Entry> */
    public function iterateFiles(): \Generator
    {
        foreach ($this->walk('vendor', [$this->root => true]) as $path) {
            // An empty original path treats each installed file as an addition.
            yield new Entry($this->root, $path, '');
        }
    }

    /**
     * Keep the logical path for Magento module resolution. Only use real paths to check
     * containment and detect cycles along this branch of the directory tree.
     *
     * @param string $path
     * @param array<string, true> $ancestors
     * @return \Generator<int, string>
     */
    private function walk(string $path, array $ancestors): \Generator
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
        if (is_dir($resolved)) {
            $children = @scandir($resolved);
            if ($children === false) {
                $this->skip($path, 'cannot read directory');
                return;
            }
            $ancestors[$resolved] = true;
            foreach ($children as $child) {
                if ($child !== '.' && $child !== '..') {
                    yield from $this->walk("$path/$child", $ancestors);
                }
            }
            return;
        }
        if ($path === 'vendor') {
            throw new \RuntimeException('Audit requires vendor/ to be a directory.');
        }

        // diff -N skips empty files. Each check decides which files it supports.
        if (is_file($resolved) && filesize($resolved) > 0) {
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
        ($this->report)("Audit skipped $path ($reason).");
    }
}
