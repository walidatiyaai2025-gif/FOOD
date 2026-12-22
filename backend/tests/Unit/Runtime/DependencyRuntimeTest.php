<?php

namespace Tests\Unit\Runtime;

use App\Support\Runtime\DependencyRuntime;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DependencyRuntimeTest extends TestCase
{
    private string $base;

    private array $auth;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/foodex-rt-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/deps-1.0.129', 0777, true);
        mkdir($this->base.'/storage/app/system', 0777, true);
        file_put_contents($this->base.'/deps-1.0.129/autoload.php', "<?php\n");
        $dir = $this->base.'/deps-1.0.129';
        file_put_contents($dir.'/runtime.lock.json', json_encode(['version' => '1.0.129', 'directory' => 'deps-1.0.129',
            'platform' => ['php_min' => '8.2.0', 'extensions' => []],
            'files' => ['autoload.php' => hash_file('sha256', $dir.'/autoload.php')]]));
        $this->auth = ['status' => 'running', 'to_version' => '1.0.129', 'package_hash' => str_repeat('a', 64)];
    }

    private function runtime(?\Closure $provenance = null, string $php = PHP_BINARY): DependencyRuntime
    {
        return new DependencyRuntime($this->base, $provenance ?? static fn (): array => ['identity' => 'test'], $php);
    }

    public function test_authorized_signed_intact_runtime_verifies(): void
    {
        $lock = $this->runtime()->verify('deps-1.0.129', $this->auth);
        $this->assertSame('test', $lock['provenance']['identity']);
    }

    public function test_failed_provenance_blocks_activation(): void
    {
        $this->expectExceptionMessage('signature');
        $this->runtime(static fn () => throw new RuntimeException('Provenance DSSE signature verification failed.'))
            ->verify('deps-1.0.129', $this->auth);
    }

    public function test_activation_without_running_dashboard_update_is_refused(): void
    {
        $this->expectExceptionMessage('No authorized');
        $this->runtime()->verify('deps-1.0.129', null);
    }

    public function test_update_run_for_other_version_is_refused(): void
    {
        $this->expectExceptionMessage('No authorized');
        $this->runtime()->verify('deps-1.0.129', ['to_version' => '1.0.130'] + $this->auth);
    }

    public function test_tampered_file_is_rejected(): void
    {
        file_put_contents($this->base.'/deps-1.0.129/autoload.php', "<?php // tampered\n");
        $this->expectExceptionMessage('Integrity mismatch');
        $this->runtime()->verify('deps-1.0.129', $this->auth);
    }

    public function test_path_traversal_directory_is_rejected(): void
    {
        $this->expectExceptionMessage('Invalid runtime directory');
        $this->runtime()->verify('../vendor', $this->auth);
    }

    public function test_failed_probe_writes_no_pointer(): void
    {
        $runtime = $this->runtime(null, '/bin/false');
        try {
            $runtime->activate('deps-1.0.129', $this->auth);
            $this->fail('activation must fail');
        } catch (RuntimeException) {
        }
        $this->assertFileDoesNotExist($runtime->pointerPath());
    }

    public function test_recover_restores_previous_pointer_after_interruption(): void
    {
        $runtime = $this->runtime();
        $previous = json_encode(['app_version' => '1.0.128', 'directory' => 'deps-1.0.128', 'lock_sha256' => str_repeat('b', 64)]);
        file_put_contents($runtime->pointerPath(), '{"directory":"deps-1.0.129"');
        $runtime->recover($previous);
        $this->assertSame($previous, file_get_contents($runtime->pointerPath()));
        $runtime->recover(null);
        $this->assertFileDoesNotExist($runtime->pointerPath());
    }
}
