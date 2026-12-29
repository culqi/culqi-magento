<?php

namespace Culqi\Pago\Controller\Payment;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction\BuilderInterface;
use Culqi\Pago\Helper\Data;
use Culqi\Pago\Model\Logger;
use Psr\Log\LoggerInterface;

class UpdateOrder extends Action implements CsrfAwareActionInterface
{
    private const VALID_STATUSES = [
        'pending',
        'processing',
        'completed',
        'refunded',
        'cancelled',
        'on-hold',
        'failed',
    ];

    protected $jsonSerializer;
    protected $orderRepository;
    protected $resultJsonFactory;
    protected $helper;
    protected $logger;
    protected Logger $culqiLogger;
    protected $transactionBuilder;

    public function __construct(
        Context $context,
        Json $jsonSerializer,
        OrderRepositoryInterface $orderRepository,
        JsonFactory $resultJsonFactory,
        Data $helper,
        LoggerInterface $logger,
        BuilderInterface $transactionBuilder
    ) {
        parent::__construct($context);
        $this->jsonSerializer = $jsonSerializer;
        $this->orderRepository = $orderRepository;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->helper = $helper;
        $this->logger = $logger;
        $this->culqiLogger = $helper->getLogger();
        $this->transactionBuilder = $transactionBuilder;
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(
        RequestInterface $request
    ): ?InvalidRequestException {
        return null;
    }

    /**
     * @inheritDoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function execute()
    {
        $resultJson = $this->resultJsonFactory->create();

        try {
            if (!$this->getRequest()->isPost()) {
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Method not allowed'
                ])->setHttpResponseCode(405);
            }

            // Extract Bearer token from Authorization header (with Apache/FastCGI fallbacks)
            $token = $this->extractBearerToken();
            if ($token === null) {
                $this->culqiLogger->warning('Webhook', 'Missing or malformed Authorization header');
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Missing or invalid Authorization header'
                ])->setHttpResponseCode(401);
            }

            // Verify JWT token
            $isVerified = $this->helper->verify_jwt_token($token);
            if (!$isVerified) {
                $this->culqiLogger->warning('Webhook', 'Invalid or expired token');
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Invalid or expired token'
                ])->setHttpResponseCode(401);
            }

            // Get and parse request body safely
            $requestBody = (string) $this->getRequest()->getContent();
            $data = json_decode($requestBody, true);
            if (!is_array($data)) {
                $this->culqiLogger->warning('Webhook', 'Invalid JSON payload');
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Invalid JSON payload'
                ])->setHttpResponseCode(400);
            }

            $this->culqiLogger->debug('Webhook', 'Processing webhook payload', $data);

            // Validate required fields
            if (
                !isset($data['orderId']) || !is_scalar($data['orderId']) ||
                !isset($data['status']) || !is_scalar($data['status']) ||
                !isset($data['transactionId']) || !is_scalar($data['transactionId'])
            ) {
                $this->culqiLogger->warning('Webhook', 'Missing required fields');
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Missing required fields: orderId, status, transactionId'
                ])->setHttpResponseCode(400);
            }

            $orderId = substr(trim((string) $data['orderId']), 0, 254);
            $status = substr(trim((string) $data['status']), 0, 64);
            $transactionId = substr(trim((string) $data['transactionId']), 0, 254);

            if ($orderId === '' || $transactionId === '' || !in_array($status, self::VALID_STATUSES, true)) {
                $this->culqiLogger->warning('Webhook', 'Invalid webhook field values', [
                    'order_id' => $orderId,
                    'status' => $status
                ]);
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Invalid orderId, status, or transactionId'
                ])->setHttpResponseCode(400);
            }

            $this->culqiLogger->info('Webhook', 'Webhook received for order', [
                'order_id' => $orderId,
                'status' => $status
            ]);

            // Load the order
            $order = $this->loadOrderByIncrementId($orderId);

            if (!$order || !$order->getId()) {
                $this->culqiLogger->warning('Webhook', 'Order not found', ['order_id' => $orderId]);
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Order not found'
                ])->setHttpResponseCode(404);
            }

            // Ensure the order belongs to Culqi payment method
            $payment = $order->getPayment();
            if (!$payment || $payment->getMethod() !== 'culqi') {
                $this->culqiLogger->warning('Webhook', 'Rejected: order does not use Culqi payment method', [
                    'order_id' => $orderId,
                    'payment_method' => $payment ? $payment->getMethod() : 'none'
                ]);
                return $resultJson->setData([
                    'success' => false,
                    'message' => 'Error on update order status'
                ])->setHttpResponseCode(400);
            }

            $currentState = (string) $order->getState();

            // Prevent regressive state transitions from out-of-order / late webhooks (return 200 to prevent retry storms)
            if ($currentState === Order::STATE_CLOSED && $status !== 'refunded') {
                $this->culqiLogger->warning('Webhook', 'Ignoring transition from closed/refunded order', [
                    'order_id' => $orderId,
                    'current_state' => $currentState,
                    'requested_status' => $status
                ]);
                return $resultJson->setData([
                    'success' => true,
                    'message' => 'Order status transition ignored'
                ])->setHttpResponseCode(200);
            }

            if (
                in_array($currentState, [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true) &&
                in_array($status, ['pending', 'on-hold', 'failed'], true)
            ) {
                $this->culqiLogger->warning('Webhook', 'Ignoring downgrade transition for paid order', [
                    'order_id' => $orderId,
                    'current_state' => $currentState,
                    'requested_status' => $status
                ]);
                return $resultJson->setData([
                    'success' => true,
                    'message' => 'Order status transition ignored'
                ])->setHttpResponseCode(200);
            }

            // Idempotency: avoid reprocessing the same confirmed transaction
            if (
                in_array($status, ['processing', 'completed'], true) &&
                in_array($currentState, [Order::STATE_PROCESSING, Order::STATE_COMPLETE], true) &&
                (string) $payment->getLastTransId() === $transactionId
            ) {
                $this->culqiLogger->info('Webhook', 'Order already processed with same transactionId, skipping', [
                    'order_id' => $orderId,
                    'transaction_id' => $transactionId
                ]);
                return $resultJson->setData([
                    'success' => true,
                    'message' => 'Order already processed'
                ])->setHttpResponseCode(200);
            }

            // Determine payment type (order or charge)
            $paymentType = $this->helper->get_payment_type($transactionId);

            // Process based on payment type
            if ($paymentType === "charge") {
                $this->processChargePayment($order, $status, $transactionId, $data);
            } else {
                $this->processOrderPayment($order, $status, $transactionId, $data);
            }

            $this->culqiLogger->info('Webhook', 'Successfully updated order', [
                'order_id' => $orderId,
                'status' => $status
            ]);

            return $resultJson->setData([
                'success' => true,
                'message' => 'Order status updated successfully'
            ])->setHttpResponseCode(200);

        } catch (\Throwable $e) {
            $this->culqiLogger->error('Webhook', 'Error updating order status', [
                'error' => $e->getMessage()
            ]);
            return $resultJson->setData([
                'success' => false,
                'message' => 'Error on update order status'
            ])->setHttpResponseCode(400);
        }
    }

    /**
     * Load order by increment ID
     * 
     * @param string $incrementId
     * @return Order|null
     */
    private function loadOrderByIncrementId($incrementId)
    {
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $searchCriteria = $objectManager->create('\Magento\Framework\Api\SearchCriteriaBuilder')
            ->addFilter('increment_id', $incrementId, 'eq')
            ->create();
        
        $orderList = $this->orderRepository->getList($searchCriteria)->getItems();
        
        return !empty($orderList) ? reset($orderList) : null;
    }

    /**
     * Process charge payment
     * 
     * @param Order $order
     * @param string $status
     * @param string $transactionId
     * @param array $data
     */
    private function processChargePayment($order, $status, $transactionId, $data)
    {
        // Map status to Magento order states
        $magentoStatus = $this->mapStatusToMagentoState($status);

        if ($status === "refunded") {
            $comment = "Culqi Payment Refunded:\n" .
                "Transaction Id: " . $transactionId;
            $order->addCommentToStatusHistory($comment);
        } else {
            $cardNumber = $this->sanitizeOptionalField($data, 'cardNumber');
            $cardBrand = $this->sanitizeOptionalField($data, 'cardBrand');
            $referenceCode = $this->sanitizeOptionalField($data, 'referenceCode');

            // Reduce stock levels
            $this->reduceStockLevels($order);

            // Add order comment
            $comment = "Culqi Charge Created:\n" .
                "Id: " . $transactionId . "\n" .
                "Tarjeta: " . $cardNumber . "\n" .
                "Marca: " . $cardBrand . "\n" .
                "Cod. Referencia: " . $referenceCode;

            $order->addCommentToStatusHistory($comment);
            
            // Save transaction
            $this->saveTransaction($order, $transactionId, $data);
        }

        // Update order status
        $order->setState($magentoStatus['state'])
              ->setStatus($magentoStatus['status']);
        
        $order->addCommentToStatusHistory('Order status changed to ' . $status);
        
        $this->orderRepository->save($order);
    }

    /**
     * Process order payment
     * 
     * @param Order $order
     * @param string $status
     * @param string $transactionId
     * @param array $data
     */
    private function processOrderPayment($order, $status, $transactionId, $data)
    {
        // Map status to Magento order states
        $magentoStatus = $this->mapStatusToMagentoState($status);

        if ($status === "pending") {
            $cip = $this->sanitizeOptionalField($data, 'cip');
            $orderNumber = $this->sanitizeOptionalField($data, 'orderNumber');

            $comment = "Culqi Order Created:\n" .
                "Id: " . $transactionId . "\n" .
                "CIP: " . $cip . "\n" .
                "Order Number: " . $orderNumber;

            $order->addCommentToStatusHistory($comment);
            
            // Save transaction
            $this->saveTransaction($order, $transactionId, $data);
        }

        if ($status === "processing" || $status === "completed") {
            // Reduce stock levels
            $this->reduceStockLevels($order);
        }

        // Update order status
        $order->setState($magentoStatus['state'])
              ->setStatus($magentoStatus['status']);
        
        $order->addCommentToStatusHistory('Order status changed to ' . $status);
        
        $this->orderRepository->save($order);
    }

    /**
     * Map WooCommerce/custom status to Magento order states
     * 
     * @param string $status
     * @return array
     */
    private function mapStatusToMagentoState($status)
    {
        $statusMap = [
            'pending' => ['state' => Order::STATE_PENDING_PAYMENT, 'status' => Order::STATE_PENDING_PAYMENT],
            'processing' => ['state' => Order::STATE_PROCESSING, 'status' => Order::STATE_PROCESSING],
            'completed' => ['state' => Order::STATE_PROCESSING, 'status' => Order::STATE_PROCESSING],
            'refunded' => ['state' => Order::STATE_CLOSED, 'status' => 'closed'],
            'cancelled' => ['state' => Order::STATE_CANCELED, 'status' => Order::STATE_CANCELED],
            'failed' => ['state' => Order::STATE_CANCELED, 'status' => Order::STATE_CANCELED],
            'on-hold' => ['state' => Order::STATE_HOLDED, 'status' => Order::STATE_HOLDED],
        ];

        if (!isset($statusMap[$status])) {
            throw new \InvalidArgumentException('Invalid order status.');
        }

        return $statusMap[$status];
    }

    /**
     * Save payment transaction
     * 
     * @param Order $order
     * @param string $transactionId
     * @param array $data
     */
    private function saveTransaction($order, $transactionId, $data)
    {
        try {
            $payment = $order->getPayment();
            
            // Set transaction ID
            $payment->setTransactionId($transactionId);
            $payment->setLastTransId($transactionId);
            
            // Add additional transaction information
            $additionalInfo = [];
            $cardBrand = $this->sanitizeOptionalField($data, 'cardBrand');
            if ($cardBrand !== '') {
                $additionalInfo['card_brand'] = $cardBrand;
            }
            $cardNumber = $this->sanitizeOptionalField($data, 'cardNumber');
            if ($cardNumber !== '') {
                $additionalInfo['card_number'] = $cardNumber;
            }
            $referenceCode = $this->sanitizeOptionalField($data, 'referenceCode');
            if ($referenceCode !== '') {
                $additionalInfo['reference_code'] = $referenceCode;
            }
            $cip = $this->sanitizeOptionalField($data, 'cip');
            if ($cip !== '') {
                $additionalInfo['cip'] = $cip;
            }
            $orderNumber = $this->sanitizeOptionalField($data, 'orderNumber');
            if ($orderNumber !== '') {
                $additionalInfo['order_number'] = $orderNumber;
            }
            
            if (!empty($additionalInfo)) {
                $payment->setAdditionalInformation($additionalInfo);
            }
            
            // Create transaction
            $transaction = $this->transactionBuilder
                ->setPayment($payment)
                ->setOrder($order)
                ->setTransactionId($transactionId)
                ->setFailSafe(true)
                ->build(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE);
            
            $transaction->save();
            $payment->save();
            
            $this->logger->info('Culqi Transaction saved: ' . $transactionId);
        } catch (\Throwable $e) {
            $this->logger->error('Culqi Save Transaction Error: ' . $e->getMessage());
        }
    }

    /**
     * Reduce stock levels for order items
     * 
     * @param Order $order
     */
    private function reduceStockLevels($order)
    {
        try {
            // Check if stock has already been reduced
            if ($order->getInventoryProcessed()) {
                return;
            }

            $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
            
            // Use Magento's stock management
            $stockManagement = $objectManager->get('\Magento\CatalogInventory\Api\StockManagementInterface');
            
            foreach ($order->getAllItems() as $item) {
                if (!$item->getIsVirtual() && !$item->getParentItem()) {
                    $productId = $item->getProductId();
                    $qty = $item->getQtyOrdered();
                    
                    try {
                        $stockManagement->backItemQty($productId, $qty, $order->getStore()->getWebsiteId());
                    } catch (\Throwable $e) {
                        $this->logger->warning('Culqi Update Order: Could not reduce stock for product ' . $productId . ': ' . $e->getMessage());
                    }
                }
            }

            $order->setInventoryProcessed(true);
        } catch (\Throwable $e) {
            $this->logger->error('Culqi Update Order: Error reducing stock levels: ' . $e->getMessage());
        }
    }

    private function extractBearerToken(): ?string
    {
        $authorization = $this->getRequest()->getHeader('Authorization');
        if ((!is_string($authorization) || trim($authorization) === '') && !empty($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            $authorization = $_SERVER['HTTP_AUTHORIZATION'];
        }
        if ((!is_string($authorization) || trim($authorization) === '') && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $authorization = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        if (!is_string($authorization) || preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    private function sanitizeOptionalField(array $data, string $key, int $maxLength = 254): string
    {
        if (!isset($data[$key]) || !is_scalar($data[$key])) {
            return '';
        }

        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $data[$key]));
        return substr($cleaned, 0, $maxLength);
    }
}
