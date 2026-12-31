<?php

namespace Acme\Checkout\Plugin;

use Magento\Quote\Api\Data\CartInterface;
use Mollie\Api\MollieApiClient;
use Mollie\Payment\Model\MollieConfigProvider;

class PaymentMethodFilter
{
    public function beforeGetActiveMethods(
        MollieConfigProvider $subject,
        MollieApiClient $mollieApi,
        ?CartInterface $cart = null
    ): void {
        // Keep the 2.32.4 signature. Mollie 3.4.2 no longer passes the API client.
    }
}
