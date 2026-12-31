<?php
namespace Magento\AdobeIms\Model;

/** Declares the original plugin target. */
interface BusinessLogicInterface
{
    /** @return string */
    public function getUpdatedAt(): string;
}

/** The second registration also covers someOtherFunction(). */
interface UpdatedBusinessLogicInterface
{
    /** @return string */
    public function getUpdatedAt(): string;

    public function someOtherFunction();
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

class RegionalBusinessLogic extends NewBusinessLogic
{
    public function getUpdatedAt(): string
    {
        return 'today';
    }
}

/** A final implementation cannot inherit the plugin. */
final class FinalBusinessLogic extends NewBusinessLogic
{
}
