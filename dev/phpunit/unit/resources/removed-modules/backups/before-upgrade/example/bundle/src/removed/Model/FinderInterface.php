<?php
namespace Example\Removed\Model;

interface FinderInterface extends SharedInterface
{
    public function findOneByData(array $data);
}
