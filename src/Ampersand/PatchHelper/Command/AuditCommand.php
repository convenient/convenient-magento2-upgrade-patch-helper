<?php

namespace Ampersand\PatchHelper\Command;

use Ampersand\PatchHelper\Helper;
use Ampersand\PatchHelper\Patchfile\InstalledFiles;
use Symfony\Component\Console\Output\OutputInterface as Output;

/**
 * Check an installed project against an empty baseline without reading or writing upgrade patches.
 */
class AuditCommand extends AnalyseCommand
{
    protected const USE_PATCH = false;

    /**
     * @inheritDoc
     * @return void
     */
    protected function configure()
    {
        $this->setName(AnalyseCommandDefinition::AUDIT_COMMAND)
            ->setDescription('Audit an installed Magento project without a vendor.patch');
        $this->configureOptions();
    }

    /**
     * @inheritDoc
     *
     * @param string $path
     * @param Output $errOutput
     * @param Helper\Magento2Instance $magento
     * @return InstalledFiles
     */
    protected function getReader(string $path, Output $errOutput, Helper\Magento2Instance $magento)
    {
        return new InstalledFiles($path, function (string $message) use ($errOutput) {
            $errOutput->writeln($message, Output::OUTPUT_RAW);
        }, $magento);
    }

    /**
     * Describe installed declarations without upgrade actions.
     *
     * @param string[][] $rows
     * @return void
     */
    protected function prepareReport(array &$rows): void
    {
        foreach ($rows as $index => $row) {
            $rows[$index][1] = preg_replace('/ (added|Enabled|target changed)$/', '', $row[1]);
        }
    }
}
