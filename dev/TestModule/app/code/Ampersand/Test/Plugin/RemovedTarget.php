<?php

namespace Ampersand\Test\Plugin;

class RemovedTarget
{
    public function beforeExecute($subject)
    {
    }

    /** None of the deleted targets had this method, so only beforeExecute should appear in the report. */
    public function beforeMissingMethod($subject)
    {
    }
}
