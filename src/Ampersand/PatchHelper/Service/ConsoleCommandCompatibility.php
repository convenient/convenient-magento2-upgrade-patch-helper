<?php

namespace Ampersand\PatchHelper\Service;

use Composer\Autoload\ClassLoader;
use Symfony\Component\Console\Command\Command;

/**
 * Let the helper bootstrap Magento when a legacy console command is missing the
 * int return type required by Symfony Console 7.
 *
 * With uncompiled DI, Magento can call class_exists() on command classes while
 * checking for plugins. PHP checks the signature of execute() as soon as it
 * loads the class. An incompatible declaration stops analysis before Magento
 * finishes booting, even though the helper never runs the command.
 *
 * When Symfony requires int, we register an autoloader ahead of Composer for
 * the duration of Bootstrap::create(). It asks the project's Composer loader
 * for the source file and only handles direct Symfony Command subclasses in
 * a Console namespace whose execute() takes InputInterface and OutputInterface
 * and declares no return type.
 * Other classes fall through to the normal autoloaders.
 *
 * We add ": int" to a temporary copy and load it in the helper process. The
 * copy is deleted immediately, but PHP keeps the class loaded and reflection
 * still reports the temporary filename. We remember the original path so the
 * helper can compare the actual project files.
 *
 * The project files remain unchanged. The command still needs an upstream fix
 * for Magento itself, and this workaround cannot guarantee it returns an integer.
 */
final class ConsoleCommandCompatibility
{
    /** @var array<string, string> */
    private static $originalFiles = [];

    /**
     * Reflection keeps the temporary filename after the copy is deleted.
     * @return string|false
     */
    public static function sourcePath(string $class)
    {
        $reflection = new \ReflectionClass($class);
        return realpath(self::$originalFiles[$reflection->getName()] ?? $reflection->getFileName());
    }

    public static function register(string $project): ?\Closure
    {
        if (
            PHP_VERSION_ID < 80000
            || (string) (new \ReflectionMethod(Command::class, 'execute'))->getReturnType() !== 'int'
        ) {
            return null;
        }

        $composer = ClassLoader::getRegisteredLoaders()[realpath($project . '/vendor')] ?? null;
        if (!$composer) {
            return null;
        }

        $loader = static function (string $class) use ($composer): void {
            if (strpos($class, '\\Console\\') === false || !($file = $composer->findFile($class))) {
                return;
            }

            $source = file_get_contents($file);
            $fixed = $source === false ? null : self::withReturnType($class, $source);
            if ($fixed === null || !($copy = tmpfile())) {
                return;
            }

            try {
                if (fwrite($copy, $fixed) === strlen($fixed) && fflush($copy)) {
                    fwrite(STDERR, "Analysis only: added missing : int to {$class}::execute()\n");
                    require stream_get_meta_data($copy)['uri'];
                    self::$originalFiles[$class] = $file;
                }
            } finally {
                fclose($copy);
            }
        };

        spl_autoload_register($loader, true, true);
        return $loader;
    }

    // Only handle a single direct Symfony command with a conventional execute() declaration.
    public static function withReturnType(string $class, string $source): ?string
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static function (\PhpToken $token): bool {
            return !$token->isIgnorable();
        }));
        $namespace = '';
        $parents = ['\\' . Command::class];
        $matched = false;
        $offset = null;
        foreach ($tokens as $i => $token) {
            if ($token->is([T_FILE, T_DIR, T_INTERFACE, T_TRAIT]) || $token->getTokenName() === 'T_ENUM') {
                return null;
            }
            if ($token->is(T_NAMESPACE)) {
                if ($namespace !== '' || ($tokens[$i + 2]->text ?? '') !== ';') {
                    return null;
                }
                $namespace = $tokens[$i + 1]->text . '\\';
            }
            if (
                $token->is(T_USE)
                && ltrim($tokens[$i + 1]->text, '\\') === Command::class
                && $tokens[$i + 2]->text === ';'
            ) {
                $parents[] = 'Command';
            }
            if ($token->is(T_CLASS) && ($tokens[$i - 1]->id ?? null) !== T_DOUBLE_COLON) {
                if (
                    $matched || $namespace . $tokens[$i + 1]->text !== $class
                    || !$tokens[$i + 2]->is(T_EXTENDS)
                    || !in_array($tokens[$i + 3]->text, $parents, true)
                ) {
                    return null;
                }
                $matched = true;
            }
            if (
                $matched && $token->is(T_FUNCTION) && ($tokens[$i + 1]->text ?? '') === 'execute'
                && $tokens[$i - 1]->is([T_PUBLIC, T_PROTECTED])
            ) {
                $signature = '/\Gfunction\s+execute\s*\(\s*InputInterface\s+\$\w+\s*,\s*'
                    . 'OutputInterface\s+\$\w+\s*\)(?=\s*\{)/';
                if ($offset !== null || !preg_match($signature, $source, $match, 0, $token->pos)) {
                    return null;
                }
                $offset = $token->pos + strlen($match[0]);
            }
        }

        return $offset === null ? null : substr_replace($source, ': int', $offset, 0);
    }
}
