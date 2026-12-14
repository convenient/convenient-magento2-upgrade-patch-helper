<?php

use Ampersand\PatchHelper\Service\ConsoleCommandCompatibility;

/** @requires PHP >= 8.0 */
class ConsoleCommandCompatibilityTest extends \PHPUnit\Framework\TestCase
{
    private const COMMAND = 'Example\\Console\\CheckCommand';
    private const SOURCE = <<<'PHP'
<?php
namespace Example\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class CheckCommand extends Command
{
    // public function execute($input, $output) {}
    public function execute(InputInterface $input, OutputInterface $output)
    {
        return 0;
    }
}
PHP;

    public function test_source_path_uses_the_original_file_only_for_patched_classes(): void
    {
        $files = new \ReflectionProperty(ConsoleCommandCompatibility::class, 'originalFiles');
        if (PHP_VERSION_ID < 80100) {
            $files->setAccessible(true);
        }
        $original = $files->getValue();
        try {
            $class = ConsoleCommandCompatibility::class;
            $files->setValue(null, [$class => __FILE__]);
            self::assertSame(__FILE__, ConsoleCommandCompatibility::sourcePath($class));
            self::assertSame(__FILE__, ConsoleCommandCompatibility::sourcePath(self::class));
        } finally {
            $files->setValue(null, $original);
        }
    }

    public function test_only_the_missing_return_type_changes(): void
    {
        $expected = str_replace('OutputInterface $output)', 'OutputInterface $output): int', self::SOURCE);
        self::assertSame($expected, ConsoleCommandCompatibility::withReturnType(self::COMMAND, self::SOURCE));
        self::assertNull(ConsoleCommandCompatibility::withReturnType(self::COMMAND, $expected));
    }

    public function test_protected_command_with_fully_qualified_parent(): void
    {
        $source = str_replace(
            ['use Symfony\Component\Console\Command\Command;', 'extends Command', 'public function'],
            ['', 'extends \Symfony\Component\Console\Command\Command', 'protected function'],
            self::SOURCE
        );
        self::assertSame(
            str_replace('OutputInterface $output)', 'OutputInterface $output): int', $source),
            ConsoleCommandCompatibility::withReturnType(self::COMMAND, $source)
        );
    }

    /** @dataProvider ignoredSources */
    public function test_leaves_other_declarations_alone(string $original, string $replacement): void
    {
        $source = str_replace($original, $replacement, self::SOURCE);
        self::assertNull(ConsoleCommandCompatibility::withReturnType(self::COMMAND, $source));
    }

    /** @return array<string, string[]> */
    public function ignoredSources(): array
    {
        return [
            'unrelated parent' => ['Symfony\Component\Console\Command\Command', 'Other\Command'],
            'different class' => ['class CheckCommand', 'class OtherCommand'],
            'different method' => ['function execute', 'function run'],
            'explicit type' => ['OutputInterface $output)', 'OutputInterface $output): ?int'],
            'different parameters' => [', OutputInterface $output', ''],
            'unrelated parameter type' => ['InputInterface $input', 'OtherInterface $input'],
            'multiple classes' => ['return 0;', 'return new class {};'],
            'file dependent' => ['return 0;', 'echo __FILE__; return 0;'],
            'directory dependent' => ['return 0;', 'echo __DIR__; return 0;'],
        ];
    }
}
