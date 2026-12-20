<?php

namespace Ampersand\PatchHelper\Patchfile\Entry;

class DatabaseTableDefinitions
{
    /** @var string */
    private $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getDefinitions(string $file)
    {
        if (pathinfo($file, PATHINFO_BASENAME) !== 'db_schema.xml') {
            return [];
        }

        $filepath = realpath($this->directory . DIRECTORY_SEPARATOR . $file);
        if (!is_file($filepath)) {
            return [];
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_file($filepath, \SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                $error = libxml_get_last_error();
                $reason = $error ? "line $error->line: " . trim($error->message) : 'invalid XML';
                throw new \InvalidArgumentException("$file: $reason");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $tables = [];
        foreach ($xml->table as $table) {
            $tableName = (string)$table['name'];
            $tableDefinition = $this->getDefinition($table);
            recur_ksort($tableDefinition);
            $tables[$tableName] = $tableDefinition;
            $tables[$tableName]['amp_upgrade_hash'] = md5(serialize($tableDefinition));
        }
        return $tables;
    }

    /** @return array<string, mixed> */
    private function getDefinition(\SimpleXMLElement $node): array
    {
        $definition = [];
        foreach ($node->attributes() as $name => $value) {
            $definition['@attributes'][$name] = (string)$value;
        }
        // Magento maps xsi:type to the column or constraint type. See interpretAttributes() in
        // ./vendor/magento/framework/Setup/Declaration/Schema/Config/Converter.php.
        // SimpleXML skips namespaced attributes unless we request their namespace explicitly.
        $type = $node->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'] ?? null;
        if ($type !== null) {
            $definition['@attributes']['xsi:type'] = (string)$type;
        }
        foreach ($node->children() as $child) {
            $definition[$child->getName()][] = $this->getDefinition($child);
        }
        return $definition;
    }
}
