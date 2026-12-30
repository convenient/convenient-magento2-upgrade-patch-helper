<?php

use Ampersand\PatchHelper\Checks\ClassPreferencePhp;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;
use Magento\Framework\View\Design\FileResolution\Fallback\Resolver\Minification;
use Magento\Theme\Model\Theme;

class RemovedModuleTest extends \PHPUnit\Framework\TestCase
{
    private const ROOT = BASE_DIR . '/dev/phpunit/unit/resources/removed-modules';
    private const MODULE = 'example/bundle/src/removed/';

    /** @var Magento2Instance|\PHPUnit\Framework\MockObject\MockObject */
    private $magento;

    /** @var GetAppCodePathFromVendorPath */
    private $pathResolver;

    protected function setUp(): void
    {
        $this->magento = $this->createMock(Magento2Instance::class);
        $this->magento->method('getMagentoRoot')->willReturn(self::ROOT);
        $this->magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $this->magento->method('getListOfThemeDirectories')->willReturn([]);
        $this->magento->method('getListOfThemeCodesToPaths')->willReturn([]);
        $this->pathResolver = new GetAppCodePathFromVendorPath($this->magento);
    }

    public function testRemovedClassUsesTheEnclosingModuleAndNotItsDependency(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->assertSame('app/code/Example/Removed/Model/Target.php', $this->resolve(self::MODULE . 'Model/Target.php'));
        $this->assertSame('', $this->resolve('example/bundle/src/broken/etc/module.xml'));
        $this->assertSame('', $this->resolve('example/other/Model/Target.php'));
    }

    /**
     * An original module.xml must not bring back an explicitly disabled module.
     *
     * @return void
     */
    public function testDisabledModuleIsNotRecoveredFromOriginalFiles(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->magento->method('getDisabledModules')->willReturn(['Example_Removed' => null]);
        $this->assertSame('', $this->resolve(self::MODULE . 'Model/Target.php'));
    }

    public function testInstalledModuleTakesPrecedence(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([
            'vendor/' . self::MODULE => 'Example_Installed',
        ]);
        $this->assertSame('app/code/Example/Installed/Model/Target.php', $this->resolve(self::MODULE . 'Model/Target.php'));
    }

    private function resolve(string $path): string
    {
        $entry = new Entry(self::ROOT, 'vendor/' . $path, 'backups/before-upgrade/' . $path);
        return $this->pathResolver->getAppCodePathFromVendorPath($entry);
    }

    /** Run the same path resolution and check selection as analyse on the missing module. */
    private function validateRemovedFile(string $file): PatchOverrideValidator
    {
        $path = self::MODULE . $file;
        $entry = new Entry(self::ROOT, 'vendor/' . $path, 'backups/before-upgrade/' . $path);
        $appPath = $this->pathResolver->getAppCodePathFromVendorPath($entry);
        $validator = new PatchOverrideValidator($this->magento, $entry, $appPath, []);
        $this->assertTrue($validator->canValidate(), $file);
        $validator->validate();
        $this->assertSame([], $entry->getDiagnostics());
        return $validator;
    }

    /** A removed declaration needs no surviving override to appear in --show-info. */
    public function testRemovedDeclarations(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->magento->method('getDbSchemaPrimaryDefinition')->willReturn([]);
        $this->magento->method('getWebApiRestRouteDefinitions')->willReturn([]);
        $this->magento->method('getGraphQlRootFieldDefinitions')->willReturn([]);
        $files = [
            'queue_consumer.xml' => ['Queue consumer removed' => 'removed.consumer'],
            'indexer.xml' => ['Indexer removed' => 'removed_index'],
            'adminhtml/system.xml' => ['System config removed' => 'example/removed/enabled'],
            'csp_whitelist.xml' => ['CSP removed' => 'script-src/example'],
            'db_schema.xml' => ['DB schema removed' => 'example_removed'],
            'webapi.xml' => ['REST WebAPI removed' => 'GET /V1/example/removed'],
            'schema.graphqls' => [
                'GraphQL Query removed' => 'Query example',
                'GraphQL Mutation removed' => 'Mutation removeExample',
                'GraphQL Type Field removed' => 'Type Product.example',
            ],
        ];
        foreach ($files as $file => $expected) {
            $validator = $this->validateRemovedFile('etc/' . $file);
            $this->assertSame([], $validator->getWarnings());
            $this->assertEquals(array_map(function ($value) {
                return [$value];
            }, $expected), array_map('array_values', $validator->getInfos()));
        }
    }

    /** A whole-file parse failure produces one diagnostic and does not prevent the next check. */
    public function testMalformedSchemaFollowedByValidConsumer(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $path = self::MODULE . 'invalid/etc/db_schema.xml';
        $entry = new Entry(self::ROOT, 'vendor/' . $path, 'backups/before-upgrade/' . $path);
        $validator = new PatchOverrideValidator($this->magento, $entry, $this->resolve($path), []);
        $validator->validate();
        $this->assertCount(1, $entry->getDiagnostics());
        $this->assertStringStartsWith(
            "vendor/$path: db_schema.xml not parseable: backups/before-upgrade/$path: line ",
            $entry->getDiagnostics()[0]
        );
        $this->assertSame([], $validator->getInfos());
        $consumer = $this->validateRemovedFile('etc/queue_consumer.xml');
        $this->assertSame(['removed.consumer'], array_values($consumer->getInfos()['Queue consumer removed']));
    }

    /** Only matching theme files should trigger layout, email and web template warnings. */
    public function testRemovedLayoutAndHtmlOverrides(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $theme = 'app/design/frontend/Example/theme/Example_Removed/';
        $localised = $theme . 'web/i18n/fr_FR/template/example.html';
        $this->magento->method('getListOfXmlFiles')->willReturn([$theme . 'layout/example.xml']);
        $this->magento->method('getListOfHtmlFiles')->willReturn([
            $theme . 'email/example.html', $theme . 'web/template/example.html', $localised,
        ]);
        foreach (['layout/example.xml', 'email/example.html', 'web/template/example.html'] as $file) {
            $validator = $this->validateRemovedFile('view/frontend/' . $file);
            $expected = [$theme . $file];
            if ($file === 'web/template/example.html') {
                $expected[] = $localised;
            }
            $this->assertSame(['Override (phtml/js/html)' => $expected], $validator->getWarnings());
        }
    }

    /** Register a global plugin without a preference for the removed target. */
    private function declarePlugin(string $target, string $plugin, array $areas = []): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->magento->method('getAreaConfig')->willReturn([
            'global' => [$target => ['plugins' => ['example' => ['instance' => $plugin]]]],
        ] + $areas);
        $config = $this->getMockBuilder(\Magento\Framework\ObjectManager\ConfigInterface::class)
            ->setMethods(['getPreference', 'getVirtualTypes'])->getMock();
        $config->method('getPreference')->willReturnArgument(0);
        $this->magento->method('getConfig')->willReturn($config);
    }

    public function testRemovedAdminActionRespectsAreaAndNamedDisable(): void
    {
        require_once BASE_DIR . '/dev/phpunit/unit/resources/checks/ClassPluginPhp/Actions.php';
        $target = 'Example\Removed\Controller\Adminhtml\Order\Index';
        $this->declarePlugin($target, 'Acme\Checkout\Plugin\Shared', [
            'frontend' => [$target => ['plugins' => [
                'storefront' => ['instance' => 'Acme\Checkout\Plugin\Storefront'],
            ]]],
            'adminhtml' => [$target => ['plugins' => [
                'example' => ['disabled' => true],
                'admin' => ['instance' => 'Acme\Checkout\Plugin\Admin'],
            ]]],
        ]);
        $validator = $this->validateRemovedFile('Controller/Adminhtml/Order/Index.php');
        $this->assertSame(['Plugin Disabled' => [
            'Acme\Checkout\Plugin\Admin::afterExecute',
        ]], $validator->getWarnings());
    }

    public function testRemovingAnImplementationDoesNotDisableTheInterfacePlugin(): void
    {
        require_once BASE_DIR . '/dev/phpunit/unit/resources/checks/ClassPluginPhp/Plugins.php';
        $plugin = 'Some_Plugin_Class_On_Created_Target';
        $this->declarePlugin('Example\Api\Contract', $plugin);
        $validator = $this->validateRemovedFile('Model/InheritedTarget.php');
        $this->assertSame([], $validator->getWarnings());
        $this->assertSame([], $validator->getInfos());
    }

    /** A direct plugin on a removed child still intercepts the original parent's public method. */
    public function testRemovedChildInheritsTheInterceptedMethod(): void
    {
        require_once BASE_DIR . '/dev/TestModule/app/code/Ampersand/Test/Plugin/RemovedTarget.php';
        $plugin = 'Ampersand\Test\Plugin\RemovedTarget';
        $this->declarePlugin('Example\Removed\Model\ChildTarget', $plugin);
        $validator = $this->validateRemovedFile('Model/ChildTarget.php');
        $this->assertSame(['Plugin Disabled' => ["$plugin::beforeExecute"]], $validator->getWarnings());
    }

    /** Both branches of a deleted interface supply methods, even with a missing sibling. */
    public function testRemovedInterfaceInheritsMethodsFromAllParents(): void
    {
        $hooks = ['beforeFindOneByData', 'beforeReplace', 'beforeDeleteByData', 'afterCount'];
        $plugin = get_class($this->getMockBuilder(\stdClass::class)
            ->addMethods(array_merge($hooks, ['beforeMissingMethod']))->getMock());
        $this->declarePlugin('Example\Removed\Model\StorageInterface', $plugin);
        $validator = $this->validateRemovedFile('Model/StorageInterface.php');
        $this->assertSame(['Plugin Disabled' => [
            "$plugin::beforeFindOneByData", "$plugin::beforeReplace",
            "$plugin::beforeDeleteByData", "$plugin::afterCount",
        ]], $validator->getWarnings());
    }

    /** @return array<string, array{bool}> */
    public function removedFragmentCases(): array
    {
        return ['missing module' => [false], 'missing fragment in installed module' => [true]];
    }

    /** @dataProvider removedFragmentCases */
    public function testSurvivingComponentReferencesMissingFragment(bool $installed): void
    {
        $root = 'vendor/' . self::MODULE;
        $this->magento->method('getListOfPathsToModules')->willReturn($installed ? [$root => 'Example_Removed'] : []);
        $file = 'app/code/Other/Theme/etc/hyva_cms/components.json';
        $include = 'Example_Removed::etc/hyva_cms/fields.json';
        $other = 'Other_Module::etc/hyva_cms/fields.json';
        $this->magento->method('getHyvaCmsIncludePaths')->willReturn([
            $include => $installed ? $root . 'etc/hyva_cms/fields.json' : '', $other => '',
        ]);
        $this->magento->method('getHyvaCmsComponentDefinitions')->willReturn([[
            'file' => $file,
            'definitions' => [
                'example' => ['content' => ['includes' => $include]],
                'unrelated' => ['content' => ['includes' => $other]],
            ],
        ]]);
        $value = "$file (example)";
        $fragment = $this->validateRemovedFile('etc/hyva_cms/fields.json');
        $this->assertSame(['Hyva CMS Include removed' => [$value => $value]], $fragment->getWarnings());
        $components = $this->validateRemovedFile('etc/hyva_cms/components.json');
        $this->assertSame(['Hyva CMS removed' => [$value => $value]], $components->getWarnings());
    }

    public function testPreferenceWithMissingParentRespectsVendorNamespaces(): void
    {
        $preference = 'Ampersand\Test\Model\Directpost';
        $load = static function ($class) use ($preference) {
            if ($class === $preference) {
                require BASE_DIR . '/dev/TestModule/app/code/Ampersand/Test/Model/Directpost.php';
            }
        };
        $this->magento->method('getAreaConfig')->willReturn([]);
        $config = $this->getMockBuilder(\Magento\Framework\ObjectManager\ConfigInterface::class)
            ->setMethods(['getPreference'])->getMock();
        $config->method('getPreference')->willReturn($preference);
        $this->magento->method('getConfig')->willReturn($config);
        $file = 'app/code/Magento/Authorizenet/Model/Directpost.php';
        $entry = new Entry(self::ROOT, 'vendor/magento/module-authorizenet/Model/Directpost.php', '');
        spl_autoload_register($load);
        try {
            $warnings = $infos = $ignored = [];
            (new ClassPreferencePhp($this->magento, $entry, $file, $warnings, $infos, $ignored, ['Other']))->check();
            $this->assertSame([], $warnings);
            (new ClassPreferencePhp($this->magento, $entry, $file, $warnings, $infos, $ignored, ['Ampersand']))->check();
            $this->assertSame(['Preference Removed' => [$preference]], $warnings);
        } finally {
            spl_autoload_unregister($load);
        }
    }

    public function testUnresolvedPreferenceDoesNotHideOtherPreferencesOrPlugins(): void
    {
        require_once BASE_DIR . '/dev/TestModule/app/code/Ampersand/Test/Model/RemovedTarget.php';
        require_once BASE_DIR . '/dev/TestModule/app/code/Ampersand/Test/Plugin/RemovedTarget.php';
        $target = 'Example\Removed\Model\Target';
        $preference = 'Ampersand\Test\Model\RemovedTarget';
        $plugin = 'Ampersand\Test\Plugin\RemovedTarget';
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->magento->method('getAreaConfig')->willReturn([
            'frontend' => ['preferences' => [$target => 'MissingPreference']],
            'global' => [
                'preferences' => [$target => $preference],
                // Both spellings refer to the same deleted target. The later declaration disables one plugin.
                "\\$target" => ['plugins' => [
                    'example' => ['instance' => $plugin],
                    'obsolete' => ['instance' => 'MissingPlugin', 'disabled' => false],
                ]],
                $target => ['plugins' => ['obsolete' => ['disabled' => true]]],
            ],
        ]);
        $config = $this->getMockBuilder(\Magento\Framework\ObjectManager\ConfigInterface::class)
            ->setMethods(['getPreference', 'getVirtualTypes'])->getMock();
        $config->method('getPreference')->willReturn($preference);
        $this->magento->method('getConfig')->willReturn($config);

        $path = self::MODULE . 'Model/Target.php';
        $entry = new Entry(self::ROOT, 'vendor/' . $path, 'backups/before-upgrade/' . $path);
        $validator = new PatchOverrideValidator($this->magento, $entry, $this->resolve($path), []);
        $load = static function ($class) use ($target) {
            if ($class === $target) {
                throw new \Error('A deleted target must not be autoloaded');
            }
        };
        spl_autoload_register($load, true, true);
        try {
            $validator->validate();
        } finally {
            spl_autoload_unregister($load);
        }

        $this->assertSame([$preference], $validator->getWarnings()['Preference Removed']);
        $this->assertSame([$plugin . '::beforeExecute'], $validator->getWarnings()['Plugin Disabled']);
        $this->assertSame(['Could not instantiate MissingPreference (virtualType?)'], $entry->getNotices());
        $this->assertSame([], $entry->getDiagnostics());
    }

    public function removedViewFiles(): array
    {
        return [
            'frontend template' => ['frontend/templates/orphan.phtml', 'templates/orphan.phtml', ['frontend']],
            'base template in both areas' => ['base/templates/orphan.phtml', 'templates/orphan.phtml', ['frontend', 'adminhtml']],
            'adminhtml in a base asset name' => [
                'base/web/js/adminhtml/foo.js', 'web/js/adminhtml/foo.js', ['frontend', 'adminhtml']
            ],
            'JavaScript' => ['frontend/web/js/orphan.js', 'web/js/orphan.js', ['frontend']],
            'minified JavaScript' => ['frontend/web/js/orphan.js', 'web/js/orphan.min.js', ['frontend']],
        ];
    }

    /** @dataProvider removedViewFiles */
    public function testRemovedTargetsReportInheritedOverridesOnceAndNeverPatchThem(
        string $source,
        string $override,
        array $areas
    ): void {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->magento->method('getHyvaBaseThemes')->willReturn([]);
        $theme = $this->getMockBuilder(Theme::class)->setMethods(['getCode'])->getMock();
        $theme->method('getCode')->willReturn('Example/theme');
        $this->magento->method('getCustomThemes')->willReturn([$theme, $theme]);
        $resolver = $this->getMockBuilder(Minification::class)->setMethods(['resolve'])->getMock();
        $this->magento->method('getMinificationResolver')->willReturn($resolver);
        $resolver->method('resolve')->willReturnCallback(function ($type, $name, $area) use ($override) {
            return self::ROOT . "/app/design/$area/Example/theme/Example_Removed/$override";
        });

        $path = self::MODULE . 'view/' . $source;
        $entry = new Entry(self::ROOT, 'vendor/' . $path, 'backups/before-upgrade/' . $path);
        $validator = new PatchOverrideValidator($this->magento, $entry, $this->resolve($path), []);
        $validator->validate();

        $expected = [];
        foreach ($areas as $area) {
            $expected[] = self::ROOT . "/app/design/$area/Example/theme/Example_Removed/$override";
        }
        $this->assertSame(['Override target removed' => $expected], $validator->getWarnings());
        $this->assertSame([], $validator->getThreeWayDiffData());
        $this->assertNull($entry->applyToTheme(self::ROOT, $expected[0], 2));
    }
}
