<?php

use Ampersand\PatchHelper\Checks\ThemeViewXml;
use Ampersand\PatchHelper\Command\AnalyseCommand;
use Ampersand\PatchHelper\Command\AuditCommand;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Patchfile\InstalledFiles;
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

    /** Use an isolated project so the comparison never touches a Magento installation. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/patch-helper-scan-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->root = realpath($this->root);
    }

    private function scanner(Magento2Instance $magento): InstalledFiles
    {
        return new InstalledFiles($this->root, function (string $message) {
            $this->messages[] = $message;
        }, $magento);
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
        $magento->method('getListOfPathsToModules')->willReturn([
            'vendor/example/module/' => 'Ampersand_TestVendor',
            'app/code/Ampersand/TestVendor/' => 'Ampersand_TestVendor',
        ]);
        $magento->method('getListOfThemeCodesToPaths')->willReturn([]);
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
        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference', 'getVirtualTypes'])->getMock();
        $config->method('getPreference')->willReturnArgument(0);
        $magento->method('getConfig')->willReturn($config);

        $diff = new Process(['diff', '-urN', 'empty', 'vendor'], $this->root);
        $this->assertSame(1, $diff->run(), $diff->getErrorOutput());
        file_put_contents($this->root . '/reference.patch', $diff->getOutput());
        $reader = new Reader($this->root . '/reference.patch');
        $expected = $this->findings($magento, $reader->iterateFiles());
        unlink($this->root . '/reference.patch');

        $actual = $this->findings($magento, $this->scanner($magento)->iterateFiles());
        $this->assertSame($expected, $actual);
        $this->assertEqualsCanonicalizing([
            'Plugin Enabled', 'Preference', 'Redundant Override', 'Setup Patch Data', 'Hyva CMS added',
            'Queue consumer added', 'Indexer added', 'System config added', 'CSP added', 'REST WebAPI added',
            'DB schema added', 'GraphQL Query added', 'GraphQL Mutation added', 'GraphQL Type Field added',
        ], array_keys($actual));
        $this->assertSame([], $this->messages);

        // Area DI can use a leading backslash on a preference implementation.
        $this->assertSame($actual, $this->findings($magento, $this->scanner($magento)->iterateFiles(), ['Ampersand']));
        $excluded = $this->findings($magento, $this->scanner($magento)->iterateFiles(), [], ['Ampersand\Test\Model']);
        $this->assertArrayNotHasKey('Preference', $excluded);
        $this->assertSame($actual['Plugin Enabled'], $excluded['Plugin Enabled']);

        // An exclusion wins over an explicit inclusion and only affects PHP customisations.
        $filtered = $this->findings($magento, $this->scanner($magento)->iterateFiles(), ['Ampersand'], [
            'Ampersand\Test\\', 'Ampersand\TestVendor\Setup',
        ]);
        unset($actual['Plugin Enabled'], $actual['Preference'], $actual['Setup Patch Data']);
        $this->assertSame($actual, $filtered);

        // Compare identical fixtures in both locations, including PHP targets and setup.
        $fs->mirror($module, $this->root . '/app/code/Ampersand/TestVendor');
        $files = new InstalledFiles($this->root, null, $magento);
        $both = $this->findings($magento, $files->iterateFiles());
        foreach ($expected as $type => $findings) {
            foreach ($findings as $file => $values) {
                $path = str_replace('vendor/example/module/', 'app/code/Ampersand/TestVendor/', $file);
                $this->assertSame($values, $both[$type][$file], $file);
                $this->assertSame($values, $both[$type][$path], $path);
            }
        }
    }

    /**
     * Use the actual contributor indexes so linked declarations cannot warn about their own aliases.
     *
     * @return void
     */
    public function testLinkedLocalDeclarationsAndInfoOrder(): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/app/code/Example");
        $fs->dumpFile("$this->root/vendor/example/module/etc/db_schema.xml", '<schema><table name="vendor_table"/></schema>');
        $fs->dumpFile("$this->root/app/etc/db_schema.xml", '<schema><table name="vendor_table"/></schema>');
        foreach (['Sample', 'Second', 'Disabled'] as $module) {
            $dir = "$this->root/packages/$module";
            $fs->dumpFile("$dir/etc/webapi.xml", '<routes><route url="/V1/cart" method="GET"/></routes>');
            $fs->dumpFile("$dir/etc/schema.graphqls", 'type Query { cart: String }');
            symlink($dir, "$this->root/app/code/Example/$module");
        }
        // Matching declarations in an unregistered dependency must not contribute to either command.
        $fs->copy("$this->root/packages/Sample/etc/webapi.xml", "$this->root/vendor/example/backup/etc/webapi.xml");
        $fs->copy("$this->root/packages/Sample/etc/schema.graphqls", "$this->root/vendor/example/backup/etc/schema.graphqls");
        // Disabled declarations must stay out of the contributor indexes, even through a vendor alias.
        $fs->dumpFile("$this->root/packages/Disabled/etc/db_schema.xml", '<schema><table name="vendor_table"/></schema>');
        symlink("$this->root/packages/Disabled", "$this->root/vendor/example/alias");
        symlink("$this->root/packages/Sample", "$this->root/app/code/Example/AAlias");
        symlink("$this->root/packages/Sample", "$this->root/app/code/Example/ZAlias");
        foreach (['Backup', 'Sample/tests', 'Sample/dev/tools'] as $dir) {
            $fs->dumpFile("$this->root/app/code/Example/$dir/etc/schema.graphqls", 'type Query { cart: String }');
        }
        foreach (['Test', 'Sample/Test/Unit', 'Sample/TestFramework'] as $dir) {
            $fs->dumpFile("$this->root/app/code/Example/$dir/etc/queue_consumer.xml", '<config><consumer name="ignored" queue="ignored"/></config>');
        }
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()
            ->onlyMethods(['getMagentoRoot', 'getListOfPathsToModules', 'getDbSchemaPrimaryDefinition', 'getDisabledModules'])
            ->getMock();
        $magento->method('getDisabledModules')->willReturn(['Example_Disabled' => "$this->root/packages/Disabled"]);
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfPathsToModules')->willReturn([
            'app/code/Example/Test/' => 'Example_Test',
            'packages/Sample/' => 'Example_Sample',
            'packages/Second/' => 'Example_Second',
            'vendor/example/module/' => 'Example_Module',
        ]);
        $magento->method('getDbSchemaPrimaryDefinition')->willReturn(['vendor_table' => 'vendor/example/module/etc/db_schema.xml']);
        foreach (['listProjectFiles', 'prepareWebApiRestXmlData', 'prepareGraphQlSchemaData'] as $method) {
            (new ReflectionMethod(Magento2Instance::class, $method))->invoke($magento);
        }
        $this->assertNotContains("$this->root/vendor/example/alias/etc/db_schema.xml", $magento->getListOfXmlFiles());
        $a = 'app/code/Example/Sample/etc';
        $b = 'app/code/Example/Second/etc';
        $this->assertSame(['Query cart' => ["$a/schema.graphqls", "$b/schema.graphqls"]], $magento->getGraphQlRootFieldDefinitions());
        $this->assertSame(['GET /V1/cart' => ["$a/webapi.xml", "$b/webapi.xml"]], $magento->getWebApiRestRouteDefinitions());

        $command = $this->getMockBuilder(AuditCommand::class)->onlyMethods(['createMagentoInstance'])->getMock();
        $command->method('createMagentoInstance')->willReturn($magento);
        $tester = new CommandTester($command);
        foreach ([false, true] as $sort) {
            $this->assertSame(0, $tester->execute(['project' => $this->root, '--show-info' => true, '--sort-by-type' => $sort]));
            $report = $tester->getDisplay();
            $this->assertStringContainsString('WARN count: 5', $report);
            $this->assertStringContainsString('INFO count: 6', $report);
            $this->assertSame(2, substr_count($report, '(Query cart)'));
            $this->assertSame(2, substr_count($report, '(GET /V1/cart)'));
            $this->assertSame(2, substr_count($report, 'app/etc/db_schema.xml'));
            $this->assertLessThan(strrpos($report, 'vendor/example/module/'), strrpos($report, "$b/webapi.xml"));
        }
    }

    /**
     * A registered path takes priority over aliases even when it differs from the module name.
     *
     * @return void
     */
    public function testRegisteredDirectoryWinsOverEarlierAliases(): void
    {
        $fs = new Filesystem();
        $module = 'app/code/Example/Source';
        $fs->dumpFile("$this->root/$module/etc/module.xml", '<config><module name="Example_Sample"/></config>');
        $fs->mkdir("$this->root/vendor/example");
        symlink("$this->root/$module", "$this->root/vendor/example/sample");
        symlink("$this->root/$module", "$this->root/app/code/Example/Sample");
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getListOfPathsToModules')->willReturn(["$module/" => 'Example_Sample']);
        $magento->method('getListOfThemeCodesToPaths')->willReturn([]);
        $files = new InstalledFiles($this->root, null, $magento);
        $this->assertSame(["$module/etc/module.xml"], iterator_to_array($files->iteratePaths(), false));
    }

    /**
     * @return array<string, array{bool}>
     */
    public function installationLocations(): array
    {
        return ['local' => [false], 'linked' => [true]];
    }

    /**
     * @return array<string, array{bool, bool, string}>
     */
    public function themeRegistrations(): array
    {
        return [
            'local' => [false, false, 'app/design/adminhtml/Example'],
            'registered real path' => [true, false, 'app/design/adminhtml/Example'],
            'registered link' => [true, true, 'app/design/adminhtml/Example'],
            'vendor admin themes without an area in the path' => [false, false, 'vendor/example'],
        ];
    }

    /**
     * Module files can be overridden by any theme, but a parent theme only by its descendants.
     *
     * @dataProvider themeRegistrations
     * @param bool $linked
     * @param bool $registerLink
     * @param string $themeRoot
     * @return void
     */
    public function testThemeOverrides(bool $linked, bool $registerLink, string $themeRoot): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/vendor");
        $module = 'app/code/Example/Sample/view/adminhtml';
        $files = [
            'templates/item.phtml', 'web/js/item.js', 'web/js/shared.js',
            'email/item.html', 'web/template/item.html', 'layout/item.xml',
        ];
        foreach ($files as $file) {
            $fs->dumpFile("$this->root/$module/$file", 'module');
        }
        $themes = $paths = $dirs = [];
        foreach (['parent', 'child', 'sibling'] as $name) {
            $theme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode', 'getParentTheme'])->getMock();
            $theme->method('getCode')->willReturn("Example/$name");
            // Walk each chain once. The parent also appears in the child's chain.
            $theme->expects($this->exactly($name === 'parent' ? 2 : 1))
                ->method('getParentTheme')->willReturn($name === 'child' ? $themes['parent'] : null);
            $themes[$name] = $theme;
            // Registration uses Example/parent even though the directory is named base.
            $dir = $themeRoot . '/' . ($name === 'parent' ? 'base' : $name);
            $dirs[$name] = "$dir/";
            if ($linked) {
                $fs->mkdir(["$this->root/packages/$name", dirname("$this->root/$dir")]);
                symlink("$this->root/packages/$name", "$this->root/$dir");
            } else {
                $fs->mkdir("$this->root/$dir");
            }
            $paths["adminhtml/Example/$name"] = $registerLink ? "$this->root/$dir" : realpath("$this->root/$dir");
            $fs->dumpFile("$this->root/$dir/etc/view.xml", "<view>$name</view>");
            foreach ($files as $file) {
                if ($name === 'child' && $file === 'web/js/shared.js') {
                    // Only the file is linked. Its contents are distinct from the parent's script.
                    $fs->dumpFile("$this->root/packages/shared.js", 'shared');
                    symlink("$this->root/packages/shared.js", "$this->root/$dir/Example_Sample/$file");
                    continue;
                }
                $fs->dumpFile("$this->root/$dir/Example_Sample/$file", $name);
            }
        }
        if ($linked) {
            symlink("$this->root/packages/child", "$this->root/app/design/adminhtml/Example/alias");
            if (!$registerLink) {
                // Example/base is not the conventional link for Example/parent.
                $dirs['parent'] = 'packages/parent/';
            }
        }
        $fs->copy(BASE_DIR . '/dev/TestVendorModule/src/module/etc/csp_whitelist.xml', $paths['adminhtml/Example/parent'] . '/etc/csp_whitelist.xml');
        $fs->dumpFile("$this->root/app/design/adminhtml/Example/backup/Example_Sample/layout/item.xml", 'backup');
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()->onlyMethods([
            'getMagentoRoot', 'getListOfPathsToModules', 'getListOfThemeCodesToPaths',
            'getCustomThemes', 'getMinificationResolver',
        ])->getMock();
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfPathsToModules')->willReturn(['app/code/Example/Sample/' => 'Example_Sample']);
        $magento->method('getListOfThemeCodesToPaths')->willReturn($paths);
        $magento->method('getCustomThemes')->willReturnMap([['frontend', []], ['adminhtml', $themes]]);
        (new ReflectionMethod(Magento2Instance::class, 'collectThemeDirectories'))->invoke($magento, []);
        $resolver = $this->getMockBuilder(stdClass::class)->addMethods(['resolve'])->getMock();
        $resolver->method('resolve')->willReturnCallback(function ($type, $file, $area, $theme) use ($paths) {
            $folder = $type === 'template' ? 'templates' : 'web';
            return $paths["$area/" . $theme->getCode()] . "/Example_Sample/$folder/$file";
        });
        $magento->method('getMinificationResolver')->willReturn($resolver);
        (new ReflectionMethod(Magento2Instance::class, 'listProjectFiles'))->invoke($magento);
        $scanner = new InstalledFiles($this->root, null, $magento);
        $findings = $this->findings($magento, $scanner->iterateFiles());
        $this->assertArrayHasKey($dirs['parent'] . 'etc/csp_whitelist.xml', $findings['CSP added']);
        $overrides = $findings['Override (phtml/js/html)'];
        foreach ($files as $file) {
            $this->assertCount(3, $overrides["$module/$file"]['WARN'], $file);
            $this->assertSame(
                [realpath($paths['adminhtml/Example/child'] . "/Example_Sample/$file")],
                array_map('realpath', $overrides[$dirs['parent'] . "Example_Sample/$file"]['WARN'])
            );
        }
        $this->assertSame(
            [$this->root . '/' . $dirs['child'] . 'Example_Sample/layout/item.xml'],
            $overrides[$dirs['parent'] . 'Example_Sample/layout/item.xml']['WARN']
        );
        $this->assertSame(
            [$paths['adminhtml/Example/child'] . '/etc/view.xml'],
            $overrides[$dirs['parent'] . 'etc/view.xml']['WARN']
        );
        $this->assertSame(
            [$paths['adminhtml/Example/child'] . '/Example_Sample/web/js/shared.js'],
            $overrides[$dirs['parent'] . 'Example_Sample/web/js/shared.js']['WARN']
        );
        $this->assertCount(13, $overrides);
        if ($themeRoot === 'vendor/example') {
            foreach ($files as $file) {
                $path = $dirs['parent'] . "Example_Sample/$file";
                $fs->dumpFile("$this->root/original/$file", 'original');
                $entry = new Entry($this->root, $path, "original/$file");
                $this->assertSame(
                    ['Override (phtml/js/html)' => [$path => $overrides[$path]]],
                    $this->findings($magento, [$entry])
                );
            }
        }
    }

    /**
     * A Hyvä child overrides its vendor parent. A separate fallback theme can be compared
     * with both, but a resolver returning the module file is never a theme override.
     *
     * @testWith ["vendor/example/parent", ["Example/child"]]
     *           ["vendor/example/child", []]
     *           ["app/design/frontend/Example/fallback", ["Hyva/default", "Example/child"]]
     *           ["vendor/magento/module-sample/view/frontend", ["Example/fallback"], "Hyva/default"]
     *           ["vendor/magento/module-sample/view/frontend", ["Example/child", "Example/fallback"], "Hyva/default-csp"]
     * @param string $source
     * @param string[] $expected
     * @param string $parent
     * @return void
     */
    public function testHyvaThemeOverrides(string $source, array $expected, string $parent = 'Hyva/default'): void
    {
        $fs = new Filesystem();
        $file = 'Magento_Sample/templates/item.phtml';
        $fallback = 'app/design/frontend/Example/fallback';
        $module = "$this->root/vendor/magento/module-sample/view/frontend/templates/item.phtml";
        $themes = $paths = $files = [];
        foreach (['parent' => 'Hyva/default', 'other' => 'Hyva/default-csp', 'child' => 'Example/child'] as $name => $code) {
            $theme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode', 'getParentTheme'])->getMock();
            $theme->method('getCode')->willReturn($code);
            $theme->method('getParentTheme')->willReturn($name === 'child' ? $themes[$parent] : null);
            $themes[$code] = $theme;
            $paths["frontend/$code"] = "$this->root/vendor/example/$name";
            $files[$code] = $name === 'other' ? $module : "$this->root/vendor/example/$name/$file";
            $fs->dumpFile($files[$code], $name);
        }
        $fallbackTheme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode', 'getParentTheme'])->getMock();
        $fallbackTheme->method('getCode')->willReturn('Example/fallback');
        $themes['Example/fallback'] = $fallbackTheme;
        $paths['frontend/Example/fallback'] = "$this->root/$fallback";
        $files['Example/fallback'] = "$this->root/$fallback/$file";
        $fs->dumpFile($files['Example/fallback'], 'fallback');
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()->onlyMethods([
            'getMagentoRoot', 'getListOfThemeCodesToPaths', 'getCustomThemes', 'getMinificationResolver',
            'getListOfPathsToModules',
        ])->getMock();
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfPathsToModules')->willReturn(['vendor/magento/module-sample/' => 'Magento_Sample']);
        $magento->method('getListOfThemeCodesToPaths')->willReturn($paths);
        $magento->method('getCustomThemes')->willReturnMap([['frontend', $themes], ['adminhtml', []]]);
        (new ReflectionMethod(Magento2Instance::class, 'collectThemeDirectories'))->invoke($magento, ['frontend/Example/fallback']);
        $resolver = $this->getMockBuilder(stdClass::class)->addMethods(['resolve'])->getMock();
        $resolver->method('resolve')->willReturnCallback(function ($type, $name, $area, $theme) use ($files) {
            return $files[$theme->getCode()];
        });
        $magento->method('getMinificationResolver')->willReturn($resolver);

        $path = str_starts_with($source, 'vendor/magento/') ? "$source/templates/item.phtml" : "$source/$file";
        $fs->dumpFile("$this->root/original/$file", 'original');
        $warnings = [];
        foreach ($expected as $code) {
            $warnings['Override (phtml/js/html)'][$path]['WARN'][] = $files[$code];
        }
        foreach (['', "original/$file"] as $original) {
            $this->assertSame($warnings, $this->findings($magento, [new Entry($this->root, $path, $original)]));
        }
    }

    /**
     * @testWith ["templates/item.phtml"]
     *           ["web/js/item.js"]
     * @param string $file
     * @return void
     */
    public function testInstalledBaseOverridesInBothAreas(string $file): void
    {
        $fs = new Filesystem();
        $magento = $this->registeredModule('vendor/example/module/');
        $path = "vendor/example/module/view/base/$file";
        $fs->dumpFile("$this->root/$path", 'installed');
        $fs->dumpFile("$this->root/original/$file", 'original');
        $overrides = [];
        foreach (['frontend', 'adminhtml'] as $area) {
            $overrides[$area] = "$this->root/app/design/$area/Example/theme/Ampersand_TestVendor/$file";
            $fs->dumpFile($overrides[$area], $area);
        }
        $theme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode'])->getMock();
        $magento->method('getCustomThemes')->willReturn([$theme]);
        $resolver = $this->getMockBuilder(stdClass::class)->addMethods(['resolve'])->getMock();
        $resolver->method('resolve')->willReturnCallback(function ($type, $name, $area) use ($overrides) {
            return $overrides[$area];
        });
        $magento->method('getMinificationResolver')->willReturn($resolver);
        foreach (['', "original/$file"] as $original) {
            $findings = $this->findings($magento, [new Entry($this->root, $path, $original)]);
            $this->assertSame(array_values($overrides), $findings['Override (phtml/js/html)'][$path]['WARN']);
        }

        // The admin theme now overrides the module's adminhtml file instead of its base file.
        $fs->dumpFile("$this->root/vendor/example/module/view/adminhtml/$file", 'admin source');
        $findings = $this->findings($magento, [new Entry($this->root, $path, '')]);
        $this->assertSame([$overrides['frontend']], $findings['Override (phtml/js/html)'][$path]['WARN']);
    }

    /**
     * @return void
     */
    public function testChildViewXmlLinkedToParentIsNotAnOverride(): void
    {
        $fs = new Filesystem();
        $source = 'app/design/frontend/Example/parent/etc/view.xml';
        $child = "$this->root/app/design/frontend/Example/child";
        $fs->dumpFile("$this->root/$source", '<view/>');
        $fs->mkdir("$child/etc");
        symlink("$this->root/$source", "$child/etc/view.xml");
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getChildThemeDirectories')->willReturn(['frontend/Example/child' => $child]);
        $warnings = $infos = $ignored = [];
        $entry = new Entry($this->root, $source, '');
        $check = new ThemeViewXml($magento, $entry, $source, $warnings, $infos, $ignored);
        $check->check();
        $this->assertSame([], $warnings);
    }

    /**
     * Local theme roots cover all module subdirectories. Hyva still needs the fallback paths.
     *
     * @dataProvider installationLocations
     * @param bool $linked
     * @return void
     */
    public function testLocalThemeDirectoryIndex(bool $linked): void
    {
        $dir = 'app/design/frontend/Example/theme/';
        $registered = $linked ? 'packages/parent/' : $dir;
        $fs = new Filesystem();
        $fs->mkdir(["$this->root/vendor", "$this->root/$registered", "$this->root/app/design/frontend/Example"]);
        if ($linked) {
            symlink("$this->root/$registered", rtrim("$this->root/$dir", '/'));
        }
        $theme = $this->getMockBuilder(stdClass::class)->addMethods(['getCode', 'getParentTheme'])->getMock();
        $theme->method('getCode')->willReturn('Example/theme');
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()
            ->onlyMethods(['getMagentoRoot', 'getListOfThemeCodesToPaths', 'getListOfPathsToModules', 'getCustomThemes'])->getMock();
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfThemeCodesToPaths')->willReturn(['frontend/Example/theme' => "$this->root/$registered"]);
        $magento->expects($this->never())->method('getListOfPathsToModules');
        $magento->method('getCustomThemes')->willReturnMap([['frontend', [$theme]], ['adminhtml', []]]);

        (new ReflectionMethod(Magento2Instance::class, 'collectThemeDirectories'))->invoke($magento, null);
        $this->assertSame([$registered], array_values($magento->getListOfThemeDirectories()));
        $fallbacks = $magento->getListOfHyvaThemeFallbackDirectories();
        $this->assertSame([$registered], array_values($fallbacks));
        foreach (['templates/item.phtml', 'Example_Sample/templates/item.phtml'] as $name) {
            $file = $dir . $name;
            $fs->dumpFile("$this->root/$file", 'item');
            $this->assertTrue((new Entry($this->root, $file, ''))->isInDirectories($fallbacks));
        }
        $this->assertFalse((new Entry($this->root, 'lib/web/item.js', ''))->isInDirectories($fallbacks));
    }

    /**
     * Only an explicit replacement is redundant. A link to the source or an extension is not.
     *
     * @return void
     */
    public function testThemeLinksToSourceAreNotOverrides(): void
    {
        $fs = new Filesystem();
        $source = 'vendor/example/sample/view/frontend/layout/item.xml';
        $linked = "$this->root/app/design/frontend/Example/linked/Example_Sample/layout/override/base/item.xml";
        $copy = "$this->root/app/design/frontend/Example/copy/Example_Sample/layout/override/base/item.xml";
        $extension = "$this->root/app/design/frontend/Example/extension/Example_Sample/layout/item.xml";
        $fs->dumpFile("$this->root/$source", '<page/>');
        $fs->mkdir(dirname($linked));
        symlink("$this->root/$source", $linked);
        $fs->copy("$this->root/$source", $copy);
        $fs->copy("$this->root/$source", $extension);
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getListOfPathsToModules')->willReturn(['vendor/example/sample/' => 'Example_Sample']);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getListOfXmlFiles')->willReturn([$linked, $copy, $extension]);
        $this->assertSame([
            'Redundant Override' => [$source => ['WARN' => [$copy]]],
        ], $this->findings($magento, [new Entry($this->root, $source, '')]));
    }

    /**
     * A theme override names the ancestor whose layout it replaces.
     *
     * @return void
     */
    public function testRedundantLayoutMustTargetTheSourceTheme(): void
    {
        $source = 'vendor/example/parent/Example_Sample/page_layout/item.xml';
        $dir = "$this->root/app/design/frontend/Example/child/Example_Sample/page_layout";
        $copy = "$dir/override/theme/Example/parent/item.xml";
        $files = [$copy, "$dir/item.xml", "$dir/override/base/item.xml", "$dir/override/theme/Example/other/item.xml"];
        $fs = new Filesystem();
        $fs->dumpFile("$this->root/$source", '<layout/>');
        foreach ($files as $file) {
            $fs->copy("$this->root/$source", $file);
        }
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getListOfPathsToModules')->willReturn([]);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn(['vendor/example/parent/']);
        $magento->method('getThemeId')->willReturn('frontend/Example/parent');
        $magento->method('getListOfXmlFiles')->willReturn($files);
        $this->assertSame([
            'Redundant Override' => [$source => ['WARN' => [$copy]]],
        ], $this->findings($magento, [new Entry($this->root, $source, '')]));
    }

    /**
     * A local component can mask an included field from another local module.
     * The linked module must never be reported as overriding its own component.
     *
     * @testWith ["app/code/Example/Sample", "app/code/Example/Sample"]
     *           ["packages/test", "app/code/Example/Sample"]
     *           ["packages/test", "packages/test"]
     */
    public function testLocalHyvaInclude(string $registered, string $directory): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/vendor");
        $source = "$directory/etc/hyva_cms/fields.json";
        $other = 'app/code/Example/Other/etc/hyva_cms/components.json';
        if ($registered !== $directory) {
            $fs->mkdir(["$this->root/$registered", dirname("$this->root/$directory")]);
            symlink("$this->root/$registered", "$this->root/$directory");
        }
        $components = "$directory/etc/hyva_cms/components.json";
        $fs->dumpFile("$this->root/$components", '{"banner":{"label":"Banner"}}');
        $fs->dumpFile("$this->root/$source", '{"title":{"type":"text"}}');
        $fs->dumpFile("$this->root/$other", '{"banner":{"label":"Other"},"card":{"content":{"includes":"Example_Sample::etc/hyva_cms/fields.json","title":{"type":"text"}}}}');
        $magento = $this->getMockBuilder(Magento2Instance::class)->disableOriginalConstructor()
            ->onlyMethods(['getMagentoRoot', 'getListOfPathsToModules'])->getMock();
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $modules = ["$registered/" => 'Example_Sample', 'app/code/Example/Other/' => 'Example_Other'];
        $magento->method('getListOfPathsToModules')->willReturn($modules);
        $paths = (new ReflectionMethod(Magento2Instance::class, 'listProjectFiles'))->invoke($magento);
        (new ReflectionMethod(Magento2Instance::class, 'prepareHyvaCmsData'))->invoke($magento, $paths);
        $this->assertSame($source, $magento->getHyvaCmsIncludePaths()['Example_Sample::etc/hyva_cms/fields.json']);
        $this->assertArrayHasKey($source, $magento->getHyvaCmsFragments());
        $scanner = new InstalledFiles($this->root, null, $magento);
        $findings = $this->findings($magento, $scanner->iterateFiles());
        $this->assertEquals([
            'Hyva CMS added' => [
                $components => ['WARN' => ["$other (banner)" => "$other (banner)"]],
                $other => ['WARN' => ["$components (banner)" => "$components (banner)"]],
            ],
            'Hyva CMS Include added' => [$source => ['WARN' => ["$other (card)" => "$other (card)"]]],
        ], $findings);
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
     * Only the disabled module shares the enabled module's route. The third module has no config entry.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @return void
     */
    public function testIncludeDisabledModules(): void
    {
        $fs = new Filesystem();
        $resources = BASE_DIR . '/dev/phpunit/unit/resources';
        $fs->copy("$resources/disabled-modules/bootstrap.php", "$this->root/app/bootstrap.php");
        $routes = "$resources/checks/WebApiRestXml/vendor";
        foreach (['enabled', 'disabled'] as $module) {
            $fs->copy("$routes/magento/module-added/etc/webapi.xml", "$this->root/vendor/example/$module/etc/webapi.xml");
        }
        $fs->copy("$routes/example/module-third-party-added/etc/webapi.xml", "$this->root/vendor/example/unlisted/etc/webapi.xml");
        $fs->mkdir("$this->root/empty");
        $diff = new Process(['diff', '-urN', 'empty', 'vendor'], $this->root);
        $this->assertSame(1, $diff->run(), $diff->getErrorOutput());
        file_put_contents("$this->root/vendor.patch", $diff->getOutput());
        foreach ([new AnalyseCommand(), new AuditCommand()] as $command) {
            $tester = new CommandTester($command);
            $input = ['project' => $this->root, '--show-info' => true];
            $this->assertSame(0, $tester->execute($input));
            $this->assertStringContainsString('vendor/example/enabled/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringContainsString('vendor/example/unlisted/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringNotContainsString('vendor/example/disabled/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringContainsString('WARN count: 0', $tester->getDisplay());

            $this->assertSame(0, $tester->execute($input + ['--include-disabled-modules' => true]));
            $this->assertStringContainsString('vendor/example/enabled/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringContainsString('vendor/example/unlisted/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringContainsString('vendor/example/disabled/etc/webapi.xml', $tester->getDisplay());
            $this->assertStringContainsString('WARN count: 2', $tester->getDisplay());
        }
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
        $magento->method('getListOfThemeCodesToPaths')->willReturn([]);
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
        $magento->method('getListOfThemeCodesToPaths')->willReturn([]);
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
        mkdir($this->root . '/vendor/example/module', 0700, true);
        $magento = $this->registeredModule('vendor/example/module/');
        symlink('missing', $this->root . '/vendor/example/ignored-broken-link');
        file_put_contents($this->root . '/vendor/example/module/example.custom', 'declaration');
        file_put_contents($this->root . '/vendor/example/module/no-extension', 'another declaration');
        touch($this->root . '/vendor/example/module/empty.xml');
        symlink('missing', $this->root . '/vendor/example/module/z-broken');

        $entries = $this->scanner($magento)->iterateFiles();
        $this->assertSame('vendor/example/module/example.custom', $entries->current()->getPath());
        $this->assertSame([], $this->messages);
        $this->assertSame(['vendor/example/module/example.custom', 'vendor/example/module/no-extension'], array_map(function ($entry) {
            return $entry->getPath();
        }, iterator_to_array($entries)));
        $this->assertCount(1, $this->messages);
    }

    /**
     * Composer 1 lists packages directly. Unregistered package siblings must stay out of the index.
     *
     * @testWith ["packages/bundle"]
     *           ["lib/local/bundle"]
     */
    public function testComposerOneLinkKeepsThePatchPathInTheRouteIndex(string $package): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/vendor/example");
        $fs->dumpFile("$this->root/vendor/composer/installed.json", '[{"name":"example/bundle"}]');
        $route = '<routes><route url="/V1/item" method="GET"/></routes>';
        $fs->dumpFile("$this->root/$package/module/etc/webapi.xml", $route);
        $fs->dumpFile("$this->root/$package/sample/etc/webapi.xml", $route);
        symlink("../../$package", "$this->root/vendor/example/bundle");
        $magento = $this->registeredModule("$package/module/");
        (new ReflectionMethod(Magento2Instance::class, 'listProjectFiles'))->invoke($magento);
        (new ReflectionMethod(Magento2Instance::class, 'prepareWebApiRestXmlData'))->invoke($magento);
        $file = 'vendor/example/bundle/module/etc/webapi.xml';
        $entry = new Entry($this->root, $file, 'vendor_orig/example/bundle/module/etc/webapi.xml');
        $this->assertSame([
            'REST WebAPI added' => [$file => ['INFO' => ['GET /V1/item' => 'GET /V1/item']]],
        ], $this->findings($magento, [$entry]));
        $this->assertSame(['GET /V1/item' => [$file]], $magento->getWebApiRestRouteDefinitions());
    }

    /** Register the real directory as Magento does when Composer links a local package. */
    private function linkedModule(): Magento2Instance
    {
        $fs = new Filesystem();
        $fs->mkdir(["$this->root/vendor/example", "$this->root/packages/bundle/module"]);
        $fs->dumpFile("$this->root/vendor/composer/installed.json", '{"packages":[{"name":"example/bundle"}]}');
        symlink('../../packages/bundle', "$this->root/vendor/example/bundle");
        return $this->registeredModule('packages/bundle/module/');
    }

    /** @return array<string, array{string}> */
    public function nestedModulePackages(): array
    {
        return [
            'local' => ['app/code/Ampersand/TestVendor'],
            'registered outside app without an alias' => ['packages/example'],
        ];
    }

    /** @dataProvider nestedModulePackages */
    public function testNestedModuleRegistrationScansOnlyTheRegisteredSubtree(string $package): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/vendor");
        $module = "$package/src/module";
        $fs->dumpFile("$this->root/$package/registration.php", '<?php');
        $fs->dumpFile("$this->root/$package/src/sample/etc/webapi.xml", '<routes/>');
        $fs->dumpFile("$this->root/$module/etc/webapi.xml", '<routes/>');

        $files = new InstalledFiles($this->root, null, $this->registeredModule("$module/"));
        $this->assertSame(["$module/etc/webapi.xml"], iterator_to_array($files->iteratePaths(), false));
        $this->assertSame(["$module/" => 'Ampersand_TestVendor'], $files->getModulePaths());
    }

    public function testRegisteredLocalLibraryReportsPreferencesOnceWithoutBecomingAModule(): void
    {
        $fs = new Filesystem();
        $fs->mkdir("$this->root/vendor/example");
        $library = 'lib/internal/Ampersand/TestVendor';
        $file = "$library/Model/SomeClass.php";
        $source = BASE_DIR . '/dev/TestVendorModule/src/module/Model/SomeClass.php';
        $fs->copy($source, "$this->root/$file");
        $fs->copy($source, "$this->root/lib/internal/Ampersand/Backup/Model/SomeClass.php");
        symlink("$this->root/$library", "$this->root/vendor/example/alias");
        require_once $source;
        require_once BASE_DIR . '/dev/TestModule/app/code/Ampersand/Test/Model/ThirdPartyClass.php';

        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getMagentoRoot')->willReturn($this->root);
        $magento->method('getListOfPathsToModules')->willReturn([]);
        $magento->method('getListOfThemeCodesToPaths')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getListOfPathsToLibrarys')->willReturn(["$library/" => 'ampersand/test-vendor']);
        $magento->method('getAreaConfig')->willReturn([]);
        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference'])->getMock();
        $preference = \Ampersand\Test\Model\ThirdPartyClass::class;
        $config->expects($this->once())->method('getPreference')
            ->with(\Ampersand\TestVendor\Model\SomeClass::class)->willReturn($preference);
        $magento->method('getConfig')->willReturn($config);

        $files = new InstalledFiles($this->root, null, $magento);
        $this->assertSame(
            ['Preference' => [$file => ['WARN' => [$preference]]]],
            $this->findings($magento, $files->iterateFiles())
        );
        $this->assertSame([], $files->getModulePaths());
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
            $fs->copy(BASE_DIR . '/dev/TestVendorModule/src/module/' . $file, $this->root . '/packages/bundle/module/' . $file);
            require_once $this->root . '/packages/bundle/module/' . $file;
        }
        $config = $this->getMockBuilder(stdClass::class)->addMethods(['getPreference'])->getMock();
        $config->expects($this->exactly(2))->method('getPreference')->willReturn(\Ampersand\TestVendor\Model\Example::class);
        $magento->method('getConfig')->willReturn($config);
        $this->assertSame([], $this->findings($magento, $this->scanner($magento)->iterateFiles()));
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
        $this->assertSame([], $this->findings($magento, $this->scanner($magento)->iterateFiles()));
    }

    /** A theme falling back to the module is different from a theme containing an identical copy. */
    public function testLinkedTemplateOnlyReportsTheThemeCopy(): void
    {
        $magento = $this->linkedModule();
        $file = 'view/frontend/templates/example.phtml';
        $source = $this->root . '/packages/bundle/module/' . $file;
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
            'Redundant Override' => ['vendor/example/bundle/module/' . $file => ['WARN' => [$copy]]],
        ], $this->findings($magento, $this->scanner($magento)->iterateFiles()));
    }

    /** Magento registers the real module directory, but both reports should keep the vendor path. */
    public function testLinkedModuleWithBrokenExternalAndCyclicPaths(): void
    {
        $magento = $this->linkedModule();
        mkdir($this->root . '/packages/bundle/module/etc');
        symlink('.', $this->root . '/packages/bundle/module/cycle');
        symlink('missing', $this->root . '/packages/bundle/module/broken');
        symlink('../../..', $this->root . '/packages/bundle/module/project');
        symlink('../../../..', $this->root . '/packages/bundle/module/external');
        $file = 'vendor/example/bundle/module/etc/queue_consumer.xml';
        file_put_contents($this->root . '/' . $file, '<config><consumer name="new" queue="new"/></config>');
        mkdir($this->root . '/vendor_orig/example/bundle/module/etc', 0700, true);
        file_put_contents($this->root . '/vendor_orig/example/bundle/module/etc/queue_consumer.xml', '<config><consumer name="old" queue="old"/></config>');
        $entries = iterator_to_array($this->scanner($magento)->iterateFiles(), false);
        $this->assertCount(1, $entries);
        $this->assertSame($file, $entries[0]->getPath());
        $this->assertTrue($entries[0]->fileWasAdded());
        $this->assertFalse($entries[0]->fileWasModified());
        $this->assertFalse($entries[0]->fileWasRemoved());

        $resolver = new GetAppCodePathFromVendorPath($magento);
        $this->assertSame('app/code/Ampersand/TestVendor/etc/queue_consumer.xml', $resolver->getAppCodePathFromVendorPath($entries[0]));

        $added = ['Queue consumer added' => [$file => ['INFO' => ['new' => 'new']]]];
        $this->assertSame($added, $this->findings($magento, $entries));
        $upgrade = new Entry($this->root, $file, 'vendor_orig/example/bundle/module/etc/queue_consumer.xml');
        $this->assertSame($added + [
            'Queue consumer removed' => [$file => ['INFO' => ['old' => 'old']]],
        ], $this->findings($magento, [$upgrade]));
        $this->assertSame([
            'Audit skipped vendor/example/bundle/module/broken (missing or unreadable).',
            'Audit skipped vendor/example/bundle/module/cycle (directory symlink cycle).',
            'Audit skipped vendor/example/bundle/module/external (outside the project).',
            'Audit skipped vendor/example/bundle/module/project (directory symlink cycle).',
        ], $this->messages);
    }

    public function testExternalVendorDirectoryFailsInsteadOfReturningAnEmptyScan(): void
    {
        $project = "$this->root/project";
        mkdir($project);
        mkdir("$this->root/project-shared");
        symlink('../project-shared', "$project/vendor");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot scan vendor/: outside the project.');
        $files = new InstalledFiles($project, null, $this->registeredModule('missing/'));
        iterator_to_array($files->iteratePaths());
    }

    public function testVendorLinkInsideProjectStillScansRegisteredModules(): void
    {
        $fs = new Filesystem();
        $fs->dumpFile("$this->root/dependencies/example/module/etc/module.xml", '<config/>');
        symlink('dependencies', "$this->root/vendor");
        $files = $this->scanner($this->registeredModule('vendor/example/module/'));
        $this->assertSame(['vendor/example/module/etc/module.xml'], iterator_to_array($files->iteratePaths(), false));
    }

    /** A missing required root must not look like a clean audit. */
    public function testMissingVendorFails(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot scan vendor/');
        iterator_to_array($this->scanner($this->registeredModule('missing/'))->iterateFiles());
    }
}
