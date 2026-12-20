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
        $this->pathResolver = new GetAppCodePathFromVendorPath($this->magento);
    }

    public function testRemovedClassUsesTheEnclosingModuleAndNotItsDependency(): void
    {
        $this->magento->method('getListOfPathsToModules')->willReturn([]);
        $this->assertSame('app/code/Example/Removed/Model/Target.php', $this->resolve(self::MODULE . 'Model/Target.php'));
        $this->assertSame('', $this->resolve('example/bundle/src/broken/etc/module.xml'));
        $this->assertSame('', $this->resolve('example/other/Model/Target.php'));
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
            ->setMethods(['getPreference'])->getMock();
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
        $this->magento->method('getHyvaThemes')->willReturn([]);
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
