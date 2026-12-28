<?php

use Ampersand\PatchHelper\Checks\IndexerXml;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;

class IndexerXmlTest extends \PHPUnit\Framework\TestCase
{
    private function entry(string $module): Entry
    {
        $path = "/example/$module/etc/indexer.xml";
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/IndexerXml';
        return new Entry($root, 'vendor' . $path, 'vendor_orig' . $path);
    }

    public function testReportsAddedChangedAndRemovedIds(): void
    {
        $this->assertSame([
            'Indexer added' => ['upgrade_helper_indexer_added' => 'upgrade_helper_indexer_added', 123 => '123'],
            'Indexer changed' => ['upgrade_helper_indexer_changed' => 'upgrade_helper_indexer_changed'],
            'Indexer removed' => ['upgrade_helper_indexer_removed' => 'upgrade_helper_indexer_removed'],
        ], $this->runCheck($this->entry('module')));
    }

    public function testReportsDependencyAndFieldTypeChangesButIgnoresFormatting(): void
    {
        $this->assertSame([
            'Indexer changed' => ['two' => 'two', 'three' => 'three'],
        ], $this->runCheck($this->entry('dependencies')));
    }

    public function testMalformedIndexerXmlReportsTheFile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to parse indexer.xml: vendor/example/invalid/etc/indexer.xml');
        $this->runCheck($this->entry('invalid'));
    }

    public function testReportsRemovedIndexerWithoutAnInstalledModulePath(): void
    {
        $entry = $this->entry('removed');
        $magento = $this->createMock(Magento2Instance::class);
        $magento->method('getMagentoRoot')->willReturn(BASE_DIR . '/dev/phpunit/unit/resources/checks/IndexerXml');
        $magento->method('getListOfPathsToModules')->willReturn([]);
        $magento->method('getListOfPathsToLibrarys')->willReturn([]);
        $magento->method('getListOfThemeDirectories')->willReturn([]);
        $mapped = (new GetAppCodePathFromVendorPath($magento))->getAppCodePathFromVendorPath($entry);
        $validator = new PatchOverrideValidator($magento, $entry, $mapped, []);
        $this->assertTrue($validator->canValidate());
        $validator->validate();
        $this->assertSame([
            'Indexer removed' => [
                'upgrade_helper_indexer_changed' => 'upgrade_helper_indexer_changed',
                'upgrade_helper_indexer_removed' => 'upgrade_helper_indexer_removed',
            ],
        ], $validator->getInfos());
    }

    /** @return array<string, array<string, string>> */
    private function runCheck(Entry $entry): array
    {
        $magento = $this->createMock(Magento2Instance::class);
        $warnings = $infos = $ignored = [];
        $check = new IndexerXml($magento, $entry, '', $warnings, $infos, $ignored);
        $this->assertTrue($check->canCheck());
        $check->check();
        $this->assertSame([], $warnings);
        return $infos;
    }
}
