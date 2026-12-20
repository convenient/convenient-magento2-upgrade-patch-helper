<?php

use Ampersand\PatchHelper\Checks\QueueConsumerXml;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;

class QueueConsumerXmlTest extends \PHPUnit\Framework\TestCase
{
    private string $testResourcesDir = BASE_DIR . '/dev/phpunit/unit/resources/checks/QueueConsumerXml/';

    /** @var Magento2Instance|\PHPUnit\Framework\MockObject\MockObject */
    private $m2;

    protected function setUp(): void
    {
        $this->m2 = $this->getMockBuilder(Magento2Instance::class)
            ->disableOriginalConstructor()
            ->getMock();
    }

    public function testQueueConsumersXml()
    {
        $this->m2->expects($this->once())
            ->method('getListOfThemeDirectories')
            ->willReturn([]);

        $this->m2->expects($this->once())
            ->method('getListOfPathsToLibrarys')
            ->willReturn(
                [
                    'vendor/magento/framework/' => 'magento/framework'
                ]
            );

        $this->m2->expects($this->once())
            ->method('getListOfPathsToModules')
            ->willReturn(
                [
                    'vendor/magento/module-sales-rule/' => 'Magento_SalesRule'
                ]
            );

        $path = 'magento/module-sales-rule/etc/queue_consumer.xml';
        $entry = new Entry($this->testResourcesDir, "vendor/$path", "vendor_orig/$path");
        $appCodeGetter = new GetAppCodePathFromVendorPath($this->m2);
        $appCodeFilePath = $appCodeGetter->getAppCodePathFromVendorPath($entry);
        $this->assertEquals(
            'app/code/Magento/SalesRule/etc/queue_consumer.xml',
            $appCodeFilePath
        );

        $warnings = $infos = $ignored = [];

        $check = new QueueConsumerXml($this->m2, $entry, $appCodeFilePath, $warnings, $infos, $ignored);
        $this->assertTrue($check->canCheck(), 'Check should be checkable');
        $check->check();


        $this->assertEmpty($ignored, 'We should have no ignore level items');
        $this->assertEmpty($warnings, 'We should have no warning level items');
        $this->assertNotEmpty($infos, 'We should have info items');
        $expectedInfos = [
            'Queue consumer added' => [
                'sales.rule.quote.trigger.recollect' => 'sales.rule.quote.trigger.recollect',
                'SomeNewConsumer' => 'SomeNewConsumer'
            ],
            'Queue consumer changed' => [
                'batchProcessor' => 'batchProcessor',
                'sales.rule.update.coupon.usage' => 'sales.rule.update.coupon.usage'
            ],
            'Queue consumer removed' => [
                'codegeneratorProcessor' => 'codegeneratorProcessor'
            ]
        ];
        $this->assertEquals($expectedInfos, $infos);
    }

    public function testDeletedQueueConsumerXmlReportsEveryConsumerAsRemoved(): void
    {
        $path = 'magento/module-sales-rule/etc/queue_consumer.xml';
        $entry = new Entry($this->testResourcesDir, "missing/$path", "vendor_orig/$path");
        $warnings = $infos = $ignored = [];
        $check = new QueueConsumerXml($this->m2, $entry, '', $warnings, $infos, $ignored);

        $this->assertTrue($check->canCheck());
        $check->check();

        $this->assertEquals([
            'Queue consumer removed' => [
                'codegeneratorProcessor' => 'codegeneratorProcessor',
                'sales.rule.update.coupon.usage' => 'sales.rule.update.coupon.usage',
                'batchProcessor' => 'batchProcessor',
                'unchanged' => 'unchanged'
            ]
        ], $infos);
        $this->assertSame([], $warnings);
        $this->assertSame([], $ignored);
    }

    public function testMalformedQueueConsumerXmlReportsTheFile(): void
    {
        $path = 'example/invalid/etc/queue_consumer.xml';
        $entry = new Entry($this->testResourcesDir, "vendor/$path", "vendor_orig/$path");
        $warnings = $infos = $ignored = [];
        $check = new QueueConsumerXml($this->m2, $entry, '', $warnings, $infos, $ignored);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Unable to parse queue_consumer.xml: vendor/$path");
        $check->check();
    }
}
