<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;
use GraphQL\Language\Parser;

class GraphQLSchema extends AbstractCheck
{
    private const TYPES = [
        'Query' => [
            'added' => Checks::TYPE_GRAPHQL_QUERY_ADDED,
            'removed' => Checks::TYPE_GRAPHQL_QUERY_REMOVED,
            'changed' => Checks::TYPE_GRAPHQL_QUERY_CHANGED,
            'target' => Checks::TYPE_GRAPHQL_QUERY_TARGET_CHANGED
        ],
        'Mutation' => [
            'added' => Checks::TYPE_GRAPHQL_MUTATION_ADDED,
            'removed' => Checks::TYPE_GRAPHQL_MUTATION_REMOVED,
            'changed' => Checks::TYPE_GRAPHQL_MUTATION_CHANGED,
            'target' => Checks::TYPE_GRAPHQL_MUTATION_TARGET_CHANGED
        ],
        'Type' => [
            'added' => Checks::TYPE_GRAPHQL_TYPE_FIELD_ADDED,
            'removed' => Checks::TYPE_GRAPHQL_TYPE_FIELD_REMOVED,
            'changed' => Checks::TYPE_GRAPHQL_TYPE_FIELD_CHANGED,
            'target' => Checks::TYPE_GRAPHQL_TYPE_FIELD_TARGET_CHANGED
        ],
    ];

    /** @var array<string, string[]|null> */
    private $originalFields = [];

    /**
     * @return bool
     */
    public function canCheck()
    {
        return str_ends_with($this->patchEntry->getPath(), '/etc/schema.graphqls')
            || str_ends_with($this->patchEntry->getOriginalPath(), '/etc/schema.graphqls');
    }

    /**
     * @return void
     */
    public function check()
    {
        if (!class_exists(Parser::class)) {
            throw new \InvalidArgumentException(
                'GraphQL parser is unavailable; GraphQL schema check skipped'
            );
        }

        try {
            $vendorFile = $this->patchEntry->getPath();
            $originalDefinitions = $this->patchEntry->getGraphQLSchemaDefinitionsFromOriginalFile();
            $newDefinitions = $this->patchEntry->getGraphQLSchemaDefinitionsFromNewFile();

            foreach ($originalDefinitions as $identity => $definition) {
                $label = $definition['label'];
                $kind = explode(' ', $label, 2)[0];
                if (!isset($newDefinitions[$identity])) {
                    $this->infos[self::TYPES[$kind]['removed']][$label] = $label;
                    continue;
                }
                if ($newDefinitions[$identity]['value'] !== $definition['value']) {
                    $this->infos[self::TYPES[$kind]['changed']][$label] = $label;
                }
            }

            foreach ($newDefinitions as $identity => $definition) {
                if (isset($originalDefinitions[$identity])) {
                    continue;
                }
                $label = $definition['label'];
                $kind = explode(' ', $label, 2)[0];
                $this->infos[self::TYPES[$kind]['added']][$label] = $label;
            }

            $rootFieldDefinitions = $this->m2->getGraphQlRootFieldDefinitions();
            $isMagento = str_starts_with($vendorFile, 'vendor/magento/');
            foreach (Checks::$graphQlTypes as $graphQlType) {
                if (empty($this->infos[$graphQlType])) {
                    continue;
                }
                foreach ($this->infos[$graphQlType] as $identity) {
                    $contributingFiles = $rootFieldDefinitions[$identity] ?? [];
                    $removed = !isset($newDefinitions[$identity]) && !in_array($vendorFile, $contributingFiles, true);
                    foreach (array_diff($contributingFiles, [$vendorFile]) as $otherFile) {
                        if (!$isMagento) {
                            $this->warnings[$graphQlType][] = "$otherFile ($identity)";
                            unset($this->infos[$graphQlType][$identity]);
                            continue;
                        }
                        if (str_starts_with($otherFile, 'vendor/magento/')) {
                            continue;
                        }
                        if ($removed && $this->isNewContributor($otherFile, $identity)) {
                            continue;
                        }
                        $kind = explode(' ', $identity, 2)[0];
                        $this->warnings[self::TYPES[$kind]['target']][] = "$otherFile ($identity)";
                    }
                }
            }
            foreach (Checks::$graphQlTypes as $graphQlType) {
                if (empty($this->infos[$graphQlType])) {
                    unset($this->infos[$graphQlType]);
                }
            }
        } catch (\Throwable $throwable) {
            throw new \InvalidArgumentException('etc/schema.graphqls not parseable: ' . $throwable->getMessage());
        }
    }

    // A replacement package (e.g. PayPal taking over createBraintreeClientToken) did not overlap Magento.
    private function isNewContributor(string $file, string $identity): bool
    {
        if (!str_starts_with($file, 'vendor/')) {
            return false;
        }
        if (!array_key_exists($file, $this->originalFields)) {
            try {
                $this->originalFields[$file] = $this->patchEntry->getOriginalGraphQLFieldNames($file);
            } catch (\RuntimeException $error) {
                // Keep the warning if the original schema cannot rule out an existing overlap.
                $this->patchEntry->addDiagnostic($error->getMessage());
                $this->originalFields[$file] = null;
            }
        }
        $fields = $this->originalFields[$file];
        return $fields !== null && !in_array($identity, $fields, true);
    }
}
