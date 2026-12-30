<?php

class FunctionalTests extends \PHPUnit\Framework\TestCase
{
    /**
     * @param $versionPath
     * @param string $arguments
     * @param string $name
     * @return string
     */
    private function generateAnalyseCommand($versionPath, $arguments = '', $name = 'analyse')
    {
        if (!str_contains($arguments, '--php-strict-errors')) {
            $arguments .= ' --php-strict-errors ';
        }

        $baseDir = BASE_DIR;
        $command = "php {$baseDir}/bin/patch-helper.php $name $arguments {$baseDir}{$versionPath}";
        echo PHP_EOL . "Generated command: $command" . PHP_EOL;
        return $command;
    }

    /**
     * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/issues/9
     * @depends testMagentoTwoFourNoDb
     * @group v24nodb
     */
    public function testVirtualTypesNoException()
    {
        copy(
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch',
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch.bak'
        );
        copy(
            BASE_DIR . '/dev/phpunit/functional/resources/reflection-exception.diff',
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch'
        );
        $this->assertFileEquals(
            BASE_DIR . '/dev/phpunit/functional/resources/reflection-exception.diff',
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch',
            "vendor.patch did not update for this test"
        );

        exec($this->generateAnalyseCommand('/dev/instances/magentom24nodb', '-vvv'), $output, $return);

        copy(
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch.bak',
            BASE_DIR . '/dev/instances/magentom24nodb/vendor.patch'
        );
        $this->assertEquals(0, $return, "The return code of the command was not zero");
        $output = implode(PHP_EOL, $output);
        $this->assertStringContainsString('(virtualType?)', $output, 'Output should mention virtualType exception');
    }

    /**
     * @group v23
     */
    public function testMagentoTwoThree()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom23/app/etc/env.php', "Magento 2.3 is not installed");

        exec($this->generateAnalyseCommand('/dev/instances/magentom23', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, array_filter($output, function ($line) {
            return !preg_match('/^(INFO|IGNORE) count:/', $line);
        }));

        $this->assertReportOutput('/dev/phpunit/functional/expected_output/magentom23.out.txt', $output);
    }

    /**
     * @group v23
     */
    public function testMagentoTwoThreeShowCustomModules()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom23/app/etc/env.php', "Magento 2.3 is not installed");

        exec($this->generateAnalyseCommand('/dev/instances/magentom23', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand,Amazon'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, array_filter($output, function ($line) {
            return !preg_match('/^(INFO|IGNORE) count:/', $line);
        }));

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom23VendorNamespaces.out.txt',
            $output
        );
    }

    /**
     * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/pull/27
     * @depends testMagentoTwoThree
     * @group v23
     */
    public function testAutoApplyPatches()
    {
        $vendorPatchPath = BASE_DIR . '/dev/instances/magentom23/vendor.patch';
        $vendorPatchBackupPath = $vendorPatchPath . '.bak';
        $overridePath = BASE_DIR
            . '/dev/instances/magentom23/app/design/frontend/Ampersand/theme/Magento_Bundle/templates/js/components.phtml';
        $overrideBaselinePath = BASE_DIR . '/dev/phpunit/functional/resources/auto-apply-before.phtml';

        copy(
            $vendorPatchPath,
            $vendorPatchBackupPath
        );
        try {
            copy($overrideBaselinePath, $overridePath);
            copy(
                BASE_DIR . '/dev/phpunit/functional/resources/template-change.diff',
                $vendorPatchPath
            );
            $this->assertFileEquals(
                BASE_DIR . '/dev/phpunit/functional/resources/template-change.diff',
                $vendorPatchPath,
                "vendor.patch did not update for this test"
            );

            exec($this->generateAnalyseCommand('/dev/instances/magentom23', '--auto-theme-update 5'), $output, $return);

            $this->assertEquals(0, $return);
            $this->assertFileEquals(
                BASE_DIR . '/dev/phpunit/functional/expected_output/auto-apply-patch.txt',
                $overridePath,
                "This file did not get auto patched properly"
            );

            $lastLine = array_pop($output);
            $this->assertStringStartsWith('You should review the above', $lastLine);

            $output = implode(PHP_EOL, $output);

            $this->assertReportOutput(
                '/dev/phpunit/functional/expected_output/magentom23-auto-apply.out.txt',
                $output
            );
        } finally {
            copy($vendorPatchBackupPath, $vendorPatchPath);
            unlink($vendorPatchBackupPath);
            copy($overrideBaselinePath, $overridePath);
        }
    }

    /**
     * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/issues/9
     * @depends testMagentoTwoThree
     * @group v23
     */
    public function testUnifiedDiffIsProvided()
    {
        copy(
            BASE_DIR . '/dev/instances/magentom23/vendor.patch',
            BASE_DIR . '/dev/instances/magentom23/vendor.patch.bak'
        );
        copy(
            BASE_DIR . '/dev/phpunit/functional/resources/not-a-unified-diff.txt',
            BASE_DIR . '/dev/instances/magentom23/vendor.patch'
        );
        $this->assertFileEquals(
            BASE_DIR . '/dev/phpunit/functional/resources/not-a-unified-diff.txt',
            BASE_DIR . '/dev/instances/magentom23/vendor.patch',
            "vendor.patch did not update for this test"
        );

        exec($this->generateAnalyseCommand('/dev/instances/magentom23'), $output, $return);
        copy(
            BASE_DIR . '/dev/instances/magentom23/vendor.patch.bak',
            BASE_DIR . '/dev/instances/magentom23/vendor.patch'
        );
        $this->assertEquals(1, $return);
    }

    /**
     * @group v24
     */
    public function testMagentoTwoFour()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom24/app/etc/env.php', "Magento 2.4 is not installed");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        $this->assertReportOutput('/dev/phpunit/functional/expected_output/magentom24.out.txt', $output);
    }

    /**
     * @group v24
     */
    public function testMagentoTwoFourVirtualPlugin()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom24/app/etc/env.php', "Magento 2.4 is not installed");

        exec($this->generateAnalyseCommand('/dev/instances/magentom24'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");
    }

    /**
     * @group v2451nodb
     */
    public function testMagentoTwoFourFivePointOneNoDb()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom2451nodb/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist(BASE_DIR . '/dev/instances/magentom2451nodb/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom2451nodb', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, array_filter($output, function ($line) {
            return !preg_match('/^(INFO|IGNORE) count:/', $line);
        }));

        // We should get the same output regardless of whether we are connected to a DB or not
        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom2451-nodb.out.txt',
            $output
        );
    }

    /**
     * @group v24nodb-module-upgrades
     */
    public function testMagentoTwoFourNoDbModuleUpgrades()
    {
        $instancePath = BASE_DIR . '/dev/instances/magentom24nodb-module-upgrades';
        $this->assertFileExists($instancePath . '/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist($instancePath . '/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24nodb-module-upgrades', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Acme'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, array_filter($output, function ($line) {
            return !preg_match('/^(INFO|IGNORE) count:/', $line);
        }));

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom24-nodb-module-upgrades.out.txt',
            $output
        );
    }

    /**
     * @group v24nodb-module-upgrades
     */
    public function testMagentoTwoFourNoDbModuleUpgradesShowInfo()
    {
        $instancePath = BASE_DIR . '/dev/instances/magentom24nodb-module-upgrades';
        $this->assertFileExists($instancePath . '/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist($instancePath . '/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        $command = $this->generateAnalyseCommand(
            '/dev/instances/../instances/magentom24nodb-module-upgrades',
            '--pad-table-columns 130 --sort-by-type --show-info --show-ignore --vendor-namespaces ' . escapeshellarg('Acme,Mollie\Payment\Setup\Patch')
        );
        exec($command, $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom24-nodb-module-upgrades-show-info.out.txt',
            $output
        );
    }

    /**
     * @group v24nodbnohyva
     */
    public function testMagentoTwoFourNoDbWithoutHyva()
    {
        $instancePath = BASE_DIR . '/dev/instances/magentom24nodbnohyva';
        $this->assertFileExists($instancePath . '/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist($instancePath . '/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");
        $this->assertDirectoryDoesNotExist($instancePath . '/vendor/hyva-themes', "Hyva is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24nodbnohyva', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, array_filter($output, function ($line) {
            return !preg_match('/^(INFO|IGNORE) count:/', $line);
        }));

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom24-nodb-nohyva.out.txt',
            $output
        );
    }

    /**
     * @group v24nodb
     */
    public function testMagentoTwoFourNoDb()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24nodb', '--pad-table-columns 130 --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        // We should get the same output regardless of whether we are connected to a DB or not
        $this->assertReportOutput('/dev/phpunit/functional/expected_output/magentom24-nodb.out.txt', $output);
    }

    /**
     * @group v24nodb
     * @return void
     */
    public function testAuditMagentoTwoFourNoDb()
    {
        $project = BASE_DIR . '/dev/instances/magentom24nodb';
        $command = 'php ' . BASE_DIR . "/bin/patch-helper.php audit $project";
        $patch = "$project/vendor.patch";
        $backup = $patch . '.' . bin2hex(random_bytes(8));
        $this->assertTrue(rename($patch, $backup));
        try {
            $patches = function () use ($project) {
                $hashes = [];
                foreach (glob("$project/vendor*.patch") as $file) {
                    $hashes[$file] = sha1_file($file);
                }
                return $hashes;
            };
            $before = $patches();
            foreach (['--auto-theme-update', '-a', '--phpstorm-threeway-diff-commands'] as $option) {
                $error = [];
                exec("$command $option 2>&1", $error, $return);
                $this->assertNotSame(0, $return);
                $this->assertStringContainsString("The \"$option\" option does not exist", implode(PHP_EOL, $error));
            }

            exec(
                $command . ' --sort-by-type --show-info --php-strict-errors --vendor-namespaces Ampersand'
                . ' --ignore-info-paths=vendor/magento/,vendor/adobe/,vendor/adobe-commerce/,vendor/paypal/',
                $output,
                $return
            );
            $this->assertSame(0, $return);
            $this->assertSame($before, $patches());
            $this->assertReportOutput(
                '/dev/phpunit/functional/expected_output/magentom24nodb-audit.out.txt',
                implode(PHP_EOL, $output)
            );
        } finally {
            rename($backup, $patch);
        }
    }

    /**
     * The default analyse and audit goldens must omit this module and its contributions to vendor routes.
     *
     * @group v24nodb
     * @return void
     */
    public function testAuditMagentoTwoFourNoDbIncludeDisabledModules(): void
    {
        $project = '/dev/instances/magentom24nodb';
        $config = require BASE_DIR . "$project/app/etc/config.php";
        $this->assertSame(0, $config['modules']['Ampersand_AuditDisabled']);

        $command = $this->generateAnalyseCommand(
            $project,
            '--show-info --include-disabled-modules --filter app/code/Ampersand/AuditDisabled/',
            'audit'
        );
        exec($command, $output, $return);
        $this->assertSame(0, $return);

        $output = implode(PHP_EOL, $output);
        $this->assertStringContainsString('upgrade_helper_disabled', $output);
        $this->assertStringContainsString('POST /V1/upgrade-helper/added', $output);
        $this->assertStringContainsString('WARN count: 2', $output);
        $this->assertStringContainsString('INFO count: 2', $output);
    }

    /**
     * @group v24nodb
     * @return void
     */
    public function testMagentoTwoFourNoDbShowInfoWithExclusions(): void
    {
        $project = '/dev/instances/magentom24nodb';
        $module = 'vendor/ampersand/upgrade-patch-helper-test-module/src/module';
        $command = $this->generateAnalyseCommand(
            $project,
            '--sort-by-type --show-info --show-ignore --vendor-namespaces Ampersand'
            . ' --vendor-namespaces-ignore=' . escapeshellarg('Ampersand\Test\Model,Ampersand\TestVendor\Setup,Ampersand\Test\Plugin\AdobeImsUserProfileVirtual')
            . ' --ignore-info-paths=vendor/magento/,vendor/paypal/,vendor/dotmailer/,vendor/vertex/,vendor/msp/,vendor/amzn/,vendor/klarna/,vendor/yotpo/'
            . ",$module/etc/queue_consumer.xml,$module/etc/schema.graphqls",
            'a'
        );
        exec($command, $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);
        $this->assertReportOutput('/dev/phpunit/functional/expected_output/magentom24nodb-show-info-with-exclusions.out.txt', $output);

        // The schema still has warnings, whereas the queue consumer only had an excluded INFO.
        $patch = $this->fileGetContents("$project/vendor_files_to_check.patch");
        $this->assertStringContainsString("$module/etc/schema.graphqls", $patch);
        $this->assertStringContainsString("$module/etc/indexer.xml", $patch);
        $this->assertStringNotContainsString("$module/Model/InheritedPluginTarget.php", $patch);
        $this->assertStringNotContainsString("$module/etc/queue_consumer.xml", $patch);
        $this->assertStringNotContainsString("$module/Model/SomeClass.php", $patch);
        $this->assertStringNotContainsString("$module/Setup/", $patch);
    }

    /**
     * @group v24nodb
     */
    public function testMagentoTwoFourNoDbShowInfo()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24nodb', '--pad-table-columns 130 --sort-by-type --show-info --show-ignore --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        // We should get the same output regardless of whether we are connected to a DB or not
        $this->assertReportOutput('/dev/phpunit/functional/expected_output/magentom24-show-info.out.txt', $output);
    }

    /**
     * @group v24nodb
     */
    public function testMagentoTwoFourNoDbPhpstormThreewayDiffFlag()
    {
        $this->assertFileExists(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/di.xml', "Magento 2.4 directory is wrong");
        $this->assertFileDoesNotExist(BASE_DIR . '/dev/instances/magentom24nodb/app/etc/env.php', "Magento 2.4 is installed when it shouldnt be");

        exec($this->generateAnalyseCommand('/dev/instances/../instances/magentom24nodb', '--pad-table-columns 130 --phpstorm-threeway-diff-commands --sort-by-type --vendor-namespaces Ampersand'), $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom24nodb-threeway-diff.out.txt',
            $output
        );
    }

    /**
     * @link https://github.com/AmpersandHQ/ampersand-magento2-upgrade-patch-helper/pull/67#issuecomment-1238978463
     *
     * @group v24nodb
     */
    public function testConsumersChangedDiff()
    {
        $command = $this->generateAnalyseCommand(
            '/dev/instances/magentom24nodb',
            '--show-info --sort-by-type --pad-table-columns 100 --filter vendor/magento/module-sales-rule/etc/queue_consumer.xml'
        );
        exec($command, $output, $return);
        $this->assertEquals(0, $return, "The return code of the command was not zero");

        $lastLine = array_pop($output);
        $this->assertStringStartsWith('You should review the above', $lastLine);

        $output = implode(PHP_EOL, $output);

        $this->assertReportOutput(
            '/dev/phpunit/functional/expected_output/magentom24nodb-changed-consumers.out.txt',
            $output
        );
    }

    /**
     * @param string $expectedOutputFilepath
     * @param string $output
     * @return void
     */
    private function assertReportOutput($expectedOutputFilepath, $output)
    {
        $expectedOutput = $this->normaliseReportOutput($this->fileGetContents($expectedOutputFilepath));
        $actualOutput = $this->normaliseReportOutput($output);
        if ($expectedOutput === $actualOutput) {
            return;
        }

        $actualOutputDirectory = BASE_DIR . '/dev/phpunit/functional/actual_output';
        if (!is_dir($actualOutputDirectory)) {
            mkdir($actualOutputDirectory, 0777, true);
        }
        $actualOutputPath = $actualOutputDirectory . '/' . basename($expectedOutputFilepath) . '.actual';
        file_put_contents($actualOutputPath, $output);

        $diff = (new \SebastianBergmann\Diff\Differ("--- Expected report output\n+++ Actual report output\n"))
            ->diff($expectedOutput, $actualOutput);

        $this->fail(
            "Report output did not match. Actual output saved to $actualOutputPath" . PHP_EOL . PHP_EOL . $diff
        );
    }

    private function normaliseReportOutput($output)
    {
        $lines = array_filter(explode(PHP_EOL, $output), function ($line) {
            return strpos($line, 'For docs on each check see') !== 0;
        });
        foreach ($lines as $key => $line) {
            if (str_starts_with($line, '|')) {
                $lines[$key] = preg_replace('/ +\|/', ' |', $line);
            } elseif (preg_match('/^\+(?:-+\+)+$/', $line)) {
                $lines[$key] = preg_replace('/-+/', '-', $line);
            }
        }
        return trim(implode(PHP_EOL, $lines));
    }

    /**
     * @param $filepath
     * @return string
     */
    private function fileGetContents($filepath)
    {
        return \trim(\file_get_contents(BASE_DIR . $filepath));
    }
}
