<?php

namespace App\\Services;

use RuntimeException;

class CertificateLiveConnection
{
    /**
     * Retrieve the leaf certificate presented by the configured TLS endpoint.
     */
    public function retrieve(string $host, int $port, string $serverName): string
    {
        $context = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => true,
                'SNI_server_name' => $serverName,
                'peer_name' => $serverName,
            ],
        ]);

        $socket = @stream_socket_client(
            'tls://'.$host.':'.$port,
            $errorCode,
            $errorMessage,
            3,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            throw new RuntimeException('Unable to retrieve the live NGINX certificate: '.$errorMessage);
        }

        try {
            $parameters = stream_context_get_params($socket);
            $certificate = $parameters['options']['ssl']['peer_certificate'] ?? null;

            if (! $certificate || ! openssl_x509_export($certificate, $certificatePem)) {
                throw new RuntimeException('The live NGINX endpoint did not present a readable certificate.');
            }

            return $certificatePem;
        } finally {
            fclose($socket);
        }
    }
}
