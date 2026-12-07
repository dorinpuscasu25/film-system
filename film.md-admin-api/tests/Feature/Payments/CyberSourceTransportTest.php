<?php

namespace Tests\Feature\Payments;

use App\Services\Payments\CyberSource\CyberSourceSdkFactory;
use App\Services\Payments\CyberSource\LaravelCyberSourceTransport;
use RuntimeException;
use Tests\TestCase;
use Victoriabank\CyberSource\OfficialSdkTransport;

/**
 * Which transport reaches CyberSource: the official SDK (JWT v2 + Message-Level Encryption) in
 * production, the bank SDK's signer over Laravel's HTTP client for the simulator and by default in TEST.
 */
class CyberSourceTransportTest extends TestCase
{
    private ?string $certPath = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.cybersource' => [
            ...config('services.cybersource'),
            'merchant_id' => 'film_test001', 'key_id' => '00000000-0000-0000-0000-000000000000',
            'shared_secret' => base64_encode(str_repeat('k', 32)), 'target_origins' => ['https://filmoteca.md'],
            'environment' => 'test', 'base_url' => null, 'transport' => null, 'mle_request' => null, 'mle_request_cert_path' => null,
        ]]);
    }

    protected function tearDown(): void
    {
        if ($this->certPath !== null && is_file($this->certPath)) {
            unlink($this->certPath);
        }
        parent::tearDown();
    }

    public function test_test_environment_uses_the_builtin_transport_by_default(): void
    {
        $factory = new CyberSourceSdkFactory;

        $this->assertSame('builtin', $factory->transportName());
        $this->assertInstanceOf(LaravelCyberSourceTransport::class, $factory->transport());
    }

    public function test_the_token_service_and_searches_get_plain_json_and_payments_get_hal_json(): void
    {
        \Illuminate\Support\Facades\Http::fake(['*' => \Illuminate\Support\Facades\Http::response(['id' => 'x'], 200)]);
        $transport = (new CyberSourceSdkFactory)->transport();

        $transport->request('PATCH', '/tms/v2/customers/C1/payment-instruments/P1', ['default' => true]);
        $transport->request('GET', '/tms/v2/customers/C1/payment-instruments/P1');
        $transport->request('POST', '/tss/v2/searches', ['query' => 'x']);
        $transport->request('GET', '/pts/v2/payments/123');

        $accepts = collect(\Illuminate\Support\Facades\Http::recorded())->map(fn ($pair) => $pair[0]->header('Accept')[0])->all();
        $this->assertSame([
            'application/json;charset=utf-8',
            'application/json;charset=utf-8',
            'application/json;charset=utf-8',
            'application/hal+json;charset=utf-8',
        ], $accepts);
    }

    public function test_the_official_transport_can_be_chosen_in_test_without_mle(): void
    {
        config(['services.cybersource.transport' => 'official']);
        $factory = new CyberSourceSdkFactory;

        $transport = $factory->transport();

        $this->assertInstanceOf(OfficialSdkTransport::class, $transport);
        $this->assertSame('https://apitest.cybersource.com', $transport->baseUrl());
        $this->assertFalse($factory->requestMleEnabled());
    }

    public function test_production_always_uses_the_official_transport_and_refuses_to_run_without_the_mle_certificate(): void
    {
        config(['services.cybersource.environment' => 'production', 'services.cybersource.transport' => 'builtin']);
        $factory = new CyberSourceSdkFactory;

        $this->assertSame('official', $factory->transportName());
        $this->assertTrue($factory->requestMleEnabled());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CYBERSOURCE_MLE_REQUEST_CERT_PATH');
        $factory->transport();
    }

    public function test_production_with_request_mle_builds_the_official_transport(): void
    {
        config(['services.cybersource.environment' => 'production', 'services.cybersource.mle_request_cert_path' => $this->mleCertificate()]);
        $factory = new CyberSourceSdkFactory;

        $transport = $factory->transport();

        $this->assertInstanceOf(OfficialSdkTransport::class, $transport);
        $this->assertSame('https://api.cybersource.com', $transport->baseUrl());
    }

    public function test_explicitly_switching_mle_off_in_production_is_refused_by_the_bank_sdk(): void
    {
        config(['services.cybersource.environment' => 'production', 'services.cybersource.mle_request' => 'false']);

        $this->expectException(\InvalidArgumentException::class);
        (new CyberSourceSdkFactory)->transport();
    }

    public function test_the_simulator_keeps_the_builtin_transport(): void
    {
        config(['services.cybersource.base_url' => 'http://127.0.0.1:8770', 'services.cybersource.transport' => 'official']);

        $this->assertSame('builtin', (new CyberSourceSdkFactory)->transportName());
    }

    /** A self-signed certificate standing in for CyberSource's public MLE certificate. */
    private function mleCertificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'CyberSource_SJC_US'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        openssl_x509_export($cert, $pem);
        $this->certPath = tempnam(sys_get_temp_dir(), 'mle').'.pem';
        file_put_contents($this->certPath, $pem);

        return $this->certPath;
    }
}
