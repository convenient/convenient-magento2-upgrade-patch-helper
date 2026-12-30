<?php
namespace Magento\AdobeIms\Model;

class ProfileDates implements BusinessLogicInterface
{
    public function __construct(string $timezone)
    {
    }

    public function getUpdatedAt(): string
    {

        return 'today';
    }
}
