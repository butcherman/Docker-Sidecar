<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CertificateDeploymentManager
{
    private const TARGET = 'tech-bench-web';

    public function __construct(
        private CertificateLiveVerifier $liveVerifier,
    ) {}

    /**
     * Install a previously validated certificate on the fixed web target.
     *
     * The certificate and chain are written as a full-chain PEM because the
     * NGINX configuration references one certificate file.
     *
     * @return array{target: string, status: string, fingerprint: string}
     */
    public function install(
        string $certificate,
        string $privateKey,
        ?string $chain = null,
    ): array {
        $target = config('certificates.targets.'.self::TARGET);

        if (! is_array($target)) {
            throw new RuntimeException('The certificate target is not configured.');
        }

        $this->validateMaterial($certificate, $privateKey, $chain);

        $directory = $target['directory'] ?? null;

        if (! is_string($directory) || $directory === '' || ! is_dir($directory)) {
            throw new RuntimeException('The certificate storage directory is unavailable.');
        }

        if (is_link($directory)) {
            throw new RuntimeException('The certificate storage directory cannot be a symbolic link.');
        }

        $certificatePath = $this->targetPath($directory, $target['certificate']);
        $privateKeyPath = $this->targetPath($directory, $target['private_key']);
        $privateDirectory = dirname($privateKeyPath);

        if (! is_dir($privateDirectory) && ! mkdir($privateDirectory, 0700, true) && ! is_dir($privateDirectory)) {
            throw new RuntimeException('Unable to prepare the private-key directory.');
        }

        // Reject symlinks in every managed directory, not only the final files.
        foreach ([
            $privateDirectory,
            $directory.'/.certificate-staging',
            $directory.'/.certificate-backups',
        ] as $managedDirectory) {
            if (is_link($managedDirectory)) {
                throw new RuntimeException('A certificate storage directory cannot be a symbolic link.');
            }
        }

        $lockPath = $directory.'/.certificate-deployment.lock';

        if (is_link($lockPath)) {
            throw new RuntimeException('The certificate deployment lock cannot be a symbolic link.');
        }

        $lock = fopen($lockPath, 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unable to acquire the certificate deployment lock.');
        }

        try {
            return $this->deploy(
                $target,
                $directory,
                $certificatePath,
                $privateKeyPath,
                $certificate."\n".($chain ? trim($chain)."\n" : ''),
                $privateKey,
            );
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function deploy(
        array $target,
        string $directory,
        string $certificatePath,
        string $privateKeyPath,
        string $fullChain,
        string $privateKey,
    ): array {
        $id = (string) Str::uuid();
        $stagingDirectory = $directory.'/.certificate-staging/'.$id;
        $backupDirectory = $directory.'/.certificate-backups/'.$id;

        if (! mkdir($stagingDirectory, 0700, true)) {
            throw new RuntimeException('Unable to create certificate staging directory.');
        }

        $backedUp = [];
        $activationStarted = false;
        $rollbackSucceeded = false;

        try {
            $stagedCertificate = $stagingDirectory.'/server.crt';
            $stagedPrivateKey = $stagingDirectory.'/server.key';

            $this->writeFile($stagedCertificate, $fullChain, 0644);
            $this->writeFile($stagedPrivateKey, $privateKey, 0640);

            $groupId = (int) ($target['nginx_group_id'] ?? 101);

            $effectiveUserId = function_exists('posix_geteuid')
                ? posix_geteuid()
                : getmyuid();

            if (
                ($effectiveUserId === 0 && ! chown($stagedPrivateKey, 0)) ||
                ! chgrp($stagedPrivateKey, $groupId)
            ) {
                throw new RuntimeException('Unable to set private-key ownership.');
            }

            foreach ([$certificatePath, $privateKeyPath] as $path) {
                if (is_link($path)) {
                    throw new RuntimeException('An active certificate path is a symbolic link.');
                }
            }

            if (! mkdir($backupDirectory, 0700, true)) {
                throw new RuntimeException('Unable to create certificate backup directory.');
            }

            foreach ([
                'certificate' => $certificatePath,
                'private_key' => $privateKeyPath,
            ] as $name => $path) {
                if (is_file($path)) {
                    if (! copy($path, $backupDirectory.'/'.$name)) {
                        throw new RuntimeException('Unable to back up the active certificate files.');
                    }

                    $backedUp[$name] = true;
                } else {
                    $backedUp[$name] = false;
                }
            }

            // Activation begins here; failures before this point must not touch active files.
            $activationStarted = true;

            if (! rename($stagedCertificate, $certificatePath)) {
                throw new RuntimeException('Unable to activate the certificate.');
            }

            if (! rename($stagedPrivateKey, $privateKeyPath)) {
                throw new RuntimeException('Unable to activate the private key.');
            }

            $this->runNginxCommand($target, 'nginx', '-t');
            $this->runNginxCommand($target, 'nginx', '-s', 'reload');
            $fingerprint = $this->liveVerifier->verify($fullChain, $target);

            return [
                'target' => self::TARGET,
                'status' => 'installed',
                'fingerprint' => $fingerprint,
            ];
        } catch (Throwable $exception) {
            if ($activationStarted) {
                try {
                    $this->restore(
                        $backupDirectory,
                        $certificatePath,
                        $privateKeyPath,
                        $backedUp,
                        (int) ($target['nginx_group_id'] ?? 101),
                    );

                    $rollbackSucceeded = true;

                    try {
                        $this->runNginxCommand($target, 'nginx', '-s', 'reload');
                    } catch (Throwable) {
                        // The files are restored; retain the original deployment error.
                    }
                } catch (Throwable $rollbackException) {
                    throw new RuntimeException(
                        'Certificate deployment failed and rollback was unsuccessful. '.
                        'Recovery files have been preserved at: '.$backupDirectory,
                        previous: $rollbackException,
                    );
                }
            }

            throw $exception;
        } finally {
            $this->removeDirectory($stagingDirectory);

            // A successful rollback makes its temporary backup redundant.
            // Preserve backups after successful deployments and failed rollbacks.
            if ($rollbackSucceeded || ! $activationStarted) {
                $this->removeDirectory($backupDirectory);
            }
        }
    }

    private function validateMaterial(
        string $certificate,
        string $privateKey,
        ?string $chain,
    ): void {
        $leaf = openssl_x509_read($certificate);
        $key = openssl_pkey_get_private($privateKey);

        if ($leaf === false || $key === false) {
            throw new RuntimeException('The certificate or private key is not valid PEM material.');
        }

        if (! openssl_x509_check_private_key($leaf, $key)) {
            throw new RuntimeException('The certificate does not match the supplied private key.');
        }

        if ($chain !== null && trim($chain) !== '') {
            $matches = [];
            preg_match_all(
                '/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s',
                $chain,
                $matches,
            );

            if ($matches[0] === [] || count($matches[0]) * 2 !== substr_count($chain, '-----BEGIN CERTIFICATE-----') + substr_count($chain, '-----END CERTIFICATE-----')) {
                throw new RuntimeException('The certificate chain contains invalid PEM data.');
            }

            foreach ($matches[0] as $pem) {
                if (openssl_x509_read($pem) === false) {
                    throw new RuntimeException('The certificate chain contains an invalid certificate.');
                }
            }
        }
    }

    private function targetPath(string $directory, mixed $relativePath): string
    {
        if (
            ! is_string($relativePath) ||
            $relativePath === '' ||
            str_contains($relativePath, '..') ||
            str_starts_with($relativePath, '/') ||
            str_contains($relativePath, '\\')
        ) {
            throw new RuntimeException('The configured certificate path is invalid.');
        }

        return rtrim($directory, '/').'/'.$relativePath;
    }

    private function writeFile(string $path, string $contents, int $permissions): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) === false || ! chmod($path, $permissions)) {
            throw new RuntimeException('Unable to write staged certificate material.');
        }
    }

    private function runNginxCommand(array $target, string ...$arguments): void
    {
        $container = $target['nginx_container'] ?? null;

        if ($container !== 'nginx') {
            throw new RuntimeException('The configured NGINX target is not allowed.');
        }

        $result = Process::timeout(30)->run([
            'docker',
            'exec',
            'nginx',
            ...$arguments,
        ]);

        if ($result->failed()) {
            throw new RuntimeException(
                'NGINX certificate validation or reload failed: '.
                trim($result->errorOutput() ?: $result->output())
            );
        }
    }

    private function restore(
        string $backupDirectory,
        string $certificatePath,
        string $privateKeyPath,
        array $backedUp,
        int $nginxGroupId,
    ): void {
        foreach ([
            'certificate' => $certificatePath,
            'private_key' => $privateKeyPath,
        ] as $name => $path) {
            if (($backedUp[$name] ?? false) === true) {
                if (! copy($backupDirectory.'/'.$name, $path)) {
                    throw new RuntimeException('Certificate deployment failed and rollback could not restore the previous files.');
                }

                $permissions = $name === 'private_key' ? 0640 : 0644;

                if (! chmod($path, $permissions) || ($name === 'private_key' && ! chgrp($path, $nginxGroupId))) {
                    throw new RuntimeException('Certificate deployment failed and rollback could not restore file permissions.');
                }
            } elseif (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Certificate deployment failed and rollback could not remove the new files.');
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        foreach (new \FilesystemIterator($directory) as $item) {
            if ($item->isDir() && ! $item->isLink()) {
                $this->removeDirectory($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
