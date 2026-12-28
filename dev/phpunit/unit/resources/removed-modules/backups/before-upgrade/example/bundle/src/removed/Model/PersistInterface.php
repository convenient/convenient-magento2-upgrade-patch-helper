<?php
namespace Example\Removed\Model;

interface PersistInterface extends SharedInterface
{
    public function replace(array $urls);
    public function deleteByData(array $data);
}
