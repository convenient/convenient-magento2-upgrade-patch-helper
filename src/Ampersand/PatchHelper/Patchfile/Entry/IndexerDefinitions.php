<?php

namespace Ampersand\PatchHelper\Patchfile\Entry;

class IndexerDefinitions
{
    private const CHILD_IDENTITIES = [
        'title' => '',
        'description' => '',
        'saveHandler' => '',
        'structure' => '',
        'fieldset' => 'name',
        'field' => 'name',
        'reference' => 'fieldset',
        'filter' => '',
        'dependencies' => '',
        'indexer' => 'id',
    ];

    /** @var string */
    private $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /** @return array<int|string, array{label: string, value: mixed[]}> */
    public function getDefinitions(string $file)
    {
        $filepath = $this->directory . DIRECTORY_SEPARATOR . $file;
        if (!str_ends_with($file, '/etc/indexer.xml') || !is_file($filepath)) {
            return [];
        }

        $previousUseInternalErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_file($filepath, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($xml === false) {
                throw new \InvalidArgumentException("Unable to parse indexer.xml: $file");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        $definitions = [];
        if ($xml->getName() === 'config') {
            foreach ($xml->indexer as $indexer) {
                $id = (string)$indexer['id'];
                if ($id !== '') {
                    $value = $this->normalise($indexer);
                    recur_ksort($value);
                    $definitions[$id] = ['label' => $id, 'value' => $value];
                }
            }
        }
        return $definitions;
    }

    /** @return mixed[] */
    private function normalise(\SimpleXMLElement $node): array
    {
        $attributes = [];
        foreach ($node->attributes() as $name => $value) {
            if ($name !== 'translate') {
                $attributes[$name] = (string)$value;
            }
        }
        // Read the field type by namespace URI, as convertField() does in
        // ./vendor/magento/framework/Indexer/Config/Converter.php, so the XML prefix can vary.
        $type = $node->attributes('http://www.w3.org/2001/XMLSchema-instance')['type'] ?? null;
        if ($type !== null) {
            $attributes['xsi:type'] = (string)$type;
        }

        $children = [];
        foreach ($node->children() as $child) {
            $name = $child->getName();
            $identity = self::CHILD_IDENTITIES[$name] ?? null;
            if ($identity === null) {
                continue;
            }
            $key = $identity === '' ? '' : (string)$child[$identity];
            $children[$name][$key] = $this->normalise($child);
        }

        return [$attributes, $children, trim((string)$node)];
    }
}
