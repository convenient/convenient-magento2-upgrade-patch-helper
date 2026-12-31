<?php

namespace Acme\Checkout\Plugin;

use Magento\Framework\App\Action\AbstractAction;
use Magento\Framework\App\RequestInterface;

class AdminRequestTracker
{
    public function beforeDispatch(AbstractAction $subject, RequestInterface $request): array
    {
        return [$request];
    }
}
