<?php

namespace Acme\Checkout\Plugin;

use Magento\Backend\Block\Widget\Grid\Column;

class GridFilterPlaceholder
{
    public function afterGetFilterHtml(Column $subject, ?string $result): ?string
    {
        return $result;
    }
}
