<?php

use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\AuditScanner;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Patchfile\Reader;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

class AuditScannerTest extends \PHPUnit\Framework\TestCase
{
    /** @var string */
    private $root;

    /** @var string[] */
    private $messages = [];

    /** @var AuditScanner */
    private $scanner;

    /** Use an isolated project so the comparison never touches a Magento installation. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/patch-helper-scan-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->scanner = new AuditScanner($this->root, function (string $message) {
            $this->messages[] = $message;
        });
    }

    /** Remove the temporary project without following its symlinks. */
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** A real empty-to-installed diff and the scanner must produce identical findings before formatting. */
    public function testSameFindingsAsAnEmptyBaselineDiff(): void
    {
        $source = BASE_DIR . '/dev/TestVendorModule/src/module';
        $local = BASE_DIR . '/dev/TestModule/app';
        $resources = BASE_DIR . '/dev/phpunit/unit/resources/checks';
        $module = $this->root . '/vendor/example/module';
        $fs = new Filesystem();
        $fs->mkdir($this->root . '/empty');
        $fs->mirror($source . '/etc', $module . '/etc');
        $fs->copy($source . '/etc/queue_consumer.after.xml', $module . '/etc/queue_consumer.xml');
        $fs->copy($resources . '/HyvaCmsJson/vendor/hyva-themes/core/etc/hyva_cms/components.json', $module . '/etc/hyva_cms/components.json');
        $fs->copy($source . '/view/frontend/email/redundant.html', $module . '/view/frontend/email/redundant.html');
        $override = '/design/frontend/Ampersand/theme/Ampersand_TestVendor/email/redundant.html';
        $fs->copy($local . $override, $this->root . '/app' . $override);
        require_once $resources . '/SetupPatchDataPhp/stub.php';
        foreach (['Model/ToPluginAndIgnore.php', 'Model/SomeClass.php', 'Setup/Patch/Data/SomeDataChanges.php'] as $file) {
            $fs->copy("$source/$file", "$module/$file");
            require_once "$source/$file";
        }
        require_once $local . '/code/Ampersand/Test/Plugin/ToPluginAndIgnore.php';
        require_once $local . '/code/Ampersand/Test/Model/ThirdPartyClass.php';

        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getListOfPathsToModules')->willReturn(['vendor/example/module/' => 'Ampersand_TestVendor']);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getListOfHtmlFiles')->willReturn([$this->root . '/app' . $override]);
        $magento->method('getDbSchemaPrimaryDefinition')->willReturn([]);
        $magento->method('getWebApiRestRouteDefinitions')->willReturn([]);
        $magento->method('getGraphQlRootFieldDefinitions')->willReturn([]);
        $magento->method('getHyvaCmsComponentDefinitions')->willReturn([[
            'file' => 'app/code/Example/Other/etc/hyva_cms/components.json',
            'definitions' => ['added_card' => []],
        ]]);
        $magento->method('getAreaConfig')->willReturn(['global' => [
            'Ampersand\TestVendor\Model\ToPluginAndIgnore' => [
                'plugins' => [['instance' => 'Ampersand\Test\Plugin\ToPluginAndIgnore']],
            ],
            'preferences' => ['Ampersand\TestVendor\Model\SomeClass' => 'Ampersand\Test\Model\ThirdPartyClass'],
        ]]);
        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference'])->getMock();
        $config->method('getPreference')->willReturnArgument(0);
        $magento->method('getConfig')->willReturn($config);

        $diff = new Process(['diff', '-urN', 'empty', 'vendor'], $this->root);
        $this->assertSame(1, $diff->run(), $diff->getErrorOutput());
        file_put_contents($this->root . '/reference.patch', $diff->getOutput());
        $reader = new Reader($this->root . '/reference.patch');
        $expected = $this->findings($magento, $reader->iterateFiles());
        unlink($this->root . '/reference.patch');

        $actual = $this->findings($magento, $this->scanner->iterateFiles());
        $this->assertSame($expected, $actual);
        $this->assertEqualsCanonicalizing([
            'Plugin Enabled', 'Preference', 'Redundant Override', 'Setup Patch Data', 'Hyva CMS added',
            'Queue consumer added', 'Indexer added', 'System config added', 'CSP added', 'REST WebAPI added',
            'DB schema added', 'GraphQL Query added', 'GraphQL Mutation added', 'GraphQL Type Field added',
        ], array_keys($actual));
        $this->assertSame([], $this->messages);
    }

    /** Collect the original severity, file and value of each finding from the shared validator. */
    private function findings(Magento2Instance $magento, iterable $entries): array
    {
        $resolver = new GetAppCodePathFromVendorPath($magento);
        $findings = [];
        foreach ($entries as $entry) {
            $validator = new PatchOverrideValidator($magento, $entry, $resolver->getAppCodePathFromVendorPath($entry), []);
            if (!$validator->canValidate()) {
                continue;
            }
            $validator->validate();
            $this->assertSame([], $entry->getDiagnostics());
            $this->assertSame([], $validator->getIgnored());
            foreach (['WARN' => $validator->getWarnings(), 'INFO' => $validator->getInfos()] as $level => $types) {
                foreach ($types as $type => $values) {
                    $findings[$type][$entry->getPath()][$level] = $values;
                }
            }
        }
        return $findings;
    }

    /** Check eligibility belongs to the validator, including for future file types. */
    public function testStreamsNonEmptyFilesWithoutAnExtensionList(): void
    {
        mkdir($this->root . '/vendor');
        file_put_contents($this->root . '/vendor/example.custom', 'declaration');
        file_put_contents($this->root . '/vendor/no-extension', 'another declaration');
        touch($this->root . '/vendor/empty.xml');
        symlink('missing', $this->root . '/vendor/z-broken');

        $entries = $this->scanner->iterateFiles();
        $this->assertSame('vendor/example.custom', $entries->current()->getPath());
        $this->assertSame([], $this->messages);
        $this->assertSame(['vendor/example.custom', 'vendor/no-extension'], array_map(function ($entry) {
            return $entry->getPath();
        }, iterator_to_array($entries)));
        $this->assertCount(1, $this->messages);
    }

    /** Register the real directory as Magento does when Composer links a local package. */
    private function linkedModule(): Magento2Instance
    {
        mkdir($this->root . '/vendor');
        mkdir($this->root . '/module');
        symlink('../module', $this->root . '/vendor/example');
        return $this->registeredModule('module/');
    }

    /** Use Magento's module lookup with the fixture's registered directory. */
    private function registeredModule(string $directory): Magento2Instance
    {
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()
            ->onlyMethods(['getMagentoRoot', 'getListOfPathsToModules', 'getConfig', 'getCustomThemes', 'getMinificationResolver'])
            ->getMock();
        $magento->method('getMagentoRoot')->willReturn(realpath($this->root));
        $magento->method('getListOfPathsToModules')->willReturn([$directory => 'Ampersand_TestVendor']);
        return $magento;
    }

    /** An interface and its default implementation belong to the same linked module. */
    public function testLinkedModuleOwnPreferenceIsNotAnOverride(): void
    {
        $magento = $this->linkedModule();
        $fs = new Filesystem();
        foreach (['Api/ExampleInterface.php', 'Model/Example.php'] as $file) {
            $fs->copy(BASE_DIR . '/dev/TestVendorModule/src/module/' . $file, $this->root . '/module/' . $file);
            require_once $this->root . '/module/' . $file;
        }
        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference'])->getMock();
        $config->expects($this->exactly(2))->method('getPreference')->willReturn(\Ampersand\TestVendor\Model\Example::class);
        $magento->method('getConfig')->willReturn($config);
        $this->assertSame([], $this->findings($magento, $this->scanner->iterateFiles()));
    }

    /** Linking just the interface into a registered module must not change which module owns it. */
    public function testLinkedInterfaceKeepsItsRegisteredModule(): void
    {
        $magento = $this->registeredModule('vendor/example/');
        $source = BASE_DIR . '/dev/TestVendorModule/src/module';
        $module = $this->root . '/vendor/example';
        $fs = new Filesystem();
        $fs->mkdir($module . '/Api');
        $fs->copy($source . '/Api/ExampleTwoInterface.php', $this->root . '/shared/ExampleTwoInterface.php');
        symlink('../../../shared/ExampleTwoInterface.php', $module . '/Api/ExampleTwoInterface.php');
        $fs->copy($source . '/Model/ExampleTwo.php', $module . '/Model/ExampleTwo.php');
        require_once $module . '/Api/ExampleTwoInterface.php';
        require_once $module . '/Model/ExampleTwo.php';

        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference'])->getMock();
        $config->expects($this->exactly(2))->method('getPreference')->willReturn(\Ampersand\TestVendor\Model\ExampleTwo::class);
        $magento->method('getConfig')->willReturn($config);
        $this->assertSame([], $this->findings($magento, $this->scanner->iterateFiles()));
    }

    /** A theme falling back to the module is different from a theme containing an identical copy. */
    public function testLinkedTemplateOnlyReportsTheThemeCopy(): void
    {
        $magento = $this->linkedModule();
        $file = 'view/frontend/templates/example.phtml';
        $source = $this->root . '/module/' . $file;
        $copy = $this->root . '/app/design/frontend/Example/theme/Ampersand_TestVendor/templates/example.phtml';
        $fs = new Filesystem();
        $fs->dumpFile($source, '<p>Example</p>');
        $fs->copy($source, $copy);
        $theme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode'])->getMock();
        $magento->method('getCustomThemes')->willReturn([$theme, $theme]);
        $resolver = $this->getMockBuilder(stdClass::class)->addMethods(['resolve'])->getMock();
        $resolver->method('resolve')->willReturnOnConsecutiveCalls(realpath($source), $copy);
        $magento->method('getMinificationResolver')->willReturn($resolver);
        $this->assertSame([
            'Redundant Override' => ['vendor/example/' . $file => ['WARN' => [$copy]]],
        ], $this->findings($magento, $this->scanner->iterateFiles()));
    }

    /** Magento registers the real module directory, but both reports should keep the vendor path. */
    public function testLinkedModuleWithBrokenExternalAndCyclicPaths(): void
    {
        $magento = $this->linkedModule();
        mkdir($this->root . '/module/etc');
        symlink('.', $this->root . '/module/cycle');
        symlink('missing', $this->root . '/vendor/broken');
        symlink('..', $this->root . '/module/project');
        symlink('../..', $this->root . '/vendor/external');
        $file = 'vendor/example/etc/queue_consumer.xml';
        file_put_contents($this->root . '/' . $file, '<config><consumer name="new" queue="new"/></config>');
        mkdir($this->root . '/vendor_orig/example/etc', 0700, true);
        file_put_contents($this->root . '/vendor_orig/example/etc/queue_consumer.xml', '<config><consumer name="old" queue="old"/></config>');
        $entries = iterator_to_array($this->scanner->iterateFiles(), false);
        $this->assertCount(1, $entries);
        $this->assertSame($file, $entries[0]->getPath());
        $this->assertTrue($entries[0]->fileWasAdded());
        $this->assertFalse($entries[0]->fileWasModified());
        $this->assertFalse($entries[0]->fileWasRemoved());

        $resolver = new GetAppCodePathFromVendorPath($magento);
        $this->assertSame('app/code/Ampersand/TestVendor/etc/queue_consumer.xml', $resolver->getAppCodePathFromVendorPath($entries[0]));

        $added = ['Queue consumer added' => [$file => ['INFO' => ['new' => 'new']]]];
        $this->assertSame($added, $this->findings($magento, $entries));
        $upgrade = new Entry($this->root, $file, 'vendor_orig/example/etc/queue_consumer.xml');
        $this->assertSame($added + [
            'Queue consumer removed' => [$file => ['INFO' => ['old' => 'old']]],
        ], $this->findings($magento, [$upgrade]));
        $this->assertSame([
            'Audit skipped vendor/broken (missing or unreadable).',
            'Audit skipped vendor/example/cycle (directory symlink cycle).',
            'Audit skipped vendor/example/project (directory symlink cycle).',
            'Audit skipped vendor/external (outside the project).',
        ], $this->messages);
    }

    /** A missing required root must not look like a clean audit. */
    public function testMissingVendorFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot scan vendor/');
        iterator_to_array($this->scanner->iterateFiles());
    }
}
