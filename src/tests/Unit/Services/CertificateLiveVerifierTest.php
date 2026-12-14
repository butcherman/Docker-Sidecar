<?php

namespace Tests\\Unit\\Services;

use App\\Services\\CertificateLiveConnection;
use App\\Services\\CertificateLiveVerifier;
use Mockery;
use RuntimeException;
use Tests\\TestCase;

class CertificateLiveVerifierTest extends TestCase
{
    public function test_it_accepts_the_matching_live_certificate_fingerprint(): void
    {
        [$certificatePem] = $this->certificatePair();
        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldReceive('retrieve')
            ->once()
            ->with('nginx', 443, 'example.test')
            ->andReturn($certificatePem);

        (new CertificateLiveVerifier($connection))->verify($certificatePem, $this->target());
        $this->assertTrue(true);
    }

    public function test_it_rejects_a_different_live_certificate_fingerprint(): void
    {
        [$expectedCertificate] = $this->certificatePair();
        [$liveCertificate] = $this->certificatePair();
        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldReceive('retrieve')
            ->times(5)
            ->with('nginx', 443, 'example.test')
            ->andReturn($liveCertificate);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match the deployed certificate');

        (new CertificateLiveVerifier($connection))->verify($expectedCertificate, $this->target());
    }

    public function test_it_rejects_a_bundle_without_a_leaf_certificate(): void
    {
        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldNotReceive('retrieve');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not contain a leaf certificate');

        (new CertificateLiveVerifier($connection))->verify('not a certificate', $this->target());
    }

    public function test_it_rejects_an_unapproved_verification_endpoint(): void
    {
        [$certificatePem] = $this->certificatePair();
        $connection = Mockery::mock(CertificateLiveConnection::class);
        $connection->shouldNotReceive('retrieve');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('verification target is not configured correctly');

        (new CertificateLiveVerifier($connection))->verify(
            $certificatePem,
            ['verification_host' => 'external.example.test', 'verification_port' => 443],
        );
    }

    private function target(): array
    {
        return [
            'verification_host' => 'nginx',
            'verification_port' => 443,
        ];
    }

    private function certificatePair(): array
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);

        openssl_pkey_export($key, $privateKey);
        $csr = openssl_csr_new(['commonName' => 'example.test'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 30);
        openssl_x509_export($certificate, $certificatePem);

        return [$certificatePem, $privateKey];
    }
}
