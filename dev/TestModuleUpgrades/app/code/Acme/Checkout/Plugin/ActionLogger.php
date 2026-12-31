<?php

namespace Acme\Checkout\Plugin;

use Magento\Framework\App\ActionInterface;

class ActionLogger
{
    public function beforeExecute(ActionInterface $subject): void
    {
        // Leave logging disabled in the fixture.
    }
}
