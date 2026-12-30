<?php

namespace Ampersand\PatchHelper\Patchfile\Entry;

use Ampersand\PatchHelper\Exception\PluginDetectionException;

/**
 * Identify public methods affected by a PHP patch and declarations that can inherit Magento plugins.
 */
class InterceptablePhpFunctions
{
    public const SIGNATURE = 'signature';
    public const RETURN_TYPE = 'return_type';
    public const RETURN_TYPE_AND_BODY = 'return_type_and_body';
    public const BODY_ONLY = 'body_only';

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
     * Find affected public methods on both sides of the patch, then check whether each method changed.
     *
     * @return array<string, string|false> Change by method name, or false for a cosmetic edit.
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
                    $functions[strtolower($name)] = self::SIGNATURE;
                }
            }
        }
        return $this->filterUnchangedMethods($functions);
    }

    /**
     * The line scan can pick up the previous method for edits outside its closing brace.
     * Drop identical methods and mark formatting-only edits for IGNORE, even in a file with other changes.
     *
     * @param string[] $functions
     * @return array<string, string|false>
     */
    private function filterUnchangedMethods(array $functions): array
    {
        if (!$functions) {
            return [];
        }

        $class = pathinfo($this->filePath, PATHINFO_FILENAME);
        $original = $new = [];
        self::getDeclaredTarget(implode("\n", $this->originalFileContents), $class, true, $original);
        self::getDeclaredTarget(implode("\n", $this->newFileContents), $class, true, $new);
        foreach (array_keys($functions) as $key) {
            // Keep additions, removals and methods that lost interceptability.
            if (!isset($original[$key], $new[$key])) {
                continue;
            }
            if ($original[$key]['source'] === $new[$key]['source']) {
                unset($functions[$key]);
            } elseif ($original[$key]['code'] === $new[$key]['code']) {
                $functions[$key] = false;
            } elseif ($original[$key]['signature'] === $new[$key]['signature']) {
                $functions[$key] = self::BODY_ONLY;
            } elseif ($original[$key]['params'] === $new[$key]['params']) {
                $oldBody = array_slice($original[$key]['code'], count($original[$key]['signature']));
                $newBody = array_slice($new[$key]['code'], count($new[$key]['signature']));
                $functions[$key] = $oldBody === $newBody ? self::RETURN_TYPE : self::RETURN_TYPE_AND_BODY;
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
        return self::getDeclaredTarget($source, $class, false)['ancestors'];
    }

    /**
     * Identify the target's declared ancestors and which of its methods Magento can intercept.
     *
     * Read the PHP source without loading the target so removed classes can still be inspected.
     * The plugin check looks for inherited plugins on ancestor types. It looks for inherited
     * methods in parent types and traits.
     *
     * For modified files, pass an array in $bodies to collect each interceptable method's
     * source and significant tokens for comparison.
     *
     * @param string $source PHP source to inspect
     * @param string $class Name of the class, interface or trait to inspect
     * @param bool $readMethods Set to false when only the declared ancestors are needed
     * @param array<string, array{source: string, code: string[], params: string[], signature: string[]}>|null $bodies
     * @return array{ancestors: string[], parents: string[], methods: array<string, bool>}
     */
    public static function getDeclaredTarget(
        string $source,
        string $class,
        bool $readMethods = true,
        ?array &$bodies = null
    ): array {
        $methods = [];
        $name = basename(str_replace('\\', '/', $class));
        $namespace = substr($class, 0, -strlen($name));
        $imports = ['namespace' => rtrim($namespace, '\\')];
        $parents = [];
        $traits = [];
        $declaration = $matched = false;
        $tokens = token_get_all($source);
        $final = false;
        $parentCount = null;
        foreach ($tokens as $index => $token) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($matched) {
                if ($token === '{') {
                    if ($readMethods && !$final) {
                        $methods = self::getDeclaredMethods($tokens, $index + 1, $traits, $bodies);
                    }
                    break;
                }
                if ($token === ',' || $token[0] === T_EXTENDS || $token[0] === T_IMPLEMENTS) {
                    // Every type before implements is an extended parent, e.g. StorageInterface
                    // extends both UrlFinderInterface and UrlPersistInterface.
                    if ($token[0] === T_IMPLEMENTS) {
                        $parentCount = count($parents);
                    }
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
            $declaration = in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT], true);
            if ($token[0] === T_FINAL || $token === '{' || $token === ';') {
                $final = $token[0] === T_FINAL;
            }
        }
        $types = array_merge($parents, $traits);
        foreach ($types as $index => $parent) {
            $alias = explode('\\', $parent, 2)[0];
            $prefix = $imports[strtolower($alias)] ?? $namespace . $alias;
            $types[$index] = $alias === '' ? ltrim($parent, '\\') : $prefix . substr($parent, strlen($alias));
        }
        // Traits supply methods before the parent class, but do not contribute DI declarations.
        $traits = array_splice($types, count($parents));
        return [
            'ancestors' => $types,
            'parents' => $final ? [] : array_merge(array_slice($types, 0, $parentCount), $traits),
            'methods' => $methods,
        ];
    }

    /**
     * Read only the matching class body. Never load deleted PHP or count functions inside methods.
     *
     * @param array<int, array<int, int|string>|string> $tokens
     * @param int $start
     * @param string[] $traits
     * @param array<string, array{source: string, code: string[], params: string[], signature: string[]}>|null $bodies
     * @return array<string, bool>
     */
    private static function getDeclaredMethods(array $tokens, int $start, array &$traits, ?array &$bodies): array
    {
        $methods = [];
        $depth = 1;
        $method = $first = null;
        $excluded = $function = false;
        for ($i = $start; $depth && isset($tokens[$i]); $i++) {
            $token = $tokens[$i];
            // Depth 1 is the class body, so closures inside methods cannot start a new declaration here.
            // Keep the first token so the comparison includes "abstract" or "public" before "function".
            if ($depth === 1 && $first === null && in_array($token[0], [T_PUBLIC, T_ABSTRACT, T_FUNCTION], true)) {
                $first = $i;
            }
            if ($token === '{' || $token[0] === T_CURLY_OPEN || $token[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            } elseif ($depth !== 1) {
                continue;
            } elseif ($token[0] === T_USE) {
                $names = '';
                while (isset($tokens[$i + 1]) && !in_array($tokens[$i + 1], [';', '{'], true)) {
                    $part = $tokens[++$i];
                    if (!in_array($part[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        $names .= is_array($part) ? $part[1] : $part;
                    }
                }
                $traits = array_merge($traits, explode(',', $names));
            } elseif (in_array($token[0], [T_PRIVATE, T_PROTECTED, T_STATIC, T_FINAL], true)) {
                $excluded = true;
            } elseif ($token[0] === T_FUNCTION) {
                $function = true;
            } elseif ($function && $token[0] === T_STRING) {
                // An excluded override must mask the parent's public method too.
                $method = strtolower($token[1]);
                $methods[$method] = !$excluded && self::isInterceptableName($token[1]);
                $function = false;
            }
            if ($depth === 1 && ($token === '}' || $token === ';')) {
                // Save interceptable methods when comparing files. Always clear the name and start
                // position so the next declaration cannot inherit them, even if we skipped this one.
                if ($bodies !== null && $method !== null && $methods[$method] && $first !== null) {
                    $bodies[$method] = self::getMethodContents($tokens, $first, $i);
                }
                $method = $first = null;
                $excluded = $function = false;
            }
        }
        return $methods;
    }

    /**
     * Extract the exact source and significant PHP tokens for a method's signature and body.
     *
     * Comparing the source tells us whether the method changed at all. Comparing the tokens
     * lets us ignore comments and formatting while preserving whitespace inside string literals.
     *
     * @param array<int, array<int, int|string>|string> $tokens
     * @param int $first Index of the first token in the method declaration
     * @param int $last Index of the closing brace or terminating semicolon
     * @return array{source: string, code: string[], params: string[], signature: string[]}
     */
    private static function getMethodContents(array $tokens, int $first, int $last): array
    {
        $source = '';
        $code = [];
        $depth = 0;
        for ($i = $first; $i <= $last; $i++) {
            $token = $tokens[$i];
            $text = is_array($token) ? $token[1] : $token;
            $source .= $text;
            // Ignore colons inside default parameter values when looking for the return type.
            if (!isset($signature)) {
                if ($token === '(') {
                    $depth++;
                } elseif ($token === ')') {
                    $depth--;
                } elseif ($token === ':' && $depth === 0) {
                    $params = $code;
                } elseif ($token === '{' || $token === ';') {
                    $signature = $code;
                }
            }
            if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $code[] = $text;
            }
        }
        return [
            'source' => $source,
            'code' => $code,
            'params' => $params ?? $signature ?? $code,
            'signature' => $signature ?? $code,
        ];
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
            // Skip anonymous functions so edits inside or after a closure reach the enclosing method.
            if (preg_match('/\bfunction\b\s*&?\s*[a-zA-Z_\x80-\xff]/', $potentialFunctionDeclaration)) {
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
