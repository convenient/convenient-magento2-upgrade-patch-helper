<?php

namespace Ampersand\AuditCustom\Model;

use Ampersand\AuditSource\Api\LabelInterface;

class Label implements LabelInterface
{
    /**
     * @return string
     */
    public function getLabel()
    {
        return 'Store label';
    }
}
