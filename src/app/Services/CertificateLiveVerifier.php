<?php

namespace App\Services;

use RuntimeException;

class CertificateLiveVerifier
{
    public function __construct(
        private CertificateLiveConnection $connection,
    ) {}

    /**
     * Verify the leaf certificate currently served by NGINX using its SHA-256
     * fingerprint. Certificate trust is not evaluated so private CAs work.
     */
    public function verify(string $certificateBundle, array $target): string
    {
        if (! preg_match(
            '/-----BEGIN CERTIFICATE-----\s+.+?\s+-----END CERTIFICATE-----/s',
            $certificateBundle,
            $matches,
        )) {
            throw new RuntimeException('The deployed certificate bundle does not contain a leaf certificate.');
        }

        $expectedCertificate = openssl_x509_read($matches[0]);
        $expectedFingerprint = $expectedCertificate
            ? openssl_x509_fingerprint($expectedCertificate, 'sha256')
            : false;

        if (! is_string($expectedFingerprint) || $expectedFingerprint === '') {
            throw new RuntimeException('Unable to calculate the deployed certificate fingerprint.');
        }

        $details = openssl_x509_parse($expectedCertificate);
        $serverName = $this->serverName($details ?: []);
        $host = $target['verification_host'] ?? null;
        $port = (int) ($target['verification_port'] ?? 443);

        if (! is_string($host) || $host !== 'nginx' || $port !== 443 || $serverName === null) {
            throw new RuntimeException('The NGINX live-certificate verification target is not configured correctly.');
        }

        $lastError = 'The live NGINX certificate could not be retrieved.';

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            try {
                $liveCertificatePem = $this->connection->retrieve($host, $port, $serverName);
                $liveCertificate = openssl_x509_read($liveCertificatePem);
                $liveFingerprint = $liveCertificate
                    ? openssl_x509_fingerprint($liveCertificate, 'sha256')
                    : false;

                if (
                    is_string($liveFingerprint) &&
                    hash_equals(strtolower($expectedFingerprint), strtolower($liveFingerprint))
                ) {
                    return strtolower($liveFingerprint);
                }

                $lastError = 'The live NGINX certificate does not match the deployed certificate.';
            } catch (RuntimeException $exception) {
                $lastError = $exception->getMessage();
            }

            if ($attempt < 5) {
                usleep(500_000);
            }
        }

        throw new RuntimeException($lastError);
    }

    private function serverName(array $details): ?string
    {
        $subjectAltName = $details['extensions']['subjectAltName'] ?? '';

        if (is_string($subjectAltName) && preg_match_all('/DNS:([^,\s]+)/', $subjectAltName, $matches)) {
            foreach ($matches[1] as $name) {
                return str_starts_with($name, '*.')
                    ? 'certificate-check.'.substr($name, 2)
                    : $name;
            }
        }

        $commonName = $details['subject']['CN'] ?? null;

        if (is_string($commonName) && $commonName !== '') {
            return str_starts_with($commonName, '*.')
                ? 'certificate-check.'.substr($commonName, 2)
                : $commonName;
        }

        return null;
    }
}
