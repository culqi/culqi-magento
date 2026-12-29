<?php

namespace Culqi\Pago\Controller\Payment;

use Culqi\Pago\Model\Logger;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Sales\Model\Order;

class RestoreCart extends \Magento\Framework\App\Action\Action
{
    protected $checkoutSession;
    protected $resultJsonFactory;
    protected $orderRepository;
    protected $quoteRepository;
    protected $orderManagement;
    protected FormKeyValidator $formKeyValidator;
    protected Logger $culqiLogger;
    
    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Checkout\Model\Session $checkoutSession,
        JsonFactory $resultJsonFactory,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        \Magento\Quote\Api\CartRepositoryInterface $quoteRepository,
        \Magento\Sales\Api\OrderManagementInterface $orderManagement,
        ?FormKeyValidator $formKeyValidator = null,
        ?Logger $culqiLogger = null
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->orderRepository = $orderRepository;
        $this->quoteRepository = $quoteRepository;
        $this->orderManagement = $orderManagement;
        $this->formKeyValidator = $formKeyValidator ?? ObjectManager::getInstance()->get(FormKeyValidator::class);
        $this->culqiLogger = $culqiLogger ?? ObjectManager::getInstance()->get(Logger::class);
    }

    public function execute()
    {
        $resultJson = $this->resultJsonFactory->create();
        
        try {
            if (!$this->getRequest()->isPost() || !$this->formKeyValidator->validate($this->getRequest())) {
                return $resultJson->setHttpResponseCode(403)->setData([
                    'success' => false,
                    'error' => 'Invalid request'
                ]);
            }

            $order = $this->checkoutSession->getLastRealOrder();
            
            if (!$order || !$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== 'culqi') {
                return $resultJson->setHttpResponseCode(403)->setData([
                    'success' => false,
                    'error' => 'Invalid order'
                ]);
            }

            // Cancel only pending Culqi orders
            $cancelableStates = [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT];
            if (in_array($order->getState(), $cancelableStates, true) && $order->canCancel()) {
                $this->orderManagement->cancel($order->getId());
            }
            
            // Restore the quote
            $quote = $this->quoteRepository->get($order->getQuoteId());
            if ($quote->getId()) {
                $quote->setIsActive(true)->setReservedOrderId(null);
                $this->quoteRepository->save($quote);
                $this->checkoutSession->replaceQuote($quote);
            }
            
            return $resultJson->setData([
                'success' => true
            ]);
        } catch (\Throwable $e) {
            $this->culqiLogger->error('RestoreCart', 'Error restoring cart', [
                'error' => $e->getMessage()
            ]);
            return $resultJson->setData([
                'success' => false,
                'error' => 'Unable to restore cart'
            ]);
        }
    }
}
