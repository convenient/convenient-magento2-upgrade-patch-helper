<?php

use Ampersand\PatchHelper\Command\AnalyseCommand;
use Ampersand\PatchHelper\Command\AuditCommand;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\AuditScanner;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Patchfile\Reader;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;
use Symfony\Component\Console\Tester\CommandTester;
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

    /**
     * A real empty-to-installed diff and the scanner must produce identical findings before formatting.
     *
     * @return void
     */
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
            'virtualPlugin' => ['type' => 'Ampersand\Test\Plugin\ToPluginAndIgnore'],
            'Ampersand\TestVendor\Model\ToPluginAndIgnore' => [
                'plugins' => [['instance' => 'virtualPlugin']],
            ],
            'preferences' => ['Ampersand\TestVendor\Model\SomeClass' => '\Ampersand\Test\Model\ThirdPartyClass'],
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

        // Area DI can use a leading backslash on a preference implementation.
        $this->assertSame($actual, $this->findings($magento, $this->scanner->iterateFiles(), ['Ampersand']));
        $excluded = $this->findings($magento, $this->scanner->iterateFiles(), [], ['Ampersand\Test\Model']);
        $this->assertArrayNotHasKey('Preference', $excluded);
        $this->assertSame($actual['Plugin Enabled'], $excluded['Plugin Enabled']);

        // An exclusion wins over an explicit inclusion and only affects PHP customisations.
        $filtered = $this->findings($magento, $this->scanner->iterateFiles(), ['Ampersand'], [
            'Ampersand\Test\\', 'Ampersand\TestVendor\Setup',
        ]);
        unset($actual['Plugin Enabled'], $actual['Preference'], $actual['Setup Patch Data']);
        $this->assertSame($actual, $filtered);
    }

    /**
     * Collect the original severity, file and value of each finding from the shared validator.
     *
     * @param Magento2Instance $magento
     * @param iterable<Entry> $entries
     * @param string[] $included
     * @param string[] $excluded
     * @return array<string, array<string, array<string, string[]>>>
     */
    private function findings(Magento2Instance $magento, iterable $entries, array $included = [], array $excluded = []): array
    {
        $resolver = new GetAppCodePathFromVendorPath($magento);
        $findings = [];
        foreach ($entries as $entry) {
            $validator = new PatchOverrideValidator($magento, $entry, $resolver->getAppCodePathFromVendorPath($entry), $included, $excluded);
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

    /**
     * An excluded INFO must not select a patch entry, but a warning in the same file still must.
     *
     * @return void
     */
    public function testInfoFilterControlsReportAndReviewPatch(): void
    {
        $hidden = 'vendor/magento/module-hidden/etc/webapi.xml';
        $mixed = 'vendor/magento/module-mixed/etc/webapi.xml';
        $visible = 'vendor/magento/module-mixed-extra/etc/webapi.xml';
        $fs = new Filesystem();
        $fs->mkdir($this->root . '/empty');
        $modules = [];
        foreach ([$hidden => 'hidden', $mixed => 'mixed', $visible => 'visible'] as $file => $route) {
            $modules[dirname($file, 2) . '/'] = 'Magento_' . ucfirst($route);
            $fs->dumpFile("$this->root/$file", '<routes><route url="/V1/' . $route . '" method="GET"/></routes>');
        }
        $diff = new Process(['diff', '-urN', 'empty', 'vendor'], $this->root);
        $this->assertSame(1, $diff->run(), $diff->getErrorOutput());
        file_put_contents($this->root . '/vendor.patch', $diff->getOutput());

        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getBootErrors')->willReturn([]);
        $magento->method('getListOfPathsToModules')->willReturn($modules);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getWebApiRestRouteDefinitions')->willReturn([
            'GET /V1/mixed' => [$mixed, 'app/code/Example/Module/etc/webapi.xml'],
        ]);
        foreach ([AuditCommand::class, AnalyseCommand::class] as $class) {
            $command = $this->getMockBuilder($class)->onlyMethods(['createMagentoInstance'])->getMock();
            $command->method('createMagentoInstance')->willReturn($magento);
            $tester = new CommandTester($command);
            $this->assertSame(0, $tester->execute(['project' => $this->root, '--show-info' => true]));
            $this->assertStringContainsString('INFO count: 3', $tester->getDisplay());

            $this->assertSame(0, $tester->execute([
                'project' => $this->root,
                '--ignore-info-paths' => "./$hidden, vendor/magento/module-mixed/,",
                '--show-info' => true,
            ]));
            $report = $tester->getDisplay();
            $this->assertStringContainsString('WARN count: 1', $report);
            $this->assertStringContainsString('INFO count: 1', $report);
            $this->assertStringNotContainsString($hidden, $report);
            $this->assertStringContainsString($mixed, $report);
            $this->assertStringContainsString($visible, $report);
            if ($class === AuditCommand::class) {
                $this->assertFileDoesNotExist($this->root . '/vendor_files_to_check.patch');
            }
        }
        $patch = file_get_contents($this->root . '/vendor_files_to_check.patch');
        $this->assertStringNotContainsString($hidden, $patch);
        $this->assertStringContainsString($mixed, $patch);
        $this->assertStringContainsString($visible, $patch);
    }

    /**
     * Each file declaring the same REST route or GraphQL field reports the other contributors.
     *
     * @return void
     */
    public function testReciprocalRestAndGraphQlWarnings(): void
    {
        $fs = new Filesystem();
        $a = 'vendor/example/one/etc';
        $b = 'vendor/example/two/etc';
        $c = 'vendor/example/three/etc';
        $core = 'vendor/magento/catalog/etc';
        $fs->dumpFile("$this->root/$a/webapi.xml", '<routes><route url="/V1/item" method="GET"/></routes>');
        $fs->dumpFile("$this->root/$b/webapi.xml", '<routes><route url="/V1/item" method="GET"/><route url="/V1/store" method="GET"/></routes>');
        $fs->dumpFile("$this->root/$core/webapi.xml", '<routes><route url="/V1/store" method="GET"/></routes>');
        $fs->dumpFile("$this->root/old/example/one/etc/schema.graphqls", 'type Query { totals: Int }');
        $fs->dumpFile("$this->root/$a/schema.graphqls", 'type Query { cart: String totals: Float }');
        $fs->dumpFile("$this->root/$b/schema.graphqls", 'type Query { cart: String totals: Float }');
        $fs->dumpFile("$this->root/$c/schema.graphqls", 'type Query { cart: String }');
        $diff = new Process(['diff', '-urN', 'old', 'vendor'], $this->root);
        $this->assertSame(1, $diff->run(), $diff->getErrorOutput());
        file_put_contents($this->root . '/vendor.patch', $diff->getOutput());

        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getBootErrors')->willReturn([]);
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfPathsToModules')->willReturn([
            'vendor/example/one/' => 'Example_One',
            'vendor/example/two/' => 'Example_Two',
            'vendor/example/three/' => 'Example_Three',
            'vendor/magento/catalog/' => 'Magento_Catalog',
        ]);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getWebApiRestRouteDefinitions')->willReturn([
            'GET /V1/item' => ["$a/webapi.xml", "$b/webapi.xml"],
            'GET /V1/store' => ["$core/webapi.xml", "$b/webapi.xml"],
        ]);
        $magento->method('getGraphQlRootFieldDefinitions')->willReturn([
            'Query cart' => ["$a/schema.graphqls", "$b/schema.graphqls", "$c/schema.graphqls"],
            'Query totals' => ["$a/schema.graphqls", "$b/schema.graphqls"],
        ]);
        foreach ([AnalyseCommand::class, AuditCommand::class] as $class) {
            $command = $this->getMockBuilder($class)->onlyMethods(['createMagentoInstance'])->getMock();
            $command->method('createMagentoInstance')->willReturn($magento);
            $tester = new CommandTester($command);
            $input = ['project' => $this->root];
            if ($class === AnalyseCommand::class) {
                $input['--phpstorm-threeway-diff-commands'] = true;
            }
            $this->assertSame(0, $tester->execute($input));
            $report = $tester->getDisplay();
            $this->assertStringContainsString('WARN count: 12', $report);
            $this->assertSame(2, substr_count($report, '(GET /V1/item)'));
            $this->assertSame(2, substr_count($report, '(GET /V1/store)'));
            $this->assertSame(6, substr_count($report, '(Query cart)'));
            $this->assertSame(2, substr_count($report, '(Query totals)'));
            if ($class === AnalyseCommand::class) {
                $this->assertStringContainsString('GraphQL Query changed', $report);
                $this->assertStringContainsString('REST WebAPI target changed', $report);
                $this->assertStringContainsString(
                    "phpstorm diff $a/schema.graphqls $b/schema.graphqls old/example/one/etc/schema.graphqls",
                    $report
                );
                $patch = file_get_contents($this->root . '/vendor_files_to_check.patch');
                foreach ([$a, $b, $c] as $module) {
                    $this->assertStringContainsString("$module/schema.graphqls", $patch);
                }
            }

            // Filtering the source files still includes declarations from the other modules.
            $this->assertSame(0, $tester->execute(['project' => $this->root, '--filter' => "$b/webapi.xml"]));
            $this->assertStringContainsString("$a/webapi.xml (GET /V1/item)", $tester->getDisplay());
        }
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
