<?php

namespace Acme\Checkout\Plugin;

use Mollie\Payment\Plugin\Quote\Api\LimitMethodsForRecurringPayments;

class RecurringPaymentFilter
{
    // Only the array_filter closure inside Mollie's afterGetList() changes in 3.4.2.
    public function afterAfterGetList(LimitMethodsForRecurringPayments $subject, array $result): array
    {
        return $result;
    }
}
