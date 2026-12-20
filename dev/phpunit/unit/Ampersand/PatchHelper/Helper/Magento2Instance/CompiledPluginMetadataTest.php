<?php

use Ampersand\PatchHelper\Helper\Magento2Instance\CompiledPluginMetadata;

/** Exercise Magento's compiled plugin list format without bootstrapping Magento. */
class CompiledPluginMetadataTest extends \PHPUnit\Framework\TestCase
{
    /** Only the declaration map should be used, including disabled entries. */
    public function testReadsDeclarationMapForTheRequestedArea(): void
    {
        $declarations = ['Example\\Target' => [
            'active' => ['instance' => 'exampleVirtual'],
            'disabled' => ['disabled' => true],
        ]];
        $loads = [];
        $result = CompiledPluginMetadata::loadArea('frontend', function (string $scope) use (&$loads, $declarations) {
            $loads[] = $scope;
            return $scope === 'global|frontend|plugin-list' ? [$declarations, ['inherited'], ['processed']] : [];
        });
        $this->assertSame(['primary|global|frontend|plugin-list', 'global|frontend|plugin-list'], $loads);
        $this->assertSame($declarations, $result);
    }

    /**
     * A missing instance can be an override, but an explicit null is invalid.
     *
     * @testWith [{"instance": 42}]
     *           [{"instance": null}]
     *           [{"instance": "Example", "disabled": "false"}]
     */
    public function testRejectsInvalidMetadata(array $declaration): void
    {
        $this->expectException(\UnexpectedValueException::class);
        CompiledPluginMetadata::loadArea('global', function () use ($declaration) {
            return [['Example\\Target' => ['invalid' => $declaration]], [], []];
        });
    }
}
