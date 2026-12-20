<?php
namespace Example\Removed\Model;

use Example\Api\Contract as ParentContract;

/** The plugin is declared on the interface alone. */
class InheritedTarget implements ParentContract
{
    public function getUpdatedAt() {}
    final public function finalMethod() {}
    public static function staticMethod() {}
    protected function protectedMethod() {}
}
