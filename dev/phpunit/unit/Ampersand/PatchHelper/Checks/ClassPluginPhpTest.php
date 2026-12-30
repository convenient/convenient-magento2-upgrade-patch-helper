<?php

use Ampersand\PatchHelper\Checks\ClassPluginPhp;
use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Patchfile\Entry\InterceptablePhpFunctions;
use Ampersand\PatchHelper\Patchfile\Reader;
use Ampersand\PatchHelper\Service\GetAppCodePathFromVendorPath;

class ClassPluginPhpTest extends \PHPUnit\Framework\TestCase
{
    private string $testResourcesDir = BASE_DIR . '/dev/phpunit/unit/resources/checks/ClassPluginPhp/';

    /** @var Magento2Instance|\PHPUnit\Framework\MockObject\MockObject */
    private $m2;

    protected function setUp(): void
    {
        // Ensure we have some fake preferences with a filepath
        require $this->testResourcesDir . 'Plugins.php';

        $this->m2 = $this->getMockBuilder(Magento2Instance::class)
            ->disableOriginalConstructor()
            ->getMock();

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
                    'vendor/magento/module-adobe-ims/' => 'Magento_AdobeIms'
                ]
            );
    }

    /**
     *
     */
    public function testClassPlugins()
    {
        $this->m2->expects($this->any())
            ->method('getAreaConfig')
            ->willReturn(
                [
                    'frontend' => [
                        'somePluginClass' => [
                            'type' => 'Some_Plugin_Class'
                        ],
                        'Magento\AdobeIms\Model\UserProfile' => [
                            'plugins' => [
                                [
                                    'disabled' => false,
                                    'instance' => 'somePluginClass'
                                ]
                            ]
                        ]
                    ],
                    'adminhtml' => [
                        'Magento\AdobeIms\Model\UserProfile' => [
                            'plugins' => [
                                [
                                    'disabled' => false,
                                    'instance' => 'Some_Admin_Plugin_Class'
                                ]
                            ]
                        ]
                    ],
                ]
            );

        $reader = new Reader(
            $this->testResourcesDir . 'vendor.patch'
        );

        $entries = $reader->getFiles();
        $this->assertNotEmpty($entries, 'We should have a patch file to read');

        $entry = $entries[0];

        $appCodeGetter = new GetAppCodePathFromVendorPath($this->m2);
        $appCodeFilePath = $appCodeGetter->getAppCodePathFromVendorPath($entry);
        $this->assertEquals(
            'app/code/Magento/AdobeIms/Model/UserProfile.php',
            $appCodeFilePath
        );

        $warnings = $infos = $ignored = [];

        $check = new ClassPluginPhp($this->m2, $entry, $appCodeFilePath, $warnings, $infos, $ignored, []);
        $this->assertTrue($check->canCheck(), 'Check should be checkable');
        $check->check();

        $this->assertEmpty($ignored, 'We should have no ignore level items');
        $this->assertEmpty($infos, 'We should have no info level items');
        $this->assertNotEmpty($warnings, 'We should have a warning');
        $expectedWarnings = [
            'Plugin' => [
                'Some_Plugin_Class::beforeGetUpdatedAt',
                'Some_Plugin_Class::afterGetUpdatedAt',
                'Some_Plugin_Class::aroundGetUpdatedAt',
                'Some_Admin_Plugin_Class::beforeGetUpdatedAt',
                'Some_Admin_Plugin_Class::afterGetUpdatedAt',
                'Some_Admin_Plugin_Class::aroundGetUpdatedAt',
            ]
        ];
        $this->assertEquals($expectedWarnings, $warnings);
    }

    /**
     *
     */
    public function testClassPluginsOnDeletedClass()
    {
        $this->m2->expects($this->any())
            ->method('getAreaConfig')
            ->willReturn(
                [
                    'frontend' => [
                        'somePluginClassOnDeleteTarget' => [
                            'type' => 'Some_Plugin_Class_On_Delete_Target'
                        ],
                        'Magento\AdobeIms\Model\FunBusinessLogic' => [
                            'plugins' => [
                                ['instance' => 'UnresolvedTestPlugin'],
                                [
                                    'disabled' => false,
                                    'instance' => 'somePluginClassOnDeleteTarget'
                                ]
                            ]
                        ]
                    ],
                    'adminhtml' => [
                        'Magento\AdobeIms\Model\FunBusinessLogic' => [
                            'plugins' => [
                                [
                                    'disabled' => false,
                                    'instance' => 'Some_Plugin_Class_On_Delete_Target'
                                ]
                            ]
                        ]
                    ],
                ]
            );

        $reader = new Reader(
            $this->testResourcesDir . 'vendor.patch'
        );

        $entries = $reader->getFiles();
        $this->assertNotEmpty($entries, 'We should have a patch file to read');

        $entry = $entries[1]; // Second part of the patchfile

        $appCodeGetter = new GetAppCodePathFromVendorPath($this->m2);
        $appCodeFilePath = $appCodeGetter->getAppCodePathFromVendorPath($entry);
        $this->assertEquals(
            'app/code/Magento/AdobeIms/Model/FunBusinessLogic.php',
            $appCodeFilePath
        );

        $warnings = $infos = $ignored = [];

        $check = new ClassPluginPhp($this->m2, $entry, $appCodeFilePath, $warnings, $infos, $ignored, []);
        $this->assertTrue($check->canCheck(), 'Check should be checkable');
        $check->check();

        $this->assertEmpty($ignored, 'We should have no ignore level items');
        $this->assertEmpty($infos, 'We should have no info level items');
        $this->assertNotEmpty($warnings, 'We should have a warning');
        $expectedWarnings = [
            'Plugin Disabled' => [
                'Some_Plugin_Class_On_Delete_Target::beforeGetUpdatedAt',
                'Some_Plugin_Class_On_Delete_Target::afterGetUpdatedAt',
                'Some_Plugin_Class_On_Delete_Target::aroundGetUpdatedAt',
            ]
        ];
        $this->assertEquals($expectedWarnings, $warnings);
        $this->assertSame([
            'Could not inspect plugin UnresolvedTestPlugin for Magento\AdobeIms\Model\FunBusinessLogic: '
                . 'class could not be loaded.',
        ], $entry->getDiagnostics());
    }

    /**
     *
     */
    public function testClassPluginsOnCreatedClass()
    {
        $this->m2->expects($this->any())
            ->method('getAreaConfig')
            ->willReturn(
                [
                    'global' => [
                        'Magento\AdobeIms\Model\BusinessLogicInterface' => [
                            'plugins' => ['shared' => ['instance' => 'Some_Plugin_Class_On_Created_Target']],
                        ],
                    ],
                    'frontend' => [
                        'somePluginClassOnDeleteTarget' => [
                            'type' => 'Some_Plugin_Class_On_Created_Target'
                        ],
                        'Magento\AdobeIms\Model\NewBusinessLogic' => [
                            'plugins' => [
                                [
                                    'disabled' => false,
                                    'instance' => 'somePluginClassOnDeleteTarget'
                                ]
                            ]
                        ]
                    ],
                    'adminhtml' => [
                        'Magento\AdobeIms\Model\NewBusinessLogic' => [
                            'plugins' => [
                                [
                                    'disabled' => false,
                                    'instance' => 'Some_Plugin_Class_On_Created_Target'
                                ]
                            ]
                        ]
                    ],
                ]
            );

        $reader = new Reader(
            $this->testResourcesDir . 'vendor.patch'
        );

        $entries = $reader->getFiles();
        $this->assertNotEmpty($entries, 'We should have a patch file to read');

        $entry = $entries[2]; // Third part of the patchfile

        $appCodeGetter = new GetAppCodePathFromVendorPath($this->m2);
        $appCodeFilePath = $appCodeGetter->getAppCodePathFromVendorPath($entry);
        $this->assertEquals(
            'app/code/Magento/AdobeIms/Model/NewBusinessLogic.php',
            $appCodeFilePath
        );

        $warnings = $infos = $ignored = [];

        $check = new ClassPluginPhp($this->m2, $entry, $appCodeFilePath, $warnings, $infos, $ignored, []);
        $this->assertTrue($check->canCheck(), 'Check should be checkable');
        $check->check();

        $this->assertEmpty($ignored, 'We should have no ignore level items');
        $this->assertEmpty($infos, 'We should have no info level items');
        $this->assertNotEmpty($warnings, 'We should have a warning');
        $expectedWarnings = [
            'Plugin Enabled' => [
                'Some_Plugin_Class_On_Created_Target::beforeGetUpdatedAt',
                'Some_Plugin_Class_On_Created_Target::afterGetUpdatedAt',
                'Some_Plugin_Class_On_Created_Target::aroundGetUpdatedAt',
            ]
        ];
        $this->assertEquals($expectedWarnings, $warnings);
    }

    /**
     * @testWith ["Account/Index", false]
     *           ["Account/Index", true]
     *           ["Product/Compare/Add", false]
     *           ["Product/Compare/Add", true]
     *           ["Adminhtml/Account/Index", false]
     *           ["Adminhtml/Account/Index", true]
     */
    public function testActionPluginsRespectAreaAndNamedDisables(string $action, bool $added): void
    {
        require_once $this->testResourcesDir . 'Actions.php';
        $target = $added
            ? 'Magento\AdobeIms\Controller\\' . str_replace('/', '\\', $action)
            : \Magento\Framework\App\ActionInterface::class;
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => [$target => ['plugins' => [
                'shared' => ['instance' => 'Acme\Checkout\Plugin\Shared'],
            ]]],
            'frontend' => [$target => ['plugins' => [
                'storefront' => ['instance' => 'Acme\Checkout\Plugin\Storefront'],
            ]]],
            'adminhtml' => [$target => ['plugins' => [
                'shared' => ['disabled' => true],
                'admin' => ['instance' => 'Acme\Checkout\Plugin\Admin'],
            ]]],
        ]);
        $entry = $this->createMock(\Ampersand\PatchHelper\Patchfile\Entry::class);
        $entry->method('getLookupPaths')->willReturnCallback(static function () use ($action) {
            yield "vendor/magento/module-adobe-ims/Controller/$action.php";
        });
        $entry->method('fileWasAdded')->willReturn($added);
        $entry->method('getAffectedInterceptablePhpFunctions')->willReturn(['execute' => 'signature']);
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, ['Acme']))->check();

        $expected = $action === 'Adminhtml/Account/Index' ? ['Acme\Checkout\Plugin\Admin::afterExecute'] : [
            'Acme\Checkout\Plugin\Shared::aroundExecute',
            'Acme\Checkout\Plugin\Storefront::beforeExecute',
        ];
        $this->assertSame([$added ? 'Plugin Enabled' : 'Plugin' => $expected], $warnings);
        $this->assertSame([], $infos);
    }

    public function testCustomAreaPrefixDoesNotImplyStorefront(): void
    {
        require_once $this->testResourcesDir . 'Actions.php';
        $this->m2->method('getAreaConfig')->willReturn([
            'frontend' => [],
            'account' => [
                'instanceTypes' => ['accountPlugin' => 'Acme\Checkout\Plugin\Shared'],
                'Magento\AdobeIms\Controller\Account\Index' => ['plugins' => [
                    'account' => ['instance' => 'accountPlugin'],
                ]],
            ],
        ]);
        $entry = $this->createMock(\Ampersand\PatchHelper\Patchfile\Entry::class);
        $entry->method('getLookupPaths')->willReturnCallback(static function () {
            yield 'vendor/magento/module-adobe-ims/Controller/Account/Index.php';
        });
        $entry->method('fileWasAdded')->willReturn(true);
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, ['Acme']))->check();

        $this->assertSame(['Plugin Enabled' => ['Acme\Checkout\Plugin\Shared::aroundExecute']], $warnings);
    }

    /**
     * @testWith ["ProfileDates"]
     *           ["BusinessLogicInterface"]
     */
    public function testConstructorChangeDoesNotPromoteWhitespaceInAnotherMethod(string $target): void
    {
        require_once $this->testResourcesDir . 'vendor/magento/module-adobe-ims/Model/ProfileDates.php';
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => ["Magento\\AdobeIms\\Model\\$target" => [
                'plugins' => ['dates' => ['instance' => 'Some_Plugin_Class']],
            ]],
        ]);
        $entry = (new Reader($this->testResourcesDir . 'methods.patch'))->getFiles()[0];
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, []))->check();

        $this->assertSame([], $warnings);
        $this->assertSame(['Plugin' => [
            'Some_Plugin_Class::beforeGetUpdatedAt',
            'Some_Plugin_Class::afterGetUpdatedAt',
            'Some_Plugin_Class::aroundGetUpdatedAt',
        ]], $ignored);
    }

    /** A missing parent prevents reflection, but the patch still identifies the changed public method. */
    public function testDirectPluginsSurviveTargetAutoloadFailure(): void
    {
        $target = 'Magento\AdobeIms\Model\UserProfile';
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => [$target => ['plugins' => ['direct' => ['instance' => 'Some_Plugin_Class']]]],
        ]);
        $entry = (new Reader($this->testResourcesDir . 'vendor.patch'))->getFiles()[0];
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        $load = static function ($class) use ($target) {
            if ($class === $target) {
                throw new \Error('Missing parent class');
            }
        };
        spl_autoload_register($load, true, true);
        try {
            (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, []))->check();
        } finally {
            spl_autoload_unregister($load);
        }
        $this->assertSame(["Could not inspect plugin target $target: Missing parent class"], $entry->getDiagnostics());
        $this->assertSame(['Plugin' => [
            'Some_Plugin_Class::beforeGetUpdatedAt',
            'Some_Plugin_Class::afterGetUpdatedAt',
            'Some_Plugin_Class::aroundGetUpdatedAt',
        ]], $warnings);
    }

    /**
     * A missing parent affects coverage only when the inherited plugin is in scope.
     *
     * @testWith ["Some_", true]
     *           ["Other_", false]
     */
    public function testInheritedPluginCoverageWhenTargetCannotLoad(string $namespace, bool $inScope): void
    {
        $target = 'Magento\AdobeIms\Model\BrokenBusinessLogic';
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => ['Magento\AdobeIms\Model\BusinessLogicInterface' => [
                'plugins' => ['inherited' => ['instance' => 'Some_Plugin_Class']],
            ]],
        ]);
        $file = 'vendor/magento/module-adobe-ims/Model/BrokenBusinessLogic.php';
        $entry = new \Ampersand\PatchHelper\Patchfile\Entry($this->testResourcesDir, $file, 'original/' . $file);
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        $load = function ($class) use ($target, $file) {
            if ($class === $target) {
                require $this->testResourcesDir . $file;
            }
        };
        spl_autoload_register($load, true, true);
        try {
            (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, [$namespace]))->check();
        } finally {
            spl_autoload_unregister($load);
        }
        $this->assertSame([], $warnings);
        if (!$inScope) {
            $this->assertSame([], $entry->getDiagnostics());
            return;
        }
        $this->assertCount(1, $entry->getDiagnostics());
        $this->assertStringContainsString("Could not inspect plugin target $target", $entry->getDiagnostics()[0]);
        $this->assertStringContainsString('MissingParent', $entry->getDiagnostics()[0]);
    }

    /** An autoload failure on a new class must not be interpreted as a deletion. */
    public function testUnresolvedAddedTargetDoesNotDisablePlugins(): void
    {
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => [
                'Magento\AdobeIms\Model\MissingTarget' => [
                    'plugins' => ['example' => ['instance' => 'Some_Plugin_Class']],
                ],
            ],
        ]);
        $entry = $this->createMock(\Ampersand\PatchHelper\Patchfile\Entry::class);
        $entry->method('getPath')->willReturn('vendor/magento/module-adobe-ims/Model/MissingTarget.php');
        $entry->method('getLookupPaths')->willReturnCallback(static function () use ($entry) {
            yield $entry->getPath();
        });
        $entry->method('fileWasAdded')->willReturn(true);
        $entry->expects($this->once())->method('addDiagnostic')->with(
            'Could not inspect plugin target Magento\AdobeIms\Model\MissingTarget: class could not be loaded.'
        );
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, []))->check();
        $this->assertSame([], $warnings);
    }

    /**
     * @testWith ["final ", false]
     *           ["", false]
     *           ["", true]
     */
    public function testTraitHooksWhenClassBecomesFinalOrIsRemoved(string $modifier, bool $removed): void
    {
        $target = $removed ? 'FinalBusinessLogic' : 'BusinessLogicInterface';
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => [
                "Magento\\AdobeIms\\Model\\$target" => [
                    'plugins' => ['example' => ['instance' => 'Some_Plugin_Class']],
                ],
            ],
        ]);
        $entry = $this->createMock(\Ampersand\PatchHelper\Patchfile\Entry::class);
        $entry->method('getPath')->willReturn('vendor/magento/module-adobe-ims/Model/FinalBusinessLogic.php');
        $entry->method('getLookupPaths')->willReturnCallback(static function () use ($entry) {
            yield $entry->getPath();
        });
        $entry->method('fileWasRemoved')->willReturn($removed);
        $entry->method('getRemovedPhpTarget')->willReturnCallback(static function (string $class) use ($modifier) {
            $source = str_ends_with($class, '\Timestamps')
                ? '<?php trait Timestamps { public function getUpdatedAt() {} }'
                : "<?php {$modifier}class FinalBusinessLogic implements BusinessLogicInterface { use Timestamps; }";
            return InterceptablePhpFunctions::getDeclaredTarget($source, $class);
        });
        $entry->method('getAffectedInterceptablePhpFunctions')->willReturn(['getupdatedat' => 'signature']);
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, []))->check();
        $this->assertSame($modifier === 'final ' ? [] : ['Plugin Disabled' => [
            'Some_Plugin_Class::beforeGetUpdatedAt',
            'Some_Plugin_Class::afterGetUpdatedAt',
            'Some_Plugin_Class::aroundGetUpdatedAt',
        ]], $warnings);
    }

    /**
     * Neither an upgrade nor an audit should repeat an interface plugin on each implementation.
     *
     * @testWith [true]
     *           [false]
     */
    public function testInheritedPluginOnNewImplementation(bool $audit): void
    {
        $this->m2->method('getAreaConfig')->willReturn([
            'global' => [
                'instanceTypes' => ['virtualPlugin' => 'Some_Plugin_Class_On_Created_Target'],
                'Magento\AdobeIms\Model\BusinessLogicInterface' => [
                    'plugins' => [
                        'missing' => ['instance' => 'UnresolvedTestPlugin'],
                        'inherited' => ['instance' => 'Some_Plugin_Class'],
                        'disabledByTarget' => ['instance' => 'DisabledInheritedPlugin'],
                    ],
                ],
                'Magento\AdobeIms\Model\UpdatedBusinessLogicInterface' => [
                    'plugins' => ['inherited' => ['instance' => 'virtualPlugin']],
                ],
                'Magento\AdobeIms\Model\NewBusinessLogic' => [
                    'plugins' => [
                        'disabled' => ['instance' => 'DisabledTestPlugin', 'disabled' => true],
                        'disabledByTarget' => ['disabled' => true],
                    ],
                ],
            ],
        ]);
        $entry = (new Reader($this->testResourcesDir . 'vendor.patch'))->getFiles()[2];
        if ($audit) {
            $entry = new \Ampersand\PatchHelper\Patchfile\Entry($this->testResourcesDir, $entry->getPath(), '');
        }
        $path = (new GetAppCodePathFromVendorPath($this->m2))->getAppCodePathFromVendorPath($entry);
        $warnings = $infos = $ignored = [];
        (new ClassPluginPhp($this->m2, $entry, $path, $warnings, $infos, $ignored, []))->check();

        $this->assertSame([], $warnings);
        $this->assertSame([], $infos);
        $this->assertSame([], $ignored);
        $this->assertSame([
            'Could not inspect plugin UnresolvedTestPlugin for Magento\AdobeIms\Model\NewBusinessLogic: '
                . 'class could not be loaded.',
        ], $entry->getDiagnostics());
    }
}
