<?php

namespace Culqi\Pago\Controller\Payment;

use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\View\DesignInterface;
use Magento\Framework\UrlInterface;
use Culqi\Pago\Helper\Data;
use Culqi\Pago\Model\Logger;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;

class CreateSession extends \Magento\Framework\App\Action\Action
{
    protected $curl;
    protected $orderRepository;
    protected $jsonSerializer;
    protected $_checkoutSession;
    protected $logger;
    protected Logger $culqiLogger;
    protected FormKeyValidator $formKeyValidator;
    protected $storeManager;
    protected $helper;
    protected $resultJsonFactory;

    protected $productMetadata;
    protected $design;
    protected $url;

    public function __construct(
        \Magento\Framework\App\Action\Context $context,
        \Magento\Framework\HTTP\Client\Curl $curl,
        \Magento\Sales\Api\OrderRepositoryInterface $orderRepository,
        Json $jsonSerializer,
        \Magento\Checkout\Model\Session $checkoutSession,
        \Psr\Log\LoggerInterface $logger,
        \Magento\Store\Model\StoreManagerInterface $storeManager,
        Data $helper,
        ProductMetadataInterface $productMetadata,
        JsonFactory $resultJsonFactory,
        DesignInterface $design,
        UrlInterface $url,
        ?FormKeyValidator $formKeyValidator = null
    ) {
        parent::__construct($context);
        $this->curl = $curl;
        $this->orderRepository = $orderRepository;
        $this->_checkoutSession = $checkoutSession;
        $this->jsonSerializer = $jsonSerializer;
        $this->logger = $logger;
        $this->culqiLogger = $helper->getLogger();
        $this->formKeyValidator = $formKeyValidator ?? ObjectManager::getInstance()->get(FormKeyValidator::class);
        $this->storeManager = $storeManager;
        $this->helper = $helper;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->productMetadata = $productMetadata;
        $this->design = $design;
        $this->url = $url;
    }

    public function execute()
    {
        $resultJson = $this->resultJsonFactory->create();
        try {
            if (!$this->getRequest()->isPost() || !$this->formKeyValidator->validate($this->getRequest())) {
                $this->culqiLogger->warning('CreateSession', 'Rejected request: invalid HTTP method or form key');
                return $resultJson->setHttpResponseCode(403)->setData([
                    'success' => false,
                    'error' => 'Invalid request'
                ]);
            }

            $order = $this->_checkoutSession->getLastRealOrder();
            if (!$order || !$order->getId() || !$order->getPayment() || $order->getPayment()->getMethod() !== 'culqi') {
                $this->culqiLogger->warning('CreateSession', 'Rejected request: missing or non-Culqi order in session');
                return $resultJson->setHttpResponseCode(403)->setData([
                    'success' => false,
                    'error' => 'Unable to create payment session'
                ]);
            }
            $amount = $order->getGrandTotal();
            if ((float) $amount <= 0) {
                $this->culqiLogger->warning('CreateSession', 'Rejected request: non-positive order amount', [
                    'order_id' => $order->getIncrementId()
                ]);
                return $resultJson->setData([
                    'success' => false,
                    'error' => 'Unable to create payment session'
                ]);
            }
            $currency_code = $order->getOrderCurrencyCode();
            $billingAddress = $order->getBillingAddress();
            $shippingAddress = $order->getShippingAddress();
            $city = ($shippingAddress && $shippingAddress->getCity()) ? $shippingAddress->getCity() : '';
            $street = ($shippingAddress && $shippingAddress->getStreet()) ? $shippingAddress->getStreet() : [''];
            $country_code = ($shippingAddress && $shippingAddress->getCountryId()) ? $shippingAddress->getCountryId() : '';
            $description = $order->getIncrementId();
            $store_name = $this->storeManager->getStore()->getName();
            $store_url = $this->storeManager->getStore()->getBaseUrl();
            $store_url = preg_replace("/^https?:\/\//", "", $store_url);
            $store_url = rtrim($store_url, "/");
            $first_name = ($shippingAddress && $shippingAddress->getFirstname()) ? $shippingAddress->getFirstname() : '';
            $last_name = ($shippingAddress && $shippingAddress->getLastname()) ? $shippingAddress->getLastname() : '';
            $phone_number = ($shippingAddress && $shippingAddress->getTelephone()) ? $shippingAddress->getTelephone() : '';
            $email = $order->getCustomerEmail();
            $order_id = $order->getIncrementId();
            $env = $this->get_env();
            if ($env !== 'test' && $env !== 'live') {
                $this->culqiLogger->warning('CreateSession', 'Public key not configured or invalid', [
                    'order_id' => $order_id
                ]);
                return $resultJson->setData([
                    'success' => false,
                    'error' => 'Unable to create payment session'
                ]);
            }
            $api_url = CULQI_API_URL . 'shopify/public/save-order';
            $activeMultiPay = $this->_checkoutSession->getActiveMultiPay();
            $token = $this->helper->generate_token(true);
            if (empty($token)) {
                $this->culqiLogger->error('CreateSession', 'Could not generate payment token', [
                    'order_id' => $order_id
                ]);
                return $resultJson->setData([
                    'success' => false,
                    'error' => 'Unable to create payment session'
                ]);
            }
            $payment_methods = $this->helper->get_payment_methods();

            $billingAddress = $order->getBillingAddress();
            $shippingAddress = $order->getShippingAddress();

            $billingStreet = ($billingAddress && $billingAddress->getStreet()) ? $billingAddress->getStreet() : [''];
            $shippingStreet = ($shippingAddress && $shippingAddress->getStreet()) ? $shippingAddress->getStreet() : [''];

            $billingFirstName = ($billingAddress && $billingAddress->getFirstname()) ? $billingAddress->getFirstname() : '';
            $billingLastName = ($billingAddress && $billingAddress->getLastname()) ? $billingAddress->getLastname() : '';
            $billingPhone = ($billingAddress && $billingAddress->getTelephone()) ? $billingAddress->getTelephone() : '';

            $shippingFirstName = ($shippingAddress && $shippingAddress->getFirstname()) ? $shippingAddress->getFirstname() : '';
            $shippingLastName = ($shippingAddress && $shippingAddress->getLastname()) ? $shippingAddress->getLastname() : '';
            $shippingPhone = ($shippingAddress && $shippingAddress->getTelephone()) ? $shippingAddress->getTelephone() : '';

            $billingCity = ($billingAddress && $billingAddress->getCity()) ? $billingAddress->getCity() : '';
            $shippingCity = ($shippingAddress && $shippingAddress->getCity()) ? $shippingAddress->getCity() : '';

            $billingCountry = ($billingAddress && $billingAddress->getCountryId()) ? $billingAddress->getCountryId() : '';
            $shippingCountry = ($shippingAddress && $shippingAddress->getCountryId()) ? $shippingAddress->getCountryId() : '';

            $billingPostcode = ($billingAddress && $billingAddress->getPostcode()) ? $billingAddress->getPostcode() : '';
            $shippingPostcode = ($shippingAddress && $shippingAddress->getPostcode()) ? $shippingAddress->getPostcode() : '';

            $billingRegion = ($billingAddress && $billingAddress->getRegion()) ? $billingAddress->getRegion() : '';
            $shippingRegion = ($shippingAddress && $shippingAddress->getRegion()) ? $shippingAddress->getRegion() : '';

            $shippingMethod = $order->getShippingDescription() ?: 'No method selected';
            $shippingTotal = number_format((float) $order->getShippingAmount(), 2, '.', '');
            $shippingTax = number_format((float) $order->getShippingTaxAmount(), 2, '.', '');

            $rawUserAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
            $userAgent = substr(trim(str_replace(["\r", "\n"], '', $rawUserAgent)), 0, 255);
            if ($userAgent === '') {
                $userAgent = 'unknown';
            }
            $remoteIp = $this->getRemoteIp();
            $phone = $billingPhone ?: $shippingPhone;
            $browser = $userAgent;

            $themeConfig = $this->getThemeInfo();
            $products = $this->getOrderProducts($order);
            $cancelUrl = $this->url->getUrl('checkout/cart');

            $body = array(
                "id" => $order_id,
                "platform" => PLATFORM,
                "gid" => "gid://magento/PaymentSession/" . $order_id,
                "amount" => number_format($amount, 2, '.', ''),
                "currency" => $currency_code,
                "proposed_at" => gmdate('Y-m-d\TH:i:s'),
                "kind" => "sale",
                "test" => $env,
                "payment_method" => array(
                    "type" => "offsite",
                    "data" => array(
                        "cancel_url" => $cancelUrl
                    )
                ),
                "customer" => array(
                    "billing_address" => array(
                        "given_name" => $billingFirstName,
                        "family_name" => $billingLastName,
                        "line1" => $billingStreet[0] ?? '',
                        "line2" => $billingStreet[1] ?? '',
                        "city" => $billingCity,
                        "postal_code" => $billingPostcode,
                        "province" => $billingRegion,
                        "country_code" => $billingCountry
                    ),
                    "shipping_address" => array(
                        "given_name" => $shippingFirstName,
                        "family_name" => $shippingLastName,
                        "line1" => $shippingStreet[0] ?? '',
                        "line2" => $shippingStreet[1] ?? '',
                        "city" => $shippingCity,
                        "postal_code" => $shippingPostcode,
                        "province" => $shippingRegion,
                        "country_code" => $shippingCountry
                    ),
                    "shipping_data" => array(
                        "method" => $shippingMethod,
                        "total" => $shippingTotal,
                        "tax" => $shippingTax
                    ),
                    "email" => $email,
                    "locale" => "en-PE"
                ),
                "cancel_url" => $cancelUrl,
                "merchant_locale" => "en-PE",
                "shop_domain" => $store_url,
                "order_key" => $this->getOrderKey($order),
                "phone" => $phone,
                "browser" => $browser,
                "products" => $products,
                "audit_data" => array(
                    "integration_type" => "plugin",
                    "ip" => $remoteIp,
                    "user_agent" => $userAgent,
                    "checkout_version" => defined('CHECKOUT_VERSION') ? CHECKOUT_VERSION : '',
                    "threeds" => defined('CULQI_3DS') ? CULQI_3DS : '',
                    "plugin_version" => defined('PLUGIN_VERSION') ? PLUGIN_VERSION : '',
                    "cms" => PLATFORM,
                    "cms_version" => $this->productMetadata->getVersion(),
                    "php_version" => phpversion(),
                    "name_theme" => $themeConfig['name'],
                    "version_theme" => $themeConfig['version'],
                    "url_theme" => $themeConfig['url'],
                ),
            );

            $headers = [
                'Content-Type' => 'application/json',
                'User-Agent' => 'Culqi-Magento/' . PLUGIN_VERSION,
                'shopify-shop-domain' => $store_url,
                'Authorization' => 'Bearer ' . $token
            ];

            $jsonBody = $this->jsonSerializer->serialize($body);

            // Set options and make the request
            $this->culqiLogger->info('CreateSession', 'Sending payment session request', [
                'api_url' => $api_url,
                'body' => $body
            ]);

            $this->curl->setHeaders($headers);
            $this->curl->setTimeout(45);
            $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
            $this->curl->setOption(CURLOPT_SSL_VERIFYHOST, 2);
            $this->curl->post($api_url, $jsonBody);
            $httpStatus = (int) $this->curl->getStatus();
            $responseBody = (string) $this->curl->getBody();

            $decoded = json_decode($responseBody, true);
            $isJson = json_last_error() === JSON_ERROR_NONE && is_array($decoded);
            $result = $isJson ? $decoded : [];

            $this->culqiLogger->info('CreateSession', 'Payment gateway response received', [
                'status' => $httpStatus,
                'response' => $result
            ]);

            if ($httpStatus >= 200 && $httpStatus < 300 && isset($result['redirect_url']) && $this->helper->isValidGatewayUrl($result['redirect_url'])) {
                $redirectUrl = $result['redirect_url'];
                if (strpos($redirectUrl, 'shop_name=') === false) {
                    $separator = strpos($redirectUrl, '?') === false ? '?' : '&';
                    $redirectUrl .= $separator . 'shop_name=' . urlencode($store_name);
                }
                return $resultJson->setData([
                    'success' => true,
                    'redirect_url' => $redirectUrl,
                    'payment_methods' => $payment_methods,
                    'allowed_domains' => $this->helper->getAllowedGatewayDomains()
                ]);
            } else {
                $errorContext = [
                    'order_id' => $order_id,
                    'status' => $httpStatus,
                ];
                if ($isJson) {
                    $errorContext['response'] = $result;
                } else {
                    $errorContext['response_length'] = strlen($responseBody);
                    $errorContext['response_preview'] = substr(
                        trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $responseBody)),
                        0,
                        300
                    );
                }
                $this->culqiLogger->warning('CreateSession', 'Invalid or untrusted response from payment gateway', $errorContext);
                return $resultJson->setData([
                    'success' => false,
                    'error' => 'Payment error: Invalid response from payment gateway.'
                ]);
            }
        } catch (\Throwable $e) {
            $this->culqiLogger->error('CreateSession', 'Payment session creation error', [
                'error' => $e->getMessage()
            ]);
            return $resultJson->setData([
                'success' => false,
                'error' => 'Unable to create payment session'
            ]);
        }
    }

    private function get_env()
    {
        $public_key = $this->helper->get_public_key();
        if(!$public_key) {
            return;
        }

        if (str_starts_with($public_key, 'pk_test')) {
            return 'test';
        } elseif (str_starts_with($public_key, 'pk_live')) {
            return 'live';
        }
        return false;
    }

    private function getRemoteIp(): string
    {
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP)) {
            return $remoteAddr;
        }

        return 'unknown';
    }

    private function getThemeInfo()
    {
        try {
            $themeName = method_exists($this->design, 'getThemeName')
                ? ($this->design->getThemeName() ?: '')
                : '';
            $theme = $this->design->getDesignTheme();
            $themeVersion = '';
            if ($theme && method_exists($theme, 'getThemeVersion')) {
                $themeVersion = $theme->getThemeVersion() ?: '';
            }
            return [
                'name' => $themeName,
                'version' => $themeVersion,
                'url' => $themeName
            ];
        } catch (\Throwable $e) {
            $this->culqiLogger->warning('CreateSession', 'Error getting theme info', [
                'error' => $e->getMessage()
            ]);
            return ['name' => '', 'version' => '', 'url' => ''];
        }
    }

    private function getOrderProducts($order)
    {
        try {
            $items = $order->getAllItems();
            $products = [];
            foreach ($items as $item) {
                if ($item->getParentItem()) {
                    continue;
                }
                $qty = (int)$item->getQtyOrdered();
                $lineTotal = (float)$item->getRowTotalInclTax();
                $unitPrice = $qty > 0 ? $lineTotal / $qty : (float)$item->getPrice();
                $products[] = [
                    'name' => $item->getName() ?: '',
                    'quantity' => $qty > 0 ? $qty : 1,
                    'unit_price' => number_format($unitPrice, 2, '.', ''),
                ];
            }
            return $products;
        } catch (\Throwable $e) {
            $this->culqiLogger->error('CreateSession', 'Error getting order products', [
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }

    private function getOrderKey($order)
    {
        try {
            $customerId = $order->getCustomerId();
            $orderId = $order->getIncrementId();
            return hash('sha256', $orderId . $customerId . time());
        } catch (\Throwable $e) {
            $this->culqiLogger->warning('CreateSession', 'Error generating order key', [
                'error' => $e->getMessage()
            ]);
            return hash('sha256', $order->getIncrementId() . time());
        }
    }
}
