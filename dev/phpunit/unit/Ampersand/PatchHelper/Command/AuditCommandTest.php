<?php

use Ampersand\PatchHelper\Command\AnalyseCommand;
use Ampersand\PatchHelper\Command\AuditCommand;
use Symfony\Component\Console\Application;

class AuditCommandTest extends \PHPUnit\Framework\TestCase
{
    /**
     * The short command still means analyse, while -a is only an option on analyse.
     *
     * @return void
     */
    public function testCommandOptions(): void
    {
        $application = new Application();
        $application->add($analyse = new AnalyseCommand());
        $application->add($audit = new AuditCommand());
        $this->assertSame($analyse, $application->find('a'));
        $this->assertSame($audit, $application->find('au'));
        $this->assertTrue($analyse->getDefinition()->hasShortcut('a'));
        $this->assertFalse($audit->getDefinition()->hasShortcut('a'));
        foreach (['auto-theme-update', 'phpstorm-threeway-diff-commands'] as $option) {
            $this->assertTrue($analyse->getDefinition()->hasOption($option));
            $this->assertFalse($audit->getDefinition()->hasOption($option));
        }
        $this->assertTrue($analyse->getDefinition()->hasOption('ignore-info-paths'));
        $this->assertTrue($audit->getDefinition()->hasOption('ignore-info-paths'));
        $this->assertTrue($analyse->getDefinition()->hasOption('vendor-namespaces-ignore'));
        $this->assertTrue($audit->getDefinition()->hasOption('vendor-namespaces-ignore'));
    }

    /**
     * Apply neutral labels without changing file paths or declaration details.
     *
     * @return void
     */
    public function testAuditUsesNeutralTypeLabels(): void
    {
        $audit = new class extends AuditCommand {
            /**
             * Expose the report step without bootstrapping Magento.
             *
             * @param string[][] $rows
             * @return void
             */
            public function prepareReport(array &$rows): void
            {
                parent::prepareReport($rows);
            }
        };
        $core = 'vendor/magento/catalog/etc/webapi.xml';
        $route = 'vendor/acme/module/etc/webapi.xml';
        $a = 'vendor/acme/module/etc/schema.graphqls';
        $b = 'vendor/example/module/etc/schema.graphqls';
        $rows = [
            ['INFO', 'REST WebAPI added', $core, 'GET /V1/item'],
            ['INFO', 'Indexer added', 'vendor/adobe/module/etc/indexer.xml', 'item'],
            ['INFO', 'System config added', 'vendor/magento-extra/module/etc/adminhtml/system.xml', 'a/b/c'],
            ['WARN', 'Plugin Enabled', 'vendor/magento/module/Item.php', 'Acme\Plugin::beforeSave'],
            ['WARN', 'REST WebAPI target changed', $core, "$route (GET /V1/item)"],
            ['WARN', 'GraphQL Query added', $a, "$b (Query cart)"],
        ];
        $audit->prepareReport($rows);
        $this->assertSame([
            ['INFO', 'REST WebAPI', $core, 'GET /V1/item'],
            ['INFO', 'Indexer', 'vendor/adobe/module/etc/indexer.xml', 'item'],
            ['INFO', 'System config', 'vendor/magento-extra/module/etc/adminhtml/system.xml', 'a/b/c'],
            ['WARN', 'Plugin', 'vendor/magento/module/Item.php', 'Acme\Plugin::beforeSave'],
            ['WARN', 'REST WebAPI', $core, "$route (GET /V1/item)"],
            ['WARN', 'GraphQL Query', $a, "$b (Query cart)"],
        ], array_values($rows));
    }
}
