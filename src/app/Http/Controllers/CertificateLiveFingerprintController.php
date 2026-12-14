<?php

namespace App\\Http\\Controllers;

use App\\Services\\CertificateLiveConnection;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;
use RuntimeException;

class CertificateLiveFingerprintController extends Controller
{
    public function __invoke(
        Request $request,
        CertificateLiveConnection $connection,
    ): JsonResponse {
        $validated = $request->validate([
            'server_name' => [
                'required',
                'string',
                'max:253',
                'regex:/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i',
            ],
        ]);

        $target = config('certificates.targets.tech-bench-web');
        $host = $target['verification_host'] ?? null;
        $port = (int) ($target['verification_port'] ?? 443);

        if (! is_string($host) || $host !== 'nginx' || $port !== 443) {
            throw new RuntimeException('The NGINX live-certificate verification target is not configured correctly.');
        }

        $certificatePem = $connection->retrieve($host, $port, $validated['server_name']);
        $certificate = openssl_x509_read($certificatePem);
        $fingerprint = $certificate ? openssl_x509_fingerprint($certificate, 'sha256') : false;

        if (! is_string($fingerprint) || $fingerprint === '') {
            throw new RuntimeException('The live NGINX endpoint did not present a readable certificate.');
        }

        return response()->json([
            'target' => 'tech-bench-web',
            'fingerprint' => strtolower($fingerprint),
        ]);
    }
}
