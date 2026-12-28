<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class IndexerXml extends AbstractCheck
{
    public function canCheck(): bool
    {
        return str_ends_with($this->patchEntry->getPath(), '/etc/indexer.xml')
            || str_ends_with($this->patchEntry->getOriginalPath(), '/etc/indexer.xml');
    }

    public function check(): void
    {
        $original = $this->patchEntry->getIndexerDefinitionsFromOriginalFile();
        $current = $this->patchEntry->getIndexerDefinitionsFromNewFile();

        foreach ($current as $indexerId => $definition) {
            if (!isset($original[$indexerId])) {
                $this->infos[Checks::TYPE_INDEXER_ADDED][$indexerId] = $definition['label'];
            }
        }

        foreach ($original as $indexerId => $definition) {
            if (!isset($current[$indexerId])) {
                $this->infos[Checks::TYPE_INDEXER_REMOVED][$indexerId] = $definition['label'];
            } elseif ($definition['value'] !== $current[$indexerId]['value']) {
                $this->infos[Checks::TYPE_INDEXER_CHANGED][$indexerId] = $definition['label'];
            }
        }
    }
}
