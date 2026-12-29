<?php

declare(strict_types=1);

namespace Culqi\Pago\Model;

use Psr\Log\LoggerInterface;

class Logger
{
    private LoggerInterface $logger;

    /**
     * Keys matched by case-insensitive substring.
     *
     * @var string[]
     */
    private array $sensitiveFields = [
        'access_token',
        'accesstoken',
        'api_key',
        'apikey',
        'authorization',
        'bearer',
        'card_number',
        'cardnumber',
        'client_secret',
        'clientsecret',
        'email',
        'family_name',
        'given_name',
        'order_key',
        'password',
        'phone',
        'postal_code',
        'private_key',
        'privatekey',
        'public_key',
        'publickey',
        'refresh_token',
        'refreshtoken',
        'rsa_pk',
        'rsa_pk_culqi',
        'rsa_plugin_sk',
        'rsa_sk',
        'rsa_sk_plugin',
        'secret',
        'secure_key',
        'token',
        'x-api-key',
        'x-apikey',
        'x-auth-token',
        'x-authtoken',
    ];

    /**
     * Short keys matched only by exact lowercase name to avoid false positives
     * (e.g., matching "ip" inside "shipping_address").
     *
     * @var string[]
     */
    private array $exactSensitiveFields = [
        'cvv',
        'cvv2',
        'cvc',
        'cvc2',
        'pk',
        'ip',
        'cip',
        'pin',
        'pan',
        'pwd',
        'ssn',
        'line1',
        'line2',
    ];

    /**
     * URL query parameters masked before logging.
     *
     * @var string[]
     */
    private array $sensitiveUrlParams = [
        'token',
        'key',
        'secure_key',
        'order_key',
        'authorization',
        'secret',
        'password',
    ];

    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
    }

    public function debug(string $module, string $message, array $context = []): void
    {
        $this->log('debug', $module, $message, $context);
    }

    public function info(string $module, string $message, array $context = []): void
    {
        $this->log('info', $module, $message, $context);
    }

    public function notice(string $module, string $message, array $context = []): void
    {
        $this->log('notice', $module, $message, $context);
    }

    public function warning(string $module, string $message, array $context = []): void
    {
        $this->log('warning', $module, $message, $context);
    }

    public function error(string $module, string $message, array $context = []): void
    {
        $this->log('error', $module, $message, $context);
    }

    public function critical(string $module, string $message, array $context = []): void
    {
        $this->log('critical', $module, $message, $context);
    }

    /**
     * Recursively sanitize context arrays, masking PII, secrets and URL tokens.
     *
     * @param array<int|string, mixed> $data
     * @param int $depth
     * @return array<int|string, mixed>
     */
    public function sanitize(array $data, int $depth = 0): array
    {
        if ($depth > 10) {
            return ['**MAX_DEPTH**'];
        }

        $sanitized = [];
        foreach ($data as $key => $value) {
            if ($this->isSensitiveKey((string) $key)) {
                $sanitized[$key] = '***MASKED***';
            } elseif (is_array($value)) {
                $sanitized[$key] = $this->sanitize($value, $depth + 1);
            } elseif (is_string($value) && filter_var($value, FILTER_VALIDATE_URL)) {
                $sanitized[$key] = $this->sanitizeUrl($value);
            } elseif (is_string($value) && $this->looksLikeSensitiveString($value)) {
                $sanitized[$key] = $this->maskString($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = $this->sanitizeUrlsInText($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    public function sanitizeUrl(string $url): string
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return $url;
        }

        parse_str($query, $params);
        if (!is_array($params) || empty($params)) {
            return $url;
        }

        $changed = false;
        foreach ($params as $paramKey => $paramVal) {
            $lowerParam = strtolower((string) $paramKey);
            if (in_array($lowerParam, $this->sensitiveUrlParams, true)) {
                $params[$paramKey] = '***MASKED***';
                $changed = true;
            }
        }

        if (!$changed) {
            return $url;
        }

        $base = explode('?', $url, 2)[0];
        $fragment = parse_url($url, PHP_URL_FRAGMENT);
        $rebuilt = $base . '?' . http_build_query($params);
        if (is_string($fragment) && $fragment !== '') {
            $rebuilt .= '#' . $fragment;
        }

        return $rebuilt;
    }

    private function log(string $level, string $module, string $message, array $context = []): void
    {
        $sanitizedContext = $this->sanitize($context);
        $formattedMessage = $this->formatMessage($module, $this->sanitizeUrlsInText($message), $sanitizedContext);

        switch ($level) {
            case 'debug':
                $this->logger->debug($formattedMessage);
                break;
            case 'info':
                $this->logger->info($formattedMessage);
                break;
            case 'notice':
                $this->logger->notice($formattedMessage);
                break;
            case 'warning':
                $this->logger->warning($formattedMessage);
                break;
            case 'critical':
                $this->logger->critical($formattedMessage);
                break;
            default:
                $this->logger->error($formattedMessage);
                break;
        }
    }

    private function isSensitiveKey(string $key): bool
    {
        $lowerKey = strtolower($key);
        if (in_array($lowerKey, $this->exactSensitiveFields, true)) {
            return true;
        }

        foreach ($this->sensitiveFields as $field) {
            if (str_contains($lowerKey, strtolower($field))) {
                return true;
            }
        }

        return false;
    }

    private function looksLikeSensitiveString(string $value): bool
    {
        if (str_contains($value, '-----BEGIN ')) {
            return true;
        }
        if (filter_var($value, FILTER_VALIDATE_URL)) {
            return false;
        }
        if (preg_match('/^[A-Za-z0-9\-_]{10,}\.[A-Za-z0-9\-_]{10,}\.[A-Za-z0-9\-_]{10,}$/', $value) === 1) {
            return true;
        }
        if (preg_match('/^[A-Za-z0-9=+\/_-]{50,}$/', $value) === 1) {
            return true;
        }

        return false;
    }

    private function maskString(string $value): string
    {
        if (str_contains($value, '-----BEGIN ')) {
            return '***MASKED***';
        }
        if (strlen($value) <= 8) {
            return '***';
        }

        return substr($value, 0, 8) . '***';
    }

    private function sanitizeUrlsInText(string $text): string
    {
        if (!str_contains($text, 'http://') && !str_contains($text, 'https://')) {
            return $text;
        }

        return (string) preg_replace_callback(
            '/https?:\/\/[^\s"\'<>]+/i',
            fn (array $matches): string => $this->sanitizeUrl($matches[0]),
            $text
        );
    }

    /**
     * @param array<int|string, mixed> $context
     */
    private function formatMessage(string $module, string $message, array $context): string
    {
        $prefix = '[Culqi][' . $module . '] ' . $message;
        if (empty($context)) {
            return $prefix;
        }

        $encoded = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return $prefix . ' | Context: [JSON_ENCODE_FAILED]';
        }

        return $prefix . ' | Context: ' . $encoded;
    }
}
