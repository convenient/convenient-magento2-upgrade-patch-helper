<?php
namespace Magento\AdobeIms\Model;

/** The inherited plugin target cannot be reflected when its parent has been removed. */
class BrokenBusinessLogic extends MissingParent implements BusinessLogicInterface
{
    /** @inheritdoc */
    public function getUpdatedAt(): string
    {
        return '';
    }
}
