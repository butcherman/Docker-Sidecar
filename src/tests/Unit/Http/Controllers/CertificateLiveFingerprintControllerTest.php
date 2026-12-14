<?php

namespace Tests\Unit\Http\Controllers;

use App\Http\Controllers\CertificateLiveFingerprintController;
use App\Services\CertificateLiveConnection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class CertificateLiveFingerprintControllerTest extends TestCase
{
    public function test_it_returns_the_fingerprint_of_the_live_nginx_certificate(): void
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $csr = openssl_csr_new(['commonName' => 'portal.example.test'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 30);
        openssl_x509_export($certificate, $certificatePem);
        $fingerprint = strtolower(openssl_x509_fingerprint($certificate, 'sha256'));

        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldReceive('retrieve')
            ->once()
            ->with('nginx', 443, 'portal.example.test')
            ->andReturn($certificatePem);

        $request = Request::create('/api/certificates/tech-bench-web/fingerprint', 'GET', [
            'server_name' => 'portal.example.test',
        ]);

        $response = (new CertificateLiveFingerprintController)($request, $connection);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'target' => 'tech-bench-web',
            'fingerprint' => $fingerprint,
        ], $response->getData(true));
    }

    public function test_it_rejects_invalid_server_names_before_connecting(): void
    {
        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldNotReceive('retrieve');

        $request = Request::create('/api/certificates/tech-bench-web/fingerprint', 'GET', [
            'server_name' => 'https://attacker.example.test/path',
        ]);

        try {
            (new CertificateLiveFingerprintController)($request, $connection);
            $this->fail('An invalid server name should be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('server_name', $exception->errors());
        }
    }
}
