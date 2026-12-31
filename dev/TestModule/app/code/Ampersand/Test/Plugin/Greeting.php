<?php
namespace Ampersand\Test\Plugin;

class Greeting
{
    public function beforeHello($subject)
    {
    }

    // Only the new implementation exposes this method.
    public function beforeGoodbye($subject)
    {
    }
}
