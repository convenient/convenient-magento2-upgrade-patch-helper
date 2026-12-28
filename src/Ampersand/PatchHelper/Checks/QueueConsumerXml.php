<?php

namespace Ampersand\PatchHelper\Checks;

use Ampersand\PatchHelper\Checks;

class QueueConsumerXml extends AbstractCheck
{
    /**
     * @return bool
     */
    public function canCheck()
    {
        return str_ends_with($this->patchEntry->getPath(), '/etc/queue_consumer.xml')
            || str_ends_with($this->patchEntry->getOriginalPath(), '/etc/queue_consumer.xml');
    }

    /**
     * Add INFO notices when queue consumers are added / removed / changed
     *
     * @return void
     */
    public function check()
    {
        $original = $this->patchEntry->getQueueConsumerDefinitionsFromOriginalFile();
        $current = $this->patchEntry->getQueueConsumerDefinitionsFromNewFile();

        foreach ($current as $consumerName => $definition) {
            if (!isset($original[$consumerName])) {
                $this->infos[Checks::TYPE_QUEUE_CONSUMER_ADDED][$consumerName] = $definition['name'];
            }
        }

        foreach ($original as $consumerName => $definition) {
            if (!isset($current[$consumerName])) {
                $this->infos[Checks::TYPE_QUEUE_CONSUMER_REMOVED][$consumerName] = $definition['name'];
            } elseif ($definition !== $current[$consumerName]) {
                $this->infos[Checks::TYPE_QUEUE_CONSUMER_CHANGED][$consumerName] = $definition['name'];
            }
        }
    }
}
