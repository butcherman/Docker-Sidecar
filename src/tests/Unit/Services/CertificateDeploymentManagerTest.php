<?php

namespace Tests\Unit\Services;

use App\Services\CertificateDeploymentManager;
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
        $this->assertSame($certificate, trim(file_get_contents($this->directory.'/server.crt')));
        $this->assertSame($key, trim(file_get_contents($this->directory.'/private/server.key')));

        Process::assertRan(fn ($process) => $process->command === [
            'docker', 'exec', 'nginx', 'nginx', '-t',
        ]);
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
