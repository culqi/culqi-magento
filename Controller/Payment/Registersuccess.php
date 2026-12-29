<?php

namespace Culqi\Pago\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\ObjectManager;
use Magento\Checkout\Model\Session;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;

class Registersuccess extends Action
{
    protected $checkoutSession;
    protected $resultJsonFactory;
    protected FormKeyValidator $formKeyValidator;

    public function __construct(
        Context $context,
        Session $checkoutSession,
        JsonFactory $resultJsonFactory,
        ?FormKeyValidator $formKeyValidator = null
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->formKeyValidator = $formKeyValidator ?? ObjectManager::getInstance()->get(FormKeyValidator::class);
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        if (!$this->getRequest()->isPost() || !$this->formKeyValidator->validate($this->getRequest())) {
            return $result->setHttpResponseCode(403)->setData(['success' => false]);
        }

        $order = $this->checkoutSession->getLastRealOrder();
        if (!$order || !$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== 'culqi') {
            return $result->setHttpResponseCode(403)->setData(['success' => false]);
        }

        $this->checkoutSession->setSuccess(true);

        return $result->setData(['success' => true]);
    }
}
