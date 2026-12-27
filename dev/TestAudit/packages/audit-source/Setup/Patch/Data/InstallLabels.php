<?php

namespace Ampersand\AuditSource\Setup\Patch\Data;

use Magento\Framework\Setup\Patch\DataPatchInterface;

class InstallLabels implements DataPatchInterface
{
    /**
     * @return string[]
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function getAliases()
    {
        return [];
    }

    /**
     * @return $this
     */
    public function apply()
    {
        return $this;
    }
}
