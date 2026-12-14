<?php

namespace Tests\Unit\Services;

use App\Services\CertificateDeploymentManager;
use App\Services\CertificateLiveVerifier;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

class CertificateDeploymentManagerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/sidecar-certificates-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700, true);

        $verifier = \Mockery::mock(CertificateLiveVerifier::class);
        $verifier->shouldReceive('verify')->andReturn(str_repeat('a', 64));
        app()->instance(CertificateLiveVerifier::class, $verifier);

        config([
            'certificates.targets.tech-bench-web' => [
                'directory' => $this->directory,
                'certificate' => 'server.crt',
                'private_key' => 'private/server.key',
                'nginx_container' => 'nginx',
                'nginx_group_id' => function_exists('posix_getgid') ? posix_getgid() : 0,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);

        parent::tearDown();
    }

    public function test_it_rejects_a_certificate_that_does_not_match_the_private_key(): void
    {
        [$certificate, $key] = $this->certificatePair();
        [, $otherKey] = $this->certificatePair();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not match');

        app(CertificateDeploymentManager::class)->install(
            $certificate,
            $otherKey,
        );
    }

    public function test_it_installs_a_matching_certificate_and_reloads_nginx(): void
    {
        [$certificate, $key] = $this->certificatePair();

        Process::fake();

        $result = app(CertificateDeploymentManager::class)->install(
            $certificate,
            $key,
        );

        $this->assertSame('installed', $result['status']);
        $this->assertSame(str_repeat('a', 64), $result['fingerprint']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $result['fingerprint']);
        $this->assertSame(trim($certificate), trim(file_get_contents($this->directory.'/server.crt')));
        $this->assertSame(trim($key), trim(file_get_contents($this->directory.'/private/server.key')));

        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-t',
        ]);
        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-s', 'reload',
        ]);
    }

    public function test_it_restores_existing_files_when_nginx_configuration_validation_fails(): void
    {
        [$certificate, $key] = $this->certificatePair();
        [$oldCertificate, $oldKey] = $this->certificatePair();

        mkdir($this->directory.'/private', 0700, true);
        file_put_contents($this->directory.'/server.crt', $oldCertificate);
        file_put_contents($this->directory.'/private/server.key', $oldKey);
        chmod($this->directory.'/private/server.key', 0600);

        Process::fake(function ($process) {
            if ($process->command === ['docker', 'exec', 'nginx', 'nginx', '-t']) {
                return Process::result(
                    errorOutput: 'nginx configuration test failed',
                    exitCode: 1,
                );
            }

            return Process::result();
        });

        try {
            app(CertificateDeploymentManager::class)->install($certificate, $key);
            $this->fail('The deployment should fail when nginx -t fails.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('NGINX certificate validation or reload failed', $exception->getMessage());
        }

        $this->assertSame($oldCertificate, file_get_contents($this->directory.'/server.crt'));
        $this->assertSame($oldKey, file_get_contents($this->directory.'/private/server.key'));
        $this->assertSame(0640, fileperms($this->directory.'/private/server.key') & 0777);
        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-s', 'reload',
        ]);
    }

    public function test_it_restores_existing_files_when_nginx_reload_fails(): void
    {
        [$certificate, $key] = $this->certificatePair();
        [$oldCertificate, $oldKey] = $this->certificatePair();

        mkdir($this->directory.'/private', 0700, true);
        file_put_contents($this->directory.'/server.crt', $oldCertificate);
        file_put_contents($this->directory.'/private/server.key', $oldKey);

        Process::fake(function ($process) {
            if ($process->command === ['docker', 'exec', 'nginx', 'nginx', '-s', 'reload']) {
                return Process::result(
                    errorOutput: 'nginx reload failed',
                    exitCode: 1,
                );
            }

            return Process::result();
        });

        try {
            app(CertificateDeploymentManager::class)->install($certificate, $key);
            $this->fail('The deployment should fail when nginx reload fails.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('NGINX certificate validation or reload failed', $exception->getMessage());
        }

        $this->assertSame($oldCertificate, file_get_contents($this->directory.'/server.crt'));
        $this->assertSame($oldKey, file_get_contents($this->directory.'/private/server.key'));
        $this->assertSame(0640, fileperms($this->directory.'/private/server.key') & 0777);
        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-s', 'reload',
        ]);
    }

    public function test_it_does_not_remove_existing_files_when_an_active_path_is_a_symlink(): void
    {
        [$oldCertificate, $oldKey] = $this->certificatePair();

        mkdir($this->directory.'/private', 0700, true);
        file_put_contents($this->directory.'/original.crt', $oldCertificate);
        symlink($this->directory.'/original.crt', $this->directory.'/server.crt');
        file_put_contents($this->directory.'/private/server.key', $oldKey);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');

        try {
            app(CertificateDeploymentManager::class)->install($oldCertificate, $oldKey);
        } finally {
            $this->assertTrue(is_link($this->directory.'/server.crt'));
            $this->assertSame($oldCertificate, file_get_contents($this->directory.'/original.crt'));
            $this->assertSame($oldKey, file_get_contents($this->directory.'/private/server.key'));
        }
    }

    public function test_it_rejects_a_symlinked_private_key_directory_without_touching_its_target(): void
    {
        [$certificate, $key] = $this->certificatePair();
        $outside = $this->directory.'/outside';
        mkdir($outside, 0700, true);
        file_put_contents($outside.'/server.key', 'keep-this-key');
        symlink($outside, $this->directory.'/private');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('symbolic link');

        app(CertificateDeploymentManager::class)->install($certificate, $key);
    }

    public function test_it_removes_temporary_backups_after_a_successful_rollback(): void
    {
        [$certificate, $key] = $this->certificatePair();
        [$oldCertificate, $oldKey] = $this->certificatePair();

        mkdir($this->directory.'/private', 0700, true);
        file_put_contents($this->directory.'/server.crt', $oldCertificate);
        file_put_contents($this->directory.'/private/server.key', $oldKey);

        Process::fake(function ($process) {
            if ($process->command === ['docker', 'exec', 'nginx', 'nginx', '-t']) {
                return Process::result(
                    errorOutput: 'nginx configuration test failed',
                    exitCode: 1,
                );
            }

            return Process::result();
        });

        try {
            app(CertificateDeploymentManager::class)->install($certificate, $key);
            $this->fail('The deployment should fail when nginx -t fails.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('NGINX certificate validation or reload failed', $exception->getMessage());
        }

        $backupRoot = $this->directory.'/.certificate-backups';
        $this->assertDirectoryExists($backupRoot);
        $this->assertSame([], iterator_to_array(new \FilesystemIterator($backupRoot)));
        $this->assertSame($oldCertificate, file_get_contents($this->directory.'/server.crt'));
        $this->assertSame($oldKey, file_get_contents($this->directory.'/private/server.key'));
    }

    public function test_it_rolls_back_when_the_live_certificate_does_not_match(): void
    {
        [$certificate, $key] = $this->certificatePair();
        [$oldCertificate, $oldKey] = $this->certificatePair();

        mkdir($this->directory.'/private', 0700, true);
        file_put_contents($this->directory.'/server.crt', $oldCertificate);
        file_put_contents($this->directory.'/private/server.key', $oldKey);

        Process::fake();

        $verifier = \Mockery::mock(CertificateLiveVerifier::class);
        $verifier->shouldReceive('verify')
            ->once()
            ->with(\Mockery::type('string'), \Mockery::type('array'))
            ->andThrow(new RuntimeException('The live NGINX certificate does not match the deployed certificate.'));
        app()->instance(CertificateLiveVerifier::class, $verifier);

        try {
            app(CertificateDeploymentManager::class)->install($certificate, $key);
            $this->fail('The deployment should fail when the live certificate does not match.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('live NGINX certificate does not match', $exception->getMessage());
        }

        $this->assertSame($oldCertificate, file_get_contents($this->directory.'/server.crt'));
        $this->assertSame($oldKey, file_get_contents($this->directory.'/private/server.key'));
        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-s', 'reload',
        ]);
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
