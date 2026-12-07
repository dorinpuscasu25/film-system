<?php

namespace App\Services\Payments\CyberSource;

use CyberSource\ApiClient;
use CyberSource\Authentication\Core\MerchantConfiguration;
use CyberSource\Configuration;
use CyberSource\Logging\LogConfiguration;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Victoriabank\CyberSource\Client;
use Victoriabank\CyberSource\OfficialSdkTransport;
use Victoriabank\CyberSource\Transport;
use Victoriabank\CyberSource\VbCyberSource;

/**
 * Builds the Victoriabank CyberSource SDK from config. Tests swap the transport with
 * useTransport(); everything else (request building, rule checks R1–R13, JWT
 * verification, result interpretation) stays the bank's own code.
 */
class CyberSourceSdkFactory
{
    public const TRANSPORT_OFFICIAL = 'official';

    public const TRANSPORT_BUILTIN = 'builtin';

    protected ?Transport $transport = null;

    public function isConfigured(): bool
    {
        $config = $this->config();

        return filled($config['merchant_id'] ?? null)
            && filled($config['key_id'] ?? null)
            && filled($config['shared_secret'] ?? null)
            && ($config['target_origins'] ?? []) !== [];
    }

    public function useTransport(?Transport $transport): void
    {
        $this->transport = $transport;
    }

    public function make(string $currency): VbCyberSource
    {
        $config = $this->config();
        $acceptAttempted = $config['accept_attempted_3ds'] ?? null;

        // Every call is also kept, redacted, as test evidence for the bank (EvidenceRecorder).
        $transport = new RecordingCyberSourceTransport($this->transport(), app(EvidenceRecorder::class));

        return new VbCyberSource($transport, strtoupper($currency), true, $acceptAttempted === null ? null : (bool) $acceptAttempted);
    }

    public function transport(): Transport
    {
        if ($this->transport !== null) {
            return $this->transport;
        }

        if (! $this->isConfigured()) {
            throw new RuntimeException('CyberSource is not configured.');
        }

        $config = $this->config();

        if ($this->transportName() === self::TRANSPORT_OFFICIAL) {
            $client = $this->officialApiClient($config);
            // In TEST without MLE the bank SDK only raises a notice ("test with MLE before production");
            // Laravel would turn it into an exception, so it is logged instead. Production without MLE
            // is still refused by the SDK itself.
            set_error_handler(function (int $level, string $message): bool {
                Log::notice($message);

                return true;
            }, E_USER_NOTICE);
            try {
                return $this->transport = new OfficialSdkTransport($client);
            } finally {
                restore_error_handler();
            }
        }

        // The SDK client only signs (JWT v2, HS256); Laravel sends the request. The SDK client refuses
        // 'production' because it has no Message-Level Encryption: production uses the official transport.
        $signer = new Client(
            (string) $config['merchant_id'],
            (string) $config['key_id'],
            (string) $config['shared_secret'],
            (string) ($config['environment'] ?? 'test'),
            filled($config['base_url'] ?? null) ? (string) $config['base_url'] : null,
        );

        return $this->transport = new LaravelCyberSourceTransport($signer, max(10, (int) ($config['timeout'] ?? 65)));
    }

    /**
     * 'official' (official CyberSource SDK: JWT v2 + MLE) or 'builtin' (bank SDK signer + Laravel HTTP).
     * Production always uses the official one; the simulator (base_url) always the built-in one.
     */
    public function transportName(): string
    {
        $config = $this->config();
        if (filled($config['base_url'] ?? null)) {
            return self::TRANSPORT_BUILTIN;
        }
        if ($this->isProduction()) {
            return self::TRANSPORT_OFFICIAL;
        }

        return strtolower((string) ($config['transport'] ?? '')) === self::TRANSPORT_OFFICIAL ? self::TRANSPORT_OFFICIAL : self::TRANSPORT_BUILTIN;
    }

    public function isProduction(): bool
    {
        return strtolower((string) ($this->config()['environment'] ?? 'test')) === 'production';
    }

    /** Request MLE: on by default in production, off by default in TEST (unless configured). */
    public function requestMleEnabled(): bool
    {
        $value = $this->config()['mle_request'] ?? null;

        return $value === null || $value === '' ? $this->isProduction() : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The official SDK's ApiClient: JWT v2 with the REST shared secret, request MLE with CyberSource's
     * public certificate, optional response MLE, SDK logging off (no card data in files).
     */
    public function officialApiClient(array $config): ApiClient
    {
        if (! class_exists(ApiClient::class)) {
            throw new RuntimeException('The official CyberSource SDK is missing: composer require cybersource/rest-client-php.');
        }
        $merchant = new MerchantConfiguration;
        $merchant->setAuthenticationType('JWT');
        $merchant->setJwtKeyType('SHARED_SECRET');
        $merchant->setMerchantID((string) $config['merchant_id']);
        $merchant->setApiKeyID((string) $config['key_id']);
        $merchant->setSecretKey((string) $config['shared_secret']);
        $merchant->setRunEnvironment($this->isProduction() ? 'api.cybersource.com' : 'apitest.cybersource.com');
        $log = new LogConfiguration;
        $log->enableLogging(false);
        $merchant->setLogConfiguration($log);

        if ($this->requestMleEnabled()) {
            $cert = (string) ($config['mle_request_cert_path'] ?? '');
            if ($cert === '' || ! is_readable($cert)) {
                throw new RuntimeException('CyberSource request MLE is on but CYBERSOURCE_MLE_REQUEST_CERT_PATH does not point to a readable certificate.');
            }
            $merchant->setEnableRequestMLEForOptionalApisGlobally(true);
            $merchant->setMleForRequestPublicCertPath($cert);
            if (filled($config['mle_request_key_alias'] ?? null)) {
                $merchant->setRequestMleKeyAlias((string) $config['mle_request_key_alias']);
            }
        }
        if ((bool) ($config['mle_response'] ?? false)) {
            $merchant->setEnableResponseMleGlobally(true);
            $merchant->setResponseMleKID((string) ($config['mle_response_kid'] ?? ''));
            $merchant->setResponseMlePrivateKeyFilePath((string) ($config['mle_response_private_key_path'] ?? ''));
            if (filled($config['mle_response_private_key_password'] ?? null)) {
                $merchant->setResponseMlePrivateKeyFilePassword((string) $config['mle_response_private_key_password']);
            }
        }
        $merchant->validateMerchantData();

        $api = (new Configuration)->setHost($merchant->getHost());
        $api->setCurlTimeout(max(10, (int) ($config['timeout'] ?? 65)));
        $api->setCurlConnectTimeout(10);

        return new ApiClient($api, $merchant);
    }

    protected function config(): array
    {
        return (array) config('services.cybersource', []);
    }
}
