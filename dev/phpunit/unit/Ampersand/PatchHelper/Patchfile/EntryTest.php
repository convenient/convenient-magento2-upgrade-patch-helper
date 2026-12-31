<?php

use Ampersand\PatchHelper\Patchfile\Entry\InterceptablePhpFunctions;

class EntryTest extends \PHPUnit\Framework\TestCase
{
    public function testEditsOutsideTheLastMethodDoNotAffectIt(): void
    {
        $before = ['<?php', 'class Target {', '    public function render() { return "ok"; }', '}'];
        $after = ['<?php', 'declare(strict_types=1);', $before[1], $before[2], '}', ''];
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [4 => '}'],
            'new' => [2 => $after[1], 5 => '}'],
        ]);
        $this->assertSame([], $patch->getFunctions());
    }

    /**
     * @testWith [3, "        $filter = function ($value): bool {", "body_only"]
     *           [4, "            return $value >= 0;", "body_only"]
     *           [6, "        return array_values(array_filter($items, $filter));", "body_only"]
     *           [4, "            return $value > 0; // positive only", false]
     */
    public function testEditsInAndAfterClosureBelongToEnclosingMethod(int $line, string $replacement, $expected): void
    {
        $before = [
            '<?php class Target {',
            '    public function filterItems($items) {',
            '        $filter = function ($value) {',
            '            return $value > 0;',
            '        };',
            '        return array_filter($items, $filter);',
            '    }',
            '}',
        ];
        $after = $before;
        $after[$line - 1] = $replacement;
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [$line => $before[$line - 1]], 'new' => [$line => $replacement],
        ]);
        $this->assertSame(['filteritems' => $expected], $patch->getFunctions());
    }

    public function testMethodChangesPreserveSignaturesAndLiteralWhitespace(): void
    {
        $before = [
            '<?php class Target {',
            '    public function render(',
            '        string $value = "a b"',
            '    ) { return $value; }',
            '    public function label() { return "one two"; }',
            '}',
        ];
        $after = $before;
        $after[3] = '    ): string { return $value; }';
        $after[4] = '    public function label() { return "one  two"; }';
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [4 => $before[3], 5 => $before[4]],
            'new' => [4 => $after[3], 5 => $after[4]],
        ]);
        $this->assertSame(['render' => 'return_type', 'label' => 'body_only'], $patch->getFunctions());
    }

    /**
     * @testWith ["return  $value;", "return_type"]
     *           ["return trim($value);", "return_type_and_body"]
     */
    public function testReturnTypeChangeWithBodyEdit(string $body, string $expected): void
    {
        $before = ['<?php class Target {', '    public function render($value) { return $value; }', '}'];
        $after = [$before[0], '    public function render($value): string { ' . $body . ' }', '}'];
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [2 => $before[1]], 'new' => [2 => $after[1]],
        ]);
        $this->assertSame(['render' => $expected], $patch->getFunctions());
    }

    public function testFilterPreservesMethodsOnlyInterceptableOnOneSide(): void
    {
        $before = ['<?php class Target {', '    public function save() {}', '    public function oldName() {}', '}'];
        $after = [$before[0], '    final public function save() {}', '    public function newName() {}', '}'];
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [2 => $before[1], 3 => $before[2]],
            'new' => [2 => $after[1], 3 => $after[2]],
        ]);
        $this->assertSame(
            ['newname' => 'signature', 'save' => 'signature', 'oldname' => 'signature'],
            $patch->getFunctions()
        );
    }

    public function testChangedParametersStillAffectInheritedHooks(): void
    {
        $before = ['<?php class Target {', '    public function save($data = array(), $id = null) {}', '}'];
        $after = [$before[0], '    public function save($data = array()) {}', '}'];
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [2 => $before[1]], 'new' => [2 => $after[1]],
        ]);
        $this->assertSame(['save' => 'signature'], $patch->getFunctions());
    }

    public function testFormattingAndCommentsDoNotMaskAnotherMethodChange(): void
    {
        $before = [
            '<?php class Target {',
            '    public function render() { return 1; }',
            '    public function save() {}',
            '}',
        ];
        $after = $before;
        $after[1] = '    public function render() { /* note */ return  1; }';
        $after[2] = '    public function save() { return true; }';
        $patch = new InterceptablePhpFunctions('Target.php', $after, $before, [
            'original' => [2 => $before[1], 3 => $before[2]],
            'new' => [2 => $after[1], 3 => $after[2]],
        ]);
        $this->assertSame(['render' => false, 'save' => 'body_only'], $patch->getFunctions());
    }

    public function testPluginDetectionStillValidatesPatchLines(): void
    {
        $patch = new InterceptablePhpFunctions('Target.php', ['<?php'], ['<?php'], [
            'original' => [1 => 'incorrect'], 'new' => [],
        ]);
        $this->expectException(\Ampersand\PatchHelper\Exception\PluginDetectionException::class);
        $this->expectExceptionMessage('Target.php - on line 1 - incorrect does not equal <?php');
        $patch->getFunctions();
    }

    /** Both new and changed targets use the same exclusions for lifecycle methods. */
    public function testLifecycleMethodsCannotBeIntercepted(): void
    {
        foreach (['__construct', '__destruct', '__sleep', '__wakeup', '__clone', '_resetState'] as $method) {
            $this->assertFalse(InterceptablePhpFunctions::isInterceptableName($method), $method);
        }
    }

    /** Comments and neighbouring class declarations must not cause an unrelated class to load. */
    public function testOnlyMatchingPhpDeclarationsCanInheritPlugins(): void
    {
        $source = <<<'PHP'
<?php
// class Helper extends Base {}
interface Contract extends ParentContract {}
class Example /* comment */ implements Contract {}
class Other {}
PHP;
        $this->assertSame(['Contract'], InterceptablePhpFunctions::getDeclaredAncestors($source, 'Example'));
        $this->assertSame(['ParentContract'], InterceptablePhpFunctions::getDeclaredAncestors($source, 'Contract'));
        $this->assertSame([], InterceptablePhpFunctions::getDeclaredAncestors($source, 'Helper'));
        $this->assertSame([], InterceptablePhpFunctions::getDeclaredAncestors($source, 'Other'));
    }

    /** Only methods declared on the deleted target can be verified without executing its dependencies. */
    public function testRemovedTargetDoesNotBorrowMethodsFromOtherClasses(): void
    {
        $source = <<<'PHP'
<?php
class ParentClass { public function inherited() {} }
class Target extends ParentClass implements Contract {
    private function hidden() {}
    public function __construct() {}
    public function execute() { function nested() {} }
}
final class FinalTarget extends ParentClass { public function execute() {} }
PHP;
        $this->assertSame([
            'ancestors' => ['ParentClass', 'Contract'],
            'parents' => ['ParentClass'],
            'methods' => ['hidden' => false, '__construct' => false, 'execute' => true],
        ], InterceptablePhpFunctions::getDeclaredTarget($source, 'Target'));
        $this->assertSame([], InterceptablePhpFunctions::getDeclaredTarget($source, 'FinalTarget')['methods']);
    }

    /** A missing parent must not hide plugins declared on imported interfaces. */
    public function testDeclaredAncestorsUseQualifiedNames(): void
    {
        $source = <<<'PHP'
<?php
namespace Vendor\Model;
use Vendor\Base as ParentClass;
use Vendor\Api\{First, Second as Alias};
class Example extends ParentClass implements First, Alias, Local, \Other\Contract {}
PHP;
        $this->assertSame([
            'Vendor\Base', 'Vendor\Api\First', 'Vendor\Api\Second', 'Vendor\Model\Local', 'Other\Contract',
        ], InterceptablePhpFunctions::getDeclaredAncestors($source, 'Vendor\Model\Example'));
    }

    /**
     *
     */
    public function testNewlineAtEndOfFile()
    {
        $reader = new \Ampersand\PatchHelper\Patchfile\Reader(
            BASE_DIR . '/dev/phpunit/unit/resources/line-endings/newlines.diff'
        );

        $entries = $reader->getFiles();
        $this->assertCount(1, $entries);
        $patchFile = $entries[0];
        $this->assertEmpty($patchFile->getAffectedInterceptablePhpFunctions());
    }

    public function testInvalidOriginalFileType()
    {
        $entry = new \Ampersand\PatchHelper\Patchfile\Entry(__DIR__, 'foo.php', 'bar.TXT');
        $this->assertEquals([], $entry->getAffectedInterceptablePhpFunctions());
    }

    public function testInvalidNewFileType()
    {
        $entry = new \Ampersand\PatchHelper\Patchfile\Entry(__DIR__, 'foo.TXT', 'bar.php');
        $this->assertEquals([], $entry->getAffectedInterceptablePhpFunctions());
    }

    public function testGetModifiedLines()
    {
        $reader = new \Ampersand\PatchHelper\Patchfile\Reader(
            BASE_DIR . '/dev/phpunit/unit/resources/entry-diffs/modified-lines.diff'
        );

        $entries = $reader->getFiles();
        $this->assertCount(1, $entries);
        /** @var \Ampersand\PatchHelper\Patchfile\Entry $entry */
        $entry = $entries[0];

        $modifiedLines = $entry->getModifiedLines($entry->getHunks());

        $expectedOriginalLines = [
            208 => '            $this->messageManager->addError($e->getMessage());',
            210 => '            $this->messageManager->addException('
        ];

        $this->assertEquals($expectedOriginalLines, $modifiedLines['original']);

        $expectedNewLines = [
            208 => '            $this->messageManager->addErrorMessage($e->getMessage());',
            210 => '            $this->messageManager->addExceptionMessage('
        ];

        $this->assertEquals($expectedNewLines, $modifiedLines['new']);
    }

    /**
     * @dataProvider getHunksDataProvider
     */
    public function testGetHunks($filename, $expectedSize)
    {
        $reader = new \Ampersand\PatchHelper\Patchfile\Reader(
            BASE_DIR . '/dev/phpunit/unit/resources/entry-diffs/' . $filename
        );

        $entries = $reader->getFiles();
        $this->assertCount(1, $entries);
        /** @var \Ampersand\PatchHelper\Patchfile\Entry $entry */
        $entry = $entries[0];

        $this->assertCount($expectedSize, $entry->getHunks());
    }

    /**
     * @return array
     */
    public function getHunksDataProvider()
    {
        return [
            ['one-hunk.diff', 1],
            ['two-hunks.diff', 2],
            ['three-hunks.diff', 3],
            ['nine-hunks.diff', 9]
        ];
    }
}
