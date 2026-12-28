<?php

namespace Ampersand\PatchHelper\Command;

use Ampersand\PatchHelper\Checks;
use Ampersand\PatchHelper\Exception\PluginDetectionException;
use Ampersand\PatchHelper\Helper;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator as Validator;
use Ampersand\PatchHelper\Patchfile;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface as Output;

class AnalyseCommand extends Command
{
    protected const USE_PATCH = true;

    // TODO Revert this URL before contributing upstream
//    public const DOCS_URL
    // phpcs:ignore Generic.Files.LineLength.TooLong
//        = 'https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/blob/master/docs/CHECKS_AVAILABLE.md';
    public const DOCS_URL
        // phpcs:ignore Generic.Files.LineLength.TooLong
        = 'https://github.com/convenient/convenient-magento2-upgrade-patch-helper/blob/long-overdue-maintenance/docs/CHECKS_AVAILABLE.md';

    /**
     * @inheritDoc
     * @return void
     */
    protected function configure()
    {
        $this->setName(AnalyseCommandDefinition::getAnalyseCommandName())
            ->setAliases([AnalyseCommandDefinition::ANALYSE_ALIAS])
            ->setDescription('Analyse a magento2 project which has had a ./vendor.patch file manually created');
        $this->configureOptions();
    }

    /**
     * Register the same project argument and options used during early Magento bootstrap.
     *
     * @return void
     */
    protected function configureOptions(): void
    {
        $this->addArgument(
            AnalyseCommandDefinition::getProjectArgumentName(),
            InputArgument::REQUIRED,
            AnalyseCommandDefinition::getProjectArgumentDescription()
        );

        foreach (AnalyseCommandDefinition::getAnalyseOptions() as $option) {
            if (isset($option['command']) && $option['command'] !== $this->getName()) {
                continue;
            }
            $this->addOption(
                $option['name'],
                $option['shortcut'],
                AnalyseCommandDefinition::optionRequiresValue($option['valueMode'])
                    ? InputOption::VALUE_REQUIRED
                    : (AnalyseCommandDefinition::optionAcceptsValue($option['valueMode'])
                        ? InputOption::VALUE_OPTIONAL
                        : InputOption::VALUE_NONE),
                $option['description']
            );
        }
    }

    /**
     * @param string $path
     * @param Output $errOutput
     * @param Helper\Magento2Instance $magento
     * @return Patchfile\Reader|Patchfile\InstalledFiles
     */
    protected function getReader(string $path, Output $errOutput, Helper\Magento2Instance $magento)
    {
        return new Patchfile\Reader($path);
    }

    /**
     * @param InputInterface $input
     * @param string $option
     * @return string[]
     */
    private function getListOption(InputInterface $input, string $option): array
    {
        return array_filter(array_map('trim', explode(',', (string)$input->getOption($option))), 'strlen');
    }

    /**
     * @param string $projectDir
     * @param bool $includeDisabledModules
     * @return Helper\Magento2Instance
     */
    protected function createMagentoInstance(string $projectDir, bool $includeDisabledModules): Helper\Magento2Instance
    {
        return new Helper\Magento2Instance($projectDir, $includeDisabledModules);
    }

    /**
     * Format the labels of visible rows before sorting by type.
     *
     * @param string[][] $rows
     * @return void
     */
    protected function prepareReport(array &$rows): void
    {
    }

    /**
     * @inheritDoc
     *
     * @param InputInterface $input
     * @param Output $output
     * @return int
     */
    protected function execute(InputInterface $input, Output $output): int
    {
        $exitCode = 0;
        if ($input->getOption('php-strict-errors')) {
            set_error_handler(function ($severity, $message, $file, $line) {
                throw new \ErrorException($message, $severity, $severity, $file, $line);
            });
        }

        $projectDir = $input->getArgument('project');
        if (!(is_string($projectDir) && is_dir($projectDir))) {
            throw new \Exception("Invalid project directory specified");
        }

        $sourcePath = $projectDir;
        if (static::USE_PATCH) {
            $sourcePath .= DS . 'vendor.patch';
            if (!is_file($sourcePath)) {
                throw new \Exception("$sourcePath does not exist, see README.md");
            }
        }

        $filter = $input->getOption('filter');
        if (is_string($filter) && strlen($filter)) {
            $filter = trim($filter, '\'"');
        } else {
            $filter = false;
        }

        $autoApplyThemeFuzz = $input->hasOption('auto-theme-update') ? $input->getOption('auto-theme-update') : null;
        if ($autoApplyThemeFuzz && !is_numeric($autoApplyThemeFuzz)) {
            throw new \Exception("Please provide an integer as fuzz factor.");
        }

        $vendorNamespaces = $this->getListOption($input, 'vendor-namespaces');
        $ignoredNamespaces = $this->getListOption($input, 'vendor-namespaces-ignore');
        $ignoredInfoPaths = array_map(function ($path) {
            return rtrim(str_starts_with($path, './') ? substr($path, 2) : $path, '/');
        }, $this->getListOption($input, 'ignore-info-paths'));

        $errOutput = $output;
        if ($output instanceof \Symfony\Component\Console\Output\ConsoleOutputInterface) {
            $errOutput = $output->getErrorOutput();
        }

        $magento2 = $this->createMagentoInstance($projectDir, (bool)$input->getOption('include-disabled-modules'));
        // A malformed file can fail both during Magento boot and when reading its patch entry.
        $reported = [];
        foreach ($magento2->getBootErrors() as $bootError) {
            $message = $bootError->getMessage();
            if (isset($reported[$message])) {
                continue;
            }
            $reported[$message] = true;
            $errOutput->writeln(
                sprintf(
                    '<error>Magento boot error, could not handle files: %s %s</error>',
                    $message,
                    PHP_EOL . $bootError->getTraceAsString() . PHP_EOL
                )
            );
        }
        $output->writeln('<info>Magento has been instantiated</info>', Output::VERBOSITY_VERBOSE);

        $reader = $this->getReader($sourcePath, $errOutput, $magento2);
        if (static::USE_PATCH) {
            $output->writeln('<info>Patch file has been parsed</info>', Output::VERBOSITY_VERBOSE);
        }

        $pluginPatchExceptions = [];
        $threeWayDiff = [];
        $summaryOutputData = [];
        $patchFilesToOutput = [];
        // Stream entries to avoid loading the full vendor diff into memory up front.
        $patchFiles = $reader->iterateFiles();
        if (static::USE_PATCH && !$patchFiles->valid()) {
            $errOutput->writeln(
                "<error>The patch file could not be parsed, check it's generated with diff -urN</error>"
            );
            return 1;
        }
        $pathResolver = new GetAppCodePathFromVendorPath($magento2);
        foreach ($patchFiles as $patchFile) {
            $file = $patchFile->getPath();
            if ($filter && !(is_string($filter) && str_contains($file, $filter))) {
                continue;
            }
            try {
                $patchOverrideValidator = new Validator(
                    $magento2,
                    $patchFile,
                    $pathResolver->getAppCodePathFromVendorPath($patchFile),
                    $vendorNamespaces,
                    $ignoredNamespaces
                );
                if (!$patchOverrideValidator->canValidate()) {
                    $output->writeln("<info>Skipping $file</info>", Output::VERBOSITY_VERBOSE);
                    continue;
                }
                $output->writeln("<info>Validating $file</info>", Output::VERBOSITY_VERBOSE);

                $patchOverrideValidator->validate();
                foreach ($patchFile->getNotices() as $notice) {
                    $output->writeln("<error>Could not understand $file: $notice</error>", Output::VERBOSITY_VERBOSE);
                }
                foreach ($patchFile->getDiagnostics() as $diagnostic) {
                    if ($input->getOption('php-strict-errors')) {
                        throw new \RuntimeException($diagnostic);
                    }
                    if (!isset($reported[$diagnostic])) {
                        $reported[$diagnostic] = true;
                        $errOutput->writeln($diagnostic, Output::OUTPUT_RAW);
                    }
                }
                // Excluded INFO rows don't count towards the total or select this file for the review patch.
                $fileInfos = $patchOverrideValidator->getInfos();
                if ($fileInfos) {
                    foreach ($ignoredInfoPaths as $path) {
                        if ($file === $path || str_starts_with($file, $path . '/')) {
                            $fileInfos = [];
                            break;
                        }
                    }
                }
                if (
                    static::USE_PATCH && (
                        $patchOverrideValidator->hasWarnings()
                        || ($input->getOption('show-info') && $fileInfos)
                        || ($input->getOption('show-ignore') && $patchOverrideValidator->hasIgnored())
                    )
                ) {
                    $patchFilesToOutput[$file] = $patchFile;
                }
                foreach ($patchOverrideValidator->getWarnings() as $warnType => $warnings) {
                    foreach ($warnings as $warning) {
                        $warningOutputData
                            = [Validator::LEVEL_WARN, $warnType, $file, sanitize_filepath($projectDir, $warning)];

                        $autoApplyResult = null;
                        if ($warnType === Checks::TYPE_FILE_OVERRIDE && $autoApplyThemeFuzz) {
                            $autoApplyResult = $patchFile->applyToTheme($projectDir, $warning, $autoApplyThemeFuzz);
                        }
                        $autoApplyResultAsString =
                            $autoApplyResult === null ? 'N/A' : ($autoApplyResult === true ? 'Yes' : 'No');

                        if ($autoApplyThemeFuzz) {
                            $warningOutputData[] = $autoApplyResultAsString;
                        }

                        $summaryOutputData[] = $warningOutputData;
                    }
                }
                foreach ($fileInfos as $infoType => $infos) {
                    foreach ($infos as $info) {
                        $infoOutputData
                            = [Validator::LEVEL_INFO, $infoType, $file, sanitize_filepath($projectDir, $info)];

                        if ($autoApplyThemeFuzz) {
                            $infoOutputData[] = 'N/A';
                        }

                        $summaryOutputData[] = $infoOutputData;
                    }
                }
                foreach ($patchOverrideValidator->getIgnored() as $ignoreType => $ignored) {
                    foreach ($ignored as $ignore) {
                        $ignoreOutputData
                            = [Validator::LEVEL_IGNORE, $ignoreType, $file, sanitize_filepath($projectDir, $ignore)];

                        if ($autoApplyThemeFuzz) {
                            $infoOutputData[] = 'N/A';
                        }

                        $summaryOutputData[] = $ignoreOutputData;
                    }
                }

                if (static::USE_PATCH && $input->getOption('phpstorm-threeway-diff-commands')) {
                    $threeWayDiff = array_merge($threeWayDiff, $patchOverrideValidator->getThreeWayDiffData());
                }
            } catch (\InvalidArgumentException $e) {
                if ($input->getOption('php-strict-errors')) {
                    throw $e;
                }
                $output->writeln(
                    "<error>Could not understand $file: {$e->getMessage()}</error>",
                    Output::VERBOSITY_VERBOSE
                );
            } catch (PluginDetectionException $e) {
                if ($input->getOption('php-strict-errors')) {
                    throw $e;
                }
                if (!static::USE_PATCH) {
                    $errOutput->writeln($e->getMessage(), Output::OUTPUT_RAW);
                    continue;
                }
                $pluginPatchExceptions[] = ['message' => $e->getMessage(), 'patch' => $patchFile->__toString()];
            }
        }

        $ignoreLevelCount = count(array_filter($summaryOutputData, function ($row) {
            return $row[0] === Validator::LEVEL_IGNORE;
        }));
        $infoLevelCount = count(array_filter($summaryOutputData, function ($row) {
            return $row[0] === Validator::LEVEL_INFO;
        }));
        $warnLevelCount = count(array_filter($summaryOutputData, function ($row) {
            return $row[0] === Validator::LEVEL_WARN;
        }));
        $summaryOutputData = array_filter($summaryOutputData, function ($row) use ($input) {
            if (!$input->getOption('show-info') && $row[0] === Validator::LEVEL_INFO) {
                return false;
            }
            if (!$input->getOption('show-ignore') && $row[0] === Validator::LEVEL_IGNORE) {
                return false;
            }
            return true;
        });

        $this->prepareReport($summaryOutputData);

        // Default sort function is to ensure warnings are at the top
        $sortFunction = function ($a, $b) {
            if ($a[0] === Validator::LEVEL_INFO && $b[0] === Validator::LEVEL_INFO) {
                return str_starts_with($b[2], 'app/code/') <=> str_starts_with($a[2], 'app/code/');
            }
            return strcmp($a[0], $b[0]) * -1;
        };
        if ($input->getOption('sort-by-type')) {
            $sortFunction = function ($a, $b) use ($sortFunction) {
                $order = $sortFunction($a, $b);
                if ($order !== 0) {
                    return $order;
                }
                if (strcmp($a[1], $b[1]) !== 0) {
                    return strcmp($a[1], $b[1]);
                }
                if (strcmp($a[2], $b[2]) !== 0) {
                    return strcmp($a[2], $b[2]);
                }
                return strcmp($a[3], $b[3]);
            };
        }
        usort($summaryOutputData, $sortFunction);

        if ($input->getOption('pad-table-columns') && is_numeric($input->getOption('pad-table-columns'))) {
            $columnSize = (int) $input->getOption('pad-table-columns');
            foreach ($summaryOutputData as $id => $rowData) {
                $summaryOutputData[$id][2] = str_pad($rowData[2], $columnSize, ' ');
                $summaryOutputData[$id][3] = str_pad($rowData[3], $columnSize, ' ');
            }
        }

        if (!empty($pluginPatchExceptions)) {
            $errOutput->writeln("<error>Could not detect plugins for the following files</error>");
            $logicExceptionsPatchString = '';
            foreach ($pluginPatchExceptions as $logicExceptionData) {
                $logicExceptionsPatchString .= $logicExceptionData['patch'] . PHP_EOL;
                $errOutput->writeln("<error>{$logicExceptionData['message']}</error>");
            }
            $vendorFilesErrorPatchFile = rtrim($projectDir, DS) . DS . 'vendor_files_error.patch';
            file_put_contents($vendorFilesErrorPatchFile, $logicExceptionsPatchString);
            $errOutput->writeln(
                "<error>Please raise a github issue with the above" .
                " error information and the contents of $vendorFilesErrorPatchFile</error>" . PHP_EOL
            );
        }

        $tableHeaders = ['Level', 'Type', 'File', 'To Check'];
        if ($autoApplyThemeFuzz) {
            $tableHeaders[] = 'Auto applied';
        }

        $outputTable = new Table($output);
        $outputTable->setHeaders($tableHeaders);
        $outputTable->addRows($summaryOutputData);
        $outputTable->render();

        if (!empty($threeWayDiff)) {
            $output->writeln("<comment>Outputting diff commands below</comment>");
            foreach ($threeWayDiff as $outputDatum) {
                $output->writeln(
                    "<info>phpstorm diff {$outputDatum[0]} {$outputDatum[1]} {$outputDatum[2]}</info>"
                );
            }
        }

        $countToCheck = count($summaryOutputData);

        $output->writeln("<comment>WARN count: $warnLevelCount</comment>");
        $infoMessage = "INFO count: $infoLevelCount";
        if (!$input->getOption('show-info') && $infoLevelCount > 0) {
            $infoMessage .= " (to view re-run this tool with --show-info)";
        }
        $output->writeln("<comment>$infoMessage</comment>");
        $ignoreMessage = "IGNORE count: $ignoreLevelCount";
        if (!$input->getOption('show-ignore') && $ignoreLevelCount > 0) {
            $ignoreMessage .= " (to view re-run this tool with --show-ignore)";
        }
        if ($ignoreLevelCount > 0) {
            $output->writeln("<comment>$ignoreMessage</comment>");
        }

        $output->writeln(
            "<comment>For docs on each check see " . self::DOCS_URL . "</comment>"
        );
        if (!static::USE_PATCH) {
            return $exitCode;
        }

        $newPatchFilePath = rtrim($projectDir, DS) . DS . 'vendor_files_to_check.patch';
        $output->writeln(
            "<comment>You should review the above $countToCheck items alongside $newPatchFilePath</comment>"
        );

        file_put_contents($newPatchFilePath, implode(PHP_EOL, $patchFilesToOutput));
        return $exitCode;
    }
}
