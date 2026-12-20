<?php

namespace Ampersand\PatchHelper\Patchfile\Entry;

use Ampersand\PatchHelper\Exception\PluginDetectionException;

/**
 * Identify public methods affected by a PHP patch and declarations that can inherit Magento plugins.
 */
class InterceptablePhpFunctions
{
    /** @var string */
    private $filePath;

    /** @var string[] */
    private $newFileContents;

    /** @var string[] */
    private $originalFileContents;

    /** @var array<string, array<int, string>> */
    private $modifiedLines;

    /**
     * @param string[] $newFileContents
     * @param string[] $originalFileContents
     * @param array<string, array<int, string>> $modifiedLines
     */
    public function __construct(
        string $filePath,
        array $newFileContents,
        array $originalFileContents,
        array $modifiedLines
    ) {
        $this->filePath = $filePath;
        $this->newFileContents = $newFileContents;
        $this->originalFileContents = $originalFileContents;
        $this->modifiedLines = $modifiedLines;
    }

    /**
     * @return string[]
     * @throws PluginDetectionException
     */
    public function getFunctions()
    {
        $affectedFunctions = [];
        foreach ($this->modifiedLines['new'] as $lineNumber => $expectedLine) {
            $affectedFunctions[] = $this->getAffectedFunction($lineNumber, $this->newFileContents, $expectedLine);
        }
        foreach ($this->modifiedLines['original'] as $lineNumber => $expectedLine) {
            $affectedFunctions[] = $this->getAffectedFunction($lineNumber, $this->originalFileContents, $expectedLine);
        }

        $functions = [];
        foreach (array_unique(array_filter($affectedFunctions)) as $affectedFunction) {
            $affectedFunction = substr($affectedFunction, 0, strpos($affectedFunction, '('));
            $affectedFunction = explode('function', $affectedFunction);
            if (isset($affectedFunction[0]) && isset($affectedFunction[1])) {
                $visibility = trim($affectedFunction[0]);
                $name = ltrim(trim($affectedFunction[1]), '&');
                if ($visibility === 'public' && self::isInterceptableName($name)) {
                    $functions[strtolower($name)] = $name;
                }
            }
        }
        return $functions;
    }

    /**
     * Exclude lifecycle methods skipped by Magento's Interception/Code/Generator/Interceptor.php.
     *
     * @param string $name
     * @return bool
     */
    public static function isInterceptableName(string $name): bool
    {
        return !in_array(strtolower($name), [
            '__construct', '__destruct', '__sleep', '__wakeup', '__clone', '_resetstate',
        ], true);
    }

    /**
     * Read the types named in extends and implements without autoloading the class.
     * For example, "class Order implements OrderInterface" can inherit a plugin declared on OrderInterface.
     * Match the declaration itself so comments and other classes in the file do not trigger autoloading.
     *
     * @param string $source PHP source of the upgraded file
     * @param string $class Fully qualified name of the target
     * @return string[]
     */
    public static function getDeclaredAncestors(string $source, string $class): array
    {
        if (stripos($source, 'extends') === false && stripos($source, 'implements') === false) {
            return [];
        }

        $name = basename(str_replace('\\', '/', $class));
        $namespace = substr($class, 0, -strlen($name));
        $imports = ['namespace' => rtrim($namespace, '\\')];
        $parents = [];
        $declaration = $matched = false;
        foreach (token_get_all($source) as $token) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($matched) {
                if ($token === '{') {
                    break;
                }
                if ($token === ',' || $token[0] === T_EXTENDS || $token[0] === T_IMPLEMENTS) {
                    $parents[] = '';
                } elseif ($parents && is_array($token)) {
                    $parents[count($parents) - 1] .= $token[1];
                }
                continue;
            }
            if ($token[0] === T_USE) {
                $group = $import = '';
            } elseif (isset($import, $group)) {
                // Resolve both "use Vendor\Base as ParentClass" and grouped imports.
                if ($token === '{') {
                    $group = $import;
                    $import = '';
                } elseif ($token === ';' || $token === ',') {
                    $parts = explode(' ', $group . $import);
                    $alias = $parts[1] ?? basename(str_replace('\\', '/', $parts[0]));
                    $imports[strtolower($alias)] = ltrim($parts[0], '\\');
                    $import = $token === ',' ? '' : null;
                } elseif (is_array($token)) {
                    $import .= $token[0] === T_AS ? ' ' : $token[1];
                }
            }
            $matched = $declaration && $token[0] === T_STRING && strcasecmp($token[1], $name) === 0;
            $declaration = $token[0] === T_CLASS || $token[0] === T_INTERFACE;
        }
        foreach ($parents as $index => $parent) {
            $alias = explode('\\', $parent, 2)[0];
            $prefix = $imports[strtolower($alias)] ?? $namespace . $alias;
            $parents[$index] = $alias === '' ? ltrim($parent, '\\') : $prefix . substr($parent, strlen($alias));
        }
        return $parents;
    }

    /**
     * @param int $lineNumber
     * @param string[] $fileContents
     * @param string $expectedLineContents
     * @return bool|string
     * @throws PluginDetectionException
     */
    private function getAffectedFunction(int $lineNumber, array $fileContents, string $expectedLineContents)
    {
        $actualLine = $fileContents[$lineNumber - 1];
        if (strcmp($expectedLineContents, $actualLine) !== 0) {
            throw new PluginDetectionException(
                "$this->filePath - on line $lineNumber - $expectedLineContents does not equal $actualLine"
            );
        }
        return $this->scanAboveForFunctionDeclaration($fileContents, $lineNumber - 1);
    }

    /**
     * @param string[] $fileContents
     * @param int $lineNumber
     * @return bool|string
     */
    private function scanAboveForFunctionDeclaration(array $fileContents, int $lineNumber)
    {
        $line = trim($fileContents[$lineNumber]);
        $phpLinesToSkip = ['use', '#', '//', '/*', '/**', '*', '*/'];
        foreach ($phpLinesToSkip as $lineToSkip) {
            if (str_starts_with($line, $lineToSkip)) {
                return false;
            }
        }

        for ($i = $lineNumber; $i >= 0; $i--) {
            $potentialFunctionDeclaration = trim($fileContents[$i]);
            if (str_contains($potentialFunctionDeclaration, 'function')) {
                foreach ($phpLinesToSkip as $lineToSkip) {
                    if (str_starts_with($potentialFunctionDeclaration, $lineToSkip)) {
                        continue 2;
                    }
                }
                return $potentialFunctionDeclaration;
            }
        }
        return false;
    }
}
