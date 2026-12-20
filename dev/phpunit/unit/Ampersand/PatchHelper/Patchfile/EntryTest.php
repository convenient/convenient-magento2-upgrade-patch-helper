<?php

use Ampersand\PatchHelper\Patchfile\Entry\InterceptablePhpFunctions;

class EntryTest extends \PHPUnit\Framework\TestCase
{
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
