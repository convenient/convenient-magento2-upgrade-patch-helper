<?php

namespace Ampersand\Removed\Model;

/** Only the parent has a plugin declaration in Ampersand_Test. */
class InheritedTarget extends Target
{
    /** The original public override was intercepted by RemovedTarget::beforeExecute(). */
    public function execute()
    {
        parent::execute();
    }
}
