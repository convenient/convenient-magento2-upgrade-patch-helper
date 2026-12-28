<?php

namespace Ampersand\AuditCustom\Plugin;

use Ampersand\AuditSource\Api\LabelInterface;

class LabelPlugin
{
    /**
     * @param LabelInterface $subject
     * @param string $result
     * @return string
     */
    public function afterGetLabel(LabelInterface $subject, string $result): string
    {
        return strtoupper($result);
    }
}
