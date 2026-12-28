<?php
namespace Example\Removed\Model;

/** Like Magento\UrlRewrite\Model\StorageInterface, with one unavailable dependency. */
interface StorageInterface extends FinderInterface, \Missing\Module\Contract, PersistInterface
{
}
