<?php

namespace Acme\Checkout\Plugin;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class ConfigFieldHint
{
    public function afterRender(Field $subject, string $result, AbstractElement $element): string
    {
        return $result;
    }
}
