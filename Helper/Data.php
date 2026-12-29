<?php

namespace Culqi\Pago\Helper;

use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Store\Model\ScopeInterface;
use Magento\Framework\App\ObjectManager;
use Culqi\Pago\Model\Logger;

class Data extends AbstractHelper
{
    private Logger $culqiLogger;

    public function __construct(
        Context $context,
        ?Logger $culqiLogger = null
    ) {
        parent::__construct($context);
        $this->culqiLogger = $culqiLogger ?? new Logger($this->_logger);
    }

    public function getLogger(): Logger
    {
        return $this->culqiLogger;
    }

    /**
     * Derive allowed Culqi gateway base domains from configured URL constants.
     *
     * @return string[]
     */
    public function getAllowedGatewayDomains(): array
    {
        $domains = [];
        $configuredUrls = [];
        if (defined('CULQI_API_URL')) {
            $configuredUrls[] = CULQI_API_URL;
        }
        if (defined('CULQI_CONFIG_URL')) {
            $configuredUrls[] = CULQI_CONFIG_URL;
        }

        foreach ($configuredUrls as $configuredUrl) {
            $host = parse_url((string) $configuredUrl, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                continue;
            }
            $host = strtolower($host);

            if ($host === 'culqi.com' || str_ends_with($host, '.culqi.com')) {
                $domains['culqi.com'] = 'culqi.com';
            } elseif ($host === 'nonprodculqi.com' || str_ends_with($host, '.nonprodculqi.com')) {
                $domains['nonprodculqi.com'] = 'nonprodculqi.com';
            } else {
                $domains[$host] = $host;
            }
        }

        if (empty($domains)) {
            $domains['culqi.com'] = 'culqi.com';
        }

        return array_values($domains);
    }

    /**
     * Validate that a gateway/iframe URL uses HTTPS, has no credentials or control characters,
     * and belongs to an allowed domain derived from plugin constants (without live DNS lookup).
     *
     * @param mixed $url
     * @return bool
     */
    public function isValidGatewayUrl($url): bool
    {
        if (!is_string($url) || $url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        if (
            !is_array($parts) ||
            empty($parts['scheme']) ||
            strtolower((string) $parts['scheme']) !== 'https' ||
            empty($parts['host']) ||
            !empty($parts['user']) ||
            !empty($parts['pass'])
        ) {
            return false;
        }

        $host = strtolower((string) $parts['host']);
        foreach ($this->getAllowedGatewayDomains() as $allowedDomain) {
            if ($host === $allowedDomain || str_ends_with($host, '.' . $allowedDomain)) {
                return true;
            }
        }

        return false;
    }
    public function getConfig($config_path)
    {
        return $this->scopeConfig->getValue(
            $config_path,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        );
    }
    
    function generate_token($is_admin = false)
    {
        $public_key = $this->get_public_key();
        $rsa_pk_culqi = $this->scopeConfig->getValue(
            "payment/culqi/rsa_pk_culqi",
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        ) ?? '';

        if (empty($rsa_pk_culqi)) {
            $resource = ObjectManager::getInstance()->get('Magento\\Framework\\App\\ResourceConnection');
            $connection = $resource->getConnection();
            $tableName = $resource->getTableName('core_config_data');
            $query = "SELECT value FROM $tableName WHERE path = 'payment/culqi/rsa_pk_culqi' LIMIT 1";
            $rsa_pk_culqi = $connection->fetchOne($query) ?: '';
        }
        try {
            $minutes = EXPIRATION_TIME;
            $expirationTimeInSeconds = $minutes * 60;
            $exp = time() + $expirationTimeInSeconds;

            if(!$rsa_pk_culqi) {
                return '';
            } else {
                $data = [
                    "pk" => $public_key,
                    "exp" => $exp
                ];
        
                $encryptedData = $this->encrypt_data_with_rsa(json_encode($data), $rsa_pk_culqi);
                return $encryptedData;
            }
        } catch (\Throwable $e) {
            $this->culqiLogger->error('Helper', 'Error generating RSA token', ['error' => $e->getMessage()]);
            return '';
        }
    }

    function encrypt_data_with_rsa(string $jsonData, string $publicKeyString): ?string {
        try {
            $publicKey = openssl_pkey_get_public($publicKeyString);
            if ($publicKey === false) {
                throw new \Exception("Invalid public key: " . openssl_error_string());
            }
    
            $encrypted = '';
            $result = openssl_public_encrypt($jsonData, $encrypted, $publicKey, OPENSSL_PKCS1_OAEP_PADDING);
            
            if (PHP_VERSION_ID < 80000) {
                openssl_free_key($publicKey);
            }
    
            if ($result === false) {
                throw new \Exception("Encryption failed: " . openssl_error_string());
            }
    
            return base64_encode($encrypted);
        } catch (\Throwable $e) {
            $this->culqiLogger->error('Helper', 'RSA encryption failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    function get_public_key()
    {
        $public_key = $this->scopeConfig->getValue(
            "payment/culqi/pk",
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        ) ?? '';

        if (empty($public_key)) {
            $resource = ObjectManager::getInstance()->get('Magento\\Framework\\App\\ResourceConnection');
            $connection = $resource->getConnection();
            $tableName = $resource->getTableName('core_config_data');
            $query = "SELECT value FROM $tableName WHERE path = 'payment/culqi/pk' LIMIT 1";
            $public_key = $connection->fetchOne($query) ?: '';
        }
        
        return $public_key;
    }
    
    function get_payment_methods()
    {
        $payment_methods = $this->scopeConfig->getValue(
            "payment/culqi/payment_methods",
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        ) ?? '';

        if (empty($payment_methods)) {
            $resource = ObjectManager::getInstance()->get('Magento\\Framework\\App\\ResourceConnection');
            $connection = $resource->getConnection();
            $tableName = $resource->getTableName('core_config_data');
            $query = "SELECT value FROM $tableName WHERE path = 'payment/culqi/payment_methods' LIMIT 1";
            $payment_methods = $connection->fetchOne($query) ?: '';
        }

        $payment_methods = explode(',', $payment_methods);
        
        return $payment_methods;
    }

    /**
     * Verify JWT token
     * 
     * @param string $token
     * @return bool
     */
    public function verify_jwt_token($token)
    {
        if (!is_string($token) || trim($token) === '') {
            $this->logTokenVerification('Token vacío.');
            return false;
        }

        try {
            $rsa_sk_plugin = $this->getConfigValueWithFallback('payment/culqi/rsa_sk_plugin');

            if (empty($rsa_sk_plugin)) {
                $this->logTokenVerification('RSA ID no configurado.');
                return false;
            }

            // Decrypt the token
            $decryptedData = $this->decrypt_data_with_rsa($token, $rsa_sk_plugin);
            if (!$decryptedData) {
                $this->logTokenVerification('No se pudo desencriptar el token.');
                return false;
            }

            $data = json_decode($decryptedData, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                $this->logTokenVerification('Token con formato JSON inválido.');
                return false;
            }

            if (isset($data['pk'])) {
                $data['pk'] = (string) $data['pk'];
            } elseif (isset($data['data'])) {
                $data['pk'] = (string) $data['data'];
                $this->logTokenVerification('Token con campo legacy "data".');
            }

            if (!isset($data['exp']) || !is_numeric($data['exp']) || empty($data['pk'])) {
                $this->logTokenVerification('Token sin campos requeridos.');
                return false;
            }

            // Check if token has expired
            if (time() > (int) $data['exp']) {
                $this->logTokenVerification('Token expirado.');
                return false;
            }

            // Verify public key matches using constant-time comparison
            $public_key = (string) $this->get_public_key();
            if ($public_key === '' || !hash_equals($public_key, $data['pk'])) {
                $this->logTokenVerification('Public key no coincide.');
                return false;
            }

            $this->logTokenVerification('Token válido.');
            return true;
        } catch (\Throwable $e) {
            $this->logTokenVerification('Error verificando token.', ['exception' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Get config value with DB fallback
     *
     * @param string $path
     * @return string
     */
    private function getConfigValueWithFallback(string $path): string
    {
        $value = $this->scopeConfig->getValue(
            $path,
            \Magento\Store\Model\ScopeInterface::SCOPE_STORE
        ) ?? '';

        if (!empty($value)) {
            return $value;
        }

        $resource = ObjectManager::getInstance()->get('Magento\\Framework\\App\\ResourceConnection');
        $connection = $resource->getConnection();
        $tableName = $resource->getTableName('core_config_data');
        $query = "SELECT value FROM $tableName WHERE path = :path LIMIT 1";

        return $connection->fetchOne($query, ['path' => $path]) ?: '';
    }

    /**
     * Log token verification events
     *
     * @param string $message
     * @param array $context
     * @return void
     */
    private function logTokenVerification(string $message, array $context = []): void
    {
        $this->culqiLogger->info('TokenVerification', $message, $context);
    }

    /**
     * Decrypt data with RSA private key
     * 
     * @param string $encryptedData
     * @param string $privateKeyString
     * @return string|null
     */
    private function decrypt_data_with_rsa($encryptedData, $privateKeyString)
    {
        try {
            $encryptedData = base64_decode((string) $encryptedData, true);
            if ($encryptedData === false) {
                throw new \Exception('Invalid base64 token payload');
            }
            
            $privateKey = openssl_pkey_get_private($privateKeyString);
            if ($privateKey === false) {
                throw new \Exception("Invalid private key: " . openssl_error_string());
            }

            $decrypted = '';
            $result = openssl_private_decrypt($encryptedData, $decrypted, $privateKey, OPENSSL_PKCS1_OAEP_PADDING);
            
            if (PHP_VERSION_ID < 80000) {
                openssl_free_key($privateKey);
            }

            if ($result === false) {
                throw new \Exception("Decryption failed: " . openssl_error_string());
            }

            return $decrypted;
        } catch (\Throwable $e) {
            $this->culqiLogger->error('Helper', 'RSA decryption failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Get payment type from transaction ID
     * 
     * @param string $id
     * @return string
     */
    public function get_payment_type($id)
    {
        $type = (substr($id, 0, 4) === "ord_") ? "order" : "charge";
        return $type;
    }
}
