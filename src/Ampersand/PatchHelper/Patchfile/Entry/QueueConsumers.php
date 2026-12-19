<?php

namespace Ampersand\PatchHelper\Patchfile\Entry;

class QueueConsumers
{
    /** @var string */
    private $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /** @return array<int|string, array<string, string>> */
    public function getDefinitions(string $file): array
    {
        $filepath = $this->directory . DIRECTORY_SEPARATOR . $file;
        if (!str_ends_with($file, '/etc/queue_consumer.xml') || !is_file($filepath)) {
            return [];
        }

        $previousUseInternalErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_file($filepath, \SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                throw new \InvalidArgumentException("Unable to parse queue_consumer.xml: $file");
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        $consumers = [];
        foreach ($xml->consumer as $consumer) {
            $name = (string)$consumer['name'];
            if ($name === '') {
                continue;
            }
            $attributes = [];
            foreach ($consumer->attributes() as $attribute => $value) {
                $attributes[$attribute] = (string)$value;
            }
            ksort($attributes);
            $consumers[$name] = $attributes;
        }
        return $consumers;
    }
}
