<?php

namespace Tests\Unit\Runtime;

use App\Support\Runtime\DependencyRuntime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DependencyRuntimeTest extends TestCase
{
    private string $base;

    private string $secret;

    private string $public;

    protected function setUp(): void
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('libsodium required');
        }
        $this->base = sys_get_temp_dir().'/foodex-rt-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/deps-1.0.129', 0777, true);
        mkdir($this->base.'/storage/app/system', 0777, true);
        $kp = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($kp);
        $this->public = base64_encode(sodium_crypto_sign_publickey($kp));
        file_put_contents($this->base.'/deps-1.0.129/autoload.php', "<?php\n");
        $this->sign();
    }

    private function sign(?string $key = null): void
    {
        $dir = $this->base.'/deps-1.0.129';
        $lock = json_encode(['directory' => 'deps-1.0.129', 'platform' => ['php_min' => '8.2.0', 'extensions' => []],
            'files' => ['autoload.php' => hash_file('sha256', $dir.'/autoload.php')]]);
        file_put_contents($dir.'/runtime.lock.json', $lock);
        file_put_contents($dir.'/runtime.lock.sig', base64_encode(sodium_crypto_sign_detached($lock, $key ?? $this->secret)));
    }

    public function test_valid_signed_runtime_verifies(): void
    {
        $lock = (new DependencyRuntime($this->base, $this->public))->verify('deps-1.0.129');
        $this->assertSame(64, strlen($lock['lock_sha256']));
    }

    public function test_foreign_signature_is_rejected(): void
    {
        $this->sign(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->expectExceptionMessage('signature verification failed');
        (new DependencyRuntime($this->base, $this->public))->verify('deps-1.0.129');
    }

    public function test_empty_trust_key_refuses_activation(): void
    {
        $this->expectException(RuntimeException::class);
        (new DependencyRuntime($this->base, ''))->verify('deps-1.0.129');
    }

    public function test_tampered_file_is_rejected(): void
    {
        file_put_contents($this->base.'/deps-1.0.129/autoload.php', "<?php // tampered\n");
        $this->expectExceptionMessage('Integrity mismatch');
        (new DependencyRuntime($this->base, $this->public))->verify('deps-1.0.129');
    }

    public function test_path_traversal_directory_is_rejected(): void
    {
        $this->expectExceptionMessage('Invalid runtime directory');
        (new DependencyRuntime($this->base, $this->public))->verify('../vendor');
    }

    public function test_failed_probe_keeps_legacy_vendor_and_writes_no_pointer(): void
    {
        $runtime = new DependencyRuntime($this->base, $this->public, '/bin/false');
        try {
            $runtime->activate('deps-1.0.129');
            $this->fail('activation must fail');
        } catch (RuntimeException) {
        }
        $this->assertFileDoesNotExist($runtime->pointerPath());
    }

    public function test_recover_restores_previous_pointer_after_interruption(): void
    {
        $runtime = new DependencyRuntime($this->base, $this->public);
        $previous = json_encode(['directory' => 'deps-1.0.128', 'lock_sha256' => str_repeat('a', 64)]);
        file_put_contents($runtime->pointerPath(), '{"directory":"deps-1.0.129"');
        $runtime->recover($previous);
        $this->assertSame($previous, file_get_contents($runtime->pointerPath()));
        $runtime->recover(null);
        $this->assertFileDoesNotExist($runtime->pointerPath());
    }
}
