<?php

namespace Magento\Framework\App;

class Area
{
    public const AREA_FRONTEND = 'frontend';
    public const AREA_ADMINHTML = 'adminhtml';
}

interface ActionInterface
{
    public function execute();
}

namespace Magento\AdobeIms\Controller\Account;

class Index implements \Magento\Framework\App\ActionInterface
{
    public function execute()
    {
    }
}

namespace Magento\AdobeIms\Controller\Product\Compare;

class Add implements \Magento\Framework\App\ActionInterface
{
    public function execute()
    {
    }
}

namespace Magento\AdobeIms\Controller\Adminhtml\Account;

class Index implements \Magento\Framework\App\ActionInterface
{
    public function execute()
    {
    }
}

namespace Acme\Checkout\Plugin;

class Storefront
{
    public function beforeExecute($subject)
    {
    }
}

class Admin
{
    public function afterExecute($subject, $result)
    {
        return $result;
    }
}

class Shared
{
    public function aroundExecute($subject, callable $proceed)
    {
        return $proceed();
    }
}
