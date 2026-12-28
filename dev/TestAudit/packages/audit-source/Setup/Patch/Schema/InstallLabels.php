<?php

namespace Ampersand\AuditSource\Setup\Patch\Schema;

use Magento\Framework\Setup\Patch\SchemaPatchInterface;

class InstallLabels implements SchemaPatchInterface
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
