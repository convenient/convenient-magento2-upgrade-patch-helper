<?php

use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;

class PatchOverrideValidatorTest extends \PHPUnit\Framework\TestCase
{
    public function testRemovedModuleReportsItsOriginalDeclarations(): void
    {
        $validator = $this->unmappedFile('magento/module-removed/etc/webapi.xml');

        $this->assertTrue($validator->canValidate());
        $validator->validate();
        $this->assertSame([
            'REST WebAPI removed' => ['DELETE /V1/removed-file' => 'DELETE /V1/removed-file'],
        ], $validator->getInfos());
        $this->assertSame([
            'REST WebAPI target changed' => ['app/code/Vendor/Module/etc/webapi.xml (DELETE /V1/removed-file)'],
        ], $validator->getWarnings());
        $this->assertSame([], $validator->getThreeWayDiffData());
    }

    public function testUnmappedFilesWithoutAModuleDeclarationAreSkipped(): void
    {
        $this->assertFalse($this->unmappedFile('example/module-third-party-removed/etc/webapi.xml')->canValidate());
    }

    public function testMissingOriginalFileDoesNotProduceAnOverride(): void
    {
        $this->assertFalse($this->unmappedFile('magento/module-removed/etc/view.xml')->canValidate());
    }

    private function unmappedFile(string $path): PatchOverrideValidator
    {
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/WebApiRestXml';
        $entry = new Entry($root, 'vendor/' . $path, 'vendor_orig/' . $path);
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getMagentoRoot')->willReturn($root);
        $magento->method('getListOfPathsToModules')->willReturn([]);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $magento->method('getWebApiRestRouteDefinitions')->willReturn([
            'DELETE /V1/removed-file' => ['app/code/Vendor/Module/etc/webapi.xml'],
        ]);
        $mapped = (new GetAppCodePathFromVendorPath($magento))->getAppCodePathFromVendorPath($entry);
        return new PatchOverrideValidator($magento, $entry, $mapped, []);
    }
}
