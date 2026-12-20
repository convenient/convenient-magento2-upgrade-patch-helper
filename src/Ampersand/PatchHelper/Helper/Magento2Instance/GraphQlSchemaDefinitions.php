<?php

namespace Ampersand\PatchHelper\Helper\Magento2Instance;

use Ampersand\PatchHelper\Patchfile\Entry as PatchEntry;
use Ampersand\PatchHelper\Patchfile\Entry\GraphQLSchemaDefinitions as PatchGraphQlSchemaDefinitions;

class GraphQlSchemaDefinitions
{
    /** @var string */
    private $rootDir;

    /** @var string[] */
    private $schemaFiles;

    /** @var array<string, array<int, string>> */
    private $rootFieldDefinitions = [];

    /**
     * @param string $rootDir
     * @param string[] $schemaFiles
     */
    public function __construct(string $rootDir, array $schemaFiles)
    {
        $this->rootDir = $rootDir;
        $this->schemaFiles = $schemaFiles;
    }

    /**
     * Prepare a map of GraphQL field identities to every schema.graphqls that contributes to them.
     *
     * @return \Throwable[] Failures for individual files; valid contributors are retained.
     */
    public function prepare()
    {
        $errors = [];
        $graphQlDefinitions = new PatchGraphQlSchemaDefinitions('');
        foreach ($this->schemaFiles as $schemaFile) {
            try {
                $relativeFile = sanitize_filepath($this->rootDir, $schemaFile);
                foreach ($graphQlDefinitions->getFieldNamesFromFilepath($schemaFile) as $identity) {
                    $this->rootFieldDefinitions[$identity][] = $relativeFile;
                }
            } catch (\Throwable $throwable) {
                $errors[] = PatchEntry::createDiagnosticException($schemaFile, $throwable);
            }
        }
        unset($graphQlDefinitions, $schemaFile, $relativeFile, $identity);

        ksort($this->rootFieldDefinitions);
        foreach ($this->rootFieldDefinitions as &$files) {
            $files = array_values(array_unique($files));
            sort($files);
        }
        unset($files);
        return $errors;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getRootFieldDefinitions()
    {
        return $this->rootFieldDefinitions;
    }
}
