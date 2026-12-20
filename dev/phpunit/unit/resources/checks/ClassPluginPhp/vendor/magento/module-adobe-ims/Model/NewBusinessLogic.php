<?php
namespace Magento\AdobeIms\Model;

/** Declares the original plugin target. */
interface BusinessLogicInterface
{
    /** @return string */
    public function getUpdatedAt(): string;
}

/** Declares the same method with a different plugin configuration. */
interface UpdatedBusinessLogicInterface
{
    /** @return string */
    public function getUpdatedAt(): string;
}

class NewBusinessLogic implements BusinessLogicInterface, UpdatedBusinessLogicInterface
{
    private const UPDATED_AT = 'updated_at';

    /**
     * @inheritdoc
     */
    public function getUpdatedAt(): string
    {
        return $this->getData(self::UPDATED_AT);
    }

    public function someOtherFunction()
    {
        return false;
    }

    /** @return void */
    final public function finalMethod()
    {
    }

    /** @return void */
    public static function staticMethod()
    {
    }

    /** @return void */
    protected function protectedMethod()
    {
    }
}

/** A final implementation cannot inherit the plugin. */
final class FinalBusinessLogic extends NewBusinessLogic
{
}
