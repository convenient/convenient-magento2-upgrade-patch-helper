<?php
namespace Ampersand\TestVendor\Plugin;

class PaymentIframe
{
    // Only the removed Authorize.Net iframe exposed getHelper().
    public function beforeGetHelper($subject, $area)
    {
    }
}
