<?php

use Ampersand\PatchHelper\Helper\Magento2Instance;
use Ampersand\PatchHelper\Helper\Magento2Instance\GraphQlSchemaDefinitions;
use Ampersand\PatchHelper\Helper\Magento2Instance\HyvaCmsDefinitions;
use Ampersand\PatchHelper\Helper\Magento2Instance\WebApiRestDefinitions;
use Ampersand\PatchHelper\Helper\PatchOverrideValidator;
use Ampersand\PatchHelper\Patchfile\Entry;

class ContributorIndexingTest extends \PHPUnit\Framework\TestCase
{
    /** Boot and patch validation encounter the same invalid file independently. */
    public function testParserFailuresMatchBootDiagnostics(): void
    {
        foreach (['WebApiRestXml' => 'webapi.xml', 'GraphQLSchema' => 'schema.graphqls'] as $check => $name) {
            $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/' . $check;
            $file = "vendor/magento/module-invalid/etc/$name";
            $index = $name === 'webapi.xml'
                ? new WebApiRestDefinitions($root, ["$root/$file"])
                : new GraphQlSchemaDefinitions($root, ["$root/$file"]);
            $bootError = $index->prepare()[0];
            $this->assertStringContainsString($file, $bootError->getMessage());

            $entry = new Entry($root, $file, "vendor_orig/magento/module-invalid/etc/$name");
            $magento = $this->createMock(Magento2Instance::class);
            (new PatchOverrideValidator($magento, $entry, "app/code/Magento/Invalid/etc/$name", []))->validate();
            $this->assertSame([$bootError->getMessage()], $entry->getDiagnostics());
        }
    }

    /** Magento indexes absolute paths while analyse also accepts relative project paths. */
    public function testHyvaParserFailuresMatchBootDiagnostics(): void
    {
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/HyvaCmsJson';
        foreach (['invalid-component' => 'components.json', 'invalid-fragment' => 'fields.json'] as $dir => $name) {
            $module = "vendor/example/$dir";
            $file = "$module/etc/hyva_cms/$name";
            try {
                (new HyvaCmsDefinitions($root, [$module => 'Example_Invalid']))->prepare();
                $this->fail("Expected a parse failure for $file");
            } catch (\RuntimeException $error) {
                $message = $error->getMessage();
                $this->assertStringContainsString($file, $message);
            }
            $magento = $this->createMock(Magento2Instance::class);
            $magento->method('getHyvaCmsIncludePaths')->willReturn(["Example_Invalid::etc/hyva_cms/$name" => $file]);
            $entry = new Entry("$root/.", $file, "vendor_orig/example/$dir/etc/hyva_cms/$name");
            (new PatchOverrideValidator($magento, $entry, "app/code/Example/Invalid/etc/hyva_cms/$name", []))->validate();
            $this->assertSame([$message], $entry->getDiagnostics());
        }
    }

    public function testRestIndexRetainsValidFilesOnBothSidesOfMalformedFile()
    {
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/WebApiRestXml';
        $first = 'vendor/magento/module-added/etc/webapi.xml';
        $invalid = 'vendor/magento/module-invalid/etc/webapi.xml';
        $last = 'vendor/example/module-third-party-added/etc/webapi.xml';
        $definitions = new WebApiRestDefinitions($root, ["$root/$first", "$root/$invalid", "$root/$last"]);

        $errors = $definitions->prepare();

        $this->assertSame([
            'GET /V1/added-file' => [$first],
            'POST /V1/third-party-added' => [$last]
        ], $definitions->getRouteDefinitions());
        $this->assertCount(1, $errors);
        $this->assertStringContainsString($invalid, $errors[0]->getMessage());
        $this->assertStringContainsString('Unable to parse XML', $errors[0]->getMessage());
        $this->assertInstanceOf(\InvalidArgumentException::class, $errors[0]->getPrevious());
    }

    public function testGraphQlIndexesObjectFieldsFromDeclarationsAndExtensions(): void
    {
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/GraphQLSchema';
        $base = 'vendor/magento/module-sample/etc/schema.graphqls';
        $extension = 'vendor/thirdparty/module-type-extension/etc/schema.graphqls';
        $definitions = new GraphQlSchemaDefinitions($root, ["$root/$base", "$root/$extension"]);
        $this->assertSame([], $definitions->prepare());
        $fields = $definitions->getRootFieldDefinitions();
        $this->assertSame([$base], $fields['Type SupportingType.supporting']);
        $this->assertSame([$extension], $fields['Type StoreConfig.featureStatus']);
    }

    public function testGraphQlIndexRetainsValidFilesOnBothSidesOfMalformedFile()
    {
        $root = BASE_DIR . '/dev/phpunit/unit/resources/checks/GraphQLSchema';
        $first = 'vendor/magento/module-added/etc/schema.graphqls';
        $invalid = 'vendor/magento/module-invalid/etc/schema.graphqls';
        $last = 'vendor/magento/module-partial/etc/schema.graphqls';
        $definitions = new GraphQlSchemaDefinitions($root, ["$root/$first", "$root/$invalid", "$root/$last"]);

        $errors = $definitions->prepare();

        $this->assertSame([
            'Query addedFile' => [$first],
            'Query partial' => [$last]
        ], $definitions->getRootFieldDefinitions());
        $this->assertCount(1, $errors);
        $this->assertStringContainsString($invalid, $errors[0]->getMessage());
        $this->assertStringContainsString('Unable to parse', $errors[0]->getMessage());
        $this->assertInstanceOf(\RuntimeException::class, $errors[0]->getPrevious());
    }
}
