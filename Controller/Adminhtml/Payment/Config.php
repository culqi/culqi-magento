<?php

namespace Culqi\Pago\Controller\Adminhtml\Payment;

use Culqi\Pago\Model\Logger;
use Magento\Backend\App\Action;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Payment\Model\Config as Test;


class Config extends Action
{
    public const ADMIN_RESOURCE = 'Culqi_Pago::config';

    protected $configWriter;
    protected $resultJsonFactory;
    protected $_scopeConfig;
    protected $_paymentConfig;
    protected Logger $culqiLogger;

    public function __construct(
        Action\Context $context,
        WriterInterface $configWriter,
        JsonFactory $resultJsonFactory,
        ScopeConfigInterface $scopeConfig,
        Test $paymentConfig,
        ?Logger $culqiLogger = null
    ) {
        parent::__construct($context);
        $this->configWriter = $configWriter;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->_scopeConfig = $scopeConfig;
        $this->_paymentConfig = $paymentConfig;
        $this->culqiLogger = $culqiLogger ?? $this->_objectManager->get(Logger::class);
    }

    public function execute()
    {
        // Return the available payment methods as JSON
        $resultJson = $this->resultJsonFactory->create();

        try {
            if (!$this->getRequest()->isPost()) {
                return $resultJson->setHttpResponseCode(405)->setData([
                    'success' => false,
                    'message' => __('Invalid request method.')
                ]);
            }

            $rawMethodCode = $this->getRequest()->getParam('method_code');
            $methodCode = is_string($rawMethodCode) ? trim($rawMethodCode) : '';
            $status = $this->getRequest()->getParam('status');
            $publicKey = trim((string) ($this->getRequest()->getParam('publicKey') ?? ''));
            $merchant = trim((string) ($this->getRequest()->getParam('merchant') ?? ''));
            $rsa_pk_culqi = trim((string) ($this->getRequest()->getParam('rsa_pk_culqi') ?? ''));
            $rawPluginStatus = $this->getRequest()->getParam('pluginStatus');
            $plugin_status = false;
            if ($rawPluginStatus !== null && $rawPluginStatus !== '') {
                if (is_bool($rawPluginStatus)) {
                    $plugin_status = $rawPluginStatus;
                } elseif (is_scalar($rawPluginStatus)) {
                    $lowerStatus = strtolower(trim((string) $rawPluginStatus));
                    if (in_array($lowerStatus, ['true', '1', 'yes', 'on'], true)) {
                        $plugin_status = true;
                    } elseif (in_array($lowerStatus, ['false', '0', 'no', 'off'], true)) {
                        $plugin_status = false;
                    } else {
                        $this->culqiLogger->warning('AdminConfig', 'Invalid pluginStatus value rejected');
                        return $resultJson->setHttpResponseCode(400)->setData([
                            'success' => false,
                            'message' => __('Invalid plugin status.')
                        ]);
                    }
                } else {
                    $this->culqiLogger->warning('AdminConfig', 'Invalid pluginStatus type rejected');
                    return $resultJson->setHttpResponseCode(400)->setData([
                        'success' => false,
                        'message' => __('Invalid plugin status.')
                    ]);
                }
            }
            $rsa_sk_plugin = trim((string) ($this->getRequest()->getParam('rsa_sk_plugin') ?? ''));
            $rawPaymentMethods = $this->getRequest()->getParam('payment_methods');
            $payment_methods = '';
            if (is_array($rawPaymentMethods)) {
                $encodedPm = json_encode(array_values(array_map('strval', $rawPaymentMethods)));
                $payment_methods = $encodedPm !== false ? $encodedPm : '';
            } elseif (is_scalar($rawPaymentMethods)) {
                $payment_methods = trim((string) $rawPaymentMethods);
            }

            $this->culqiLogger->info('AdminConfig', 'Config save requested', [
                'has_public_key' => $publicKey !== '',
                'has_merchant' => $merchant !== '',
                'rsa_pk_culqi_length' => strlen($rsa_pk_culqi),
                'rsa_sk_plugin_length' => strlen($rsa_sk_plugin),
                'has_payment_methods' => $payment_methods !== '',
                'plugin_status' => $plugin_status,
            ]);

            if ($methodCode === '') {
                return $resultJson->setHttpResponseCode(400)->setData([
                    'success' => false,
                    'message' => __('Payment method code is missing.')
                ]);
            }

            if ($publicKey !== '' && preg_match('/^pk_(test|live)_[A-Za-z0-9._-]{4,128}$/', $publicKey) !== 1) {
                $this->culqiLogger->warning('AdminConfig', 'Invalid public key format rejected');
                return $resultJson->setHttpResponseCode(400)->setData([
                    'success' => false,
                    'message' => __('Invalid public key format.')
                ]);
            }

            if ($rsa_pk_culqi !== '') {
                $pubKey = openssl_pkey_get_public($rsa_pk_culqi);
                if ($pubKey === false) {
                    $this->culqiLogger->warning('AdminConfig', 'Invalid RSA public key rejected');
                    return $resultJson->setHttpResponseCode(400)->setData([
                        'success' => false,
                        'message' => __('Invalid RSA public key.')
                    ]);
                }
            }

            if ($rsa_sk_plugin !== '') {
                $privKey = openssl_pkey_get_private($rsa_sk_plugin);
                if ($privKey === false) {
                    $this->culqiLogger->warning('AdminConfig', 'Invalid RSA private key rejected');
                    return $resultJson->setHttpResponseCode(400)->setData([
                        'success' => false,
                        'message' => __('Invalid RSA private key.')
                    ]);
                }
            }

            // Save the configuration
            $this->configWriter->save("payment/culqi/active", $plugin_status, ScopeInterface::SCOPE_STORE);

            // Clear configuration and full-page caches
            $this->_objectManager->get(\Magento\Framework\App\Cache\Manager::class)->flush(['config', 'full_page']);

            // Reload configuration to apply changes immediately
            $this->_objectManager->create(\Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();

            $paymentMethods = $this->_paymentConfig->getActiveMethods();

            $activeMethods = [];
            foreach ($paymentMethods as $methodCode => $method) {
                // Check if the method is enabled in configuration
                $isActive = $this->_scopeConfig->isSetFlag(
                    "payment/{$methodCode}/active",
                    ScopeInterface::SCOPE_STORE
                );

                if ($isActive) {
                    $activeMethods[] = [
                        'method_code' => $methodCode,
                        'method_title' => $method->getTitle(),
                        'method_icon' => $method->getConfigData('icon')
                    ];
                }
            }

            // Save config values - only save if not empty to prevent overwriting existing values
            if (!empty($publicKey)) {
                $this->configWriter->save("payment/culqi/pk", $publicKey, ScopeInterface::SCOPE_STORE);
            }
            if (!empty($merchant)) {
                $this->configWriter->save("payment/culqi/merchant", $merchant, ScopeInterface::SCOPE_STORE);
            }
            if (!empty($rsa_pk_culqi) && strlen(trim($rsa_pk_culqi)) > 0) {
                $this->configWriter->save("payment/culqi/rsa_pk_culqi", $rsa_pk_culqi, ScopeInterface::SCOPE_STORE);
                $this->culqiLogger->info('AdminConfig', 'Saved rsa_pk_culqi successfully');
            } else {
                $this->culqiLogger->info('AdminConfig', 'rsa_pk_culqi is empty, preserving existing value');
            }
            if (!empty($rsa_sk_plugin) && strlen(trim($rsa_sk_plugin)) > 0) {
                $this->configWriter->save("payment/culqi/rsa_sk_plugin", $rsa_sk_plugin, ScopeInterface::SCOPE_STORE);
                $this->culqiLogger->info('AdminConfig', 'Saved rsa_sk_plugin successfully');
            } else {
                $this->culqiLogger->info('AdminConfig', 'rsa_sk_plugin is empty, preserving existing value');
            }
            if (!empty($payment_methods)) {
                $this->configWriter->save("payment/culqi/payment_methods", $payment_methods, ScopeInterface::SCOPE_STORE);
            }
            // Always save plugin status
            $this->configWriter->save("payment/culqi/plugin_status", $plugin_status ? '1' : '0', ScopeInterface::SCOPE_STORE);

            return $resultJson->setData([
                'success' => true,
                'message' => __('Payment method %1 has been %2.', $methodCode, $status ? 'enabled' : 'disabled')
            ]);
        } catch (\Throwable $e) {
            $this->culqiLogger->error('AdminConfig', 'Error saving configuration', [
                'error' => $e->getMessage()
            ]);
            return $resultJson->setHttpResponseCode(500)->setData([
                'success' => false,
                'message' => __('An error occurred while saving the configuration.')
            ]);
        }
    }
}
