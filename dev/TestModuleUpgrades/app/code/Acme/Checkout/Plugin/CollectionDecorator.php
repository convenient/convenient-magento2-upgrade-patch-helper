<?php

namespace Acme\Checkout\Plugin;

use Magento\Sales\Model\ResourceModel\Order\Collection;

class CollectionDecorator
{
    public function afterGetItems(Collection $subject, array $result): array
    {
        return $result;
    }
}
