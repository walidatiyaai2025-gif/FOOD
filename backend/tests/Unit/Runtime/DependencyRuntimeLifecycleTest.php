<?php

namespace Tests\Unit\Runtime;

use App\Support\Runtime\DependencyRuntime;
use App\Support\Runtime\DependencyRuntimeLifecycle;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Covers fresh install, clean CI migration, Dashboard upgrade and repeated/recovery migration. */
final class DependencyRuntimeLifecycleTest extends TestCase
{
    private string $base;

    private array $auth = ['status' => 'running', 'to_version' => '1.0.129', 'package_hash' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];

    protected function setUp(): void
    {
        $root = sys_get_temp_dir().'/foodex-lc-'.bin2hex(random_bytes(4));
        $this->base = $root.'/backend';
        mkdir($this->base.'/storage/app/system', 0777, true);
        mkdir($this->base.'/vendor/composer', 0777, true);
        mkdir($this->base.'/bootstrap', 0777, true);
        file_put_contents($root.'/VERSION', "1.0.129\n");
        file_put_contents($this->base.'/bootstrap/foodex-runtime-probe.php', "<?php echo json_encode(['ok' => true]), PHP_EOL;\n");
        file_put_contents($this->base.'/composer.lock', json_encode(['packages' => [['name' => 'laravel/framework', 'version' => 'v12.1.0']]]));
    }

    private function vendor(string $version, bool $withDev = false): void
    {
        $packages = [['name' => 'laravel/framework', 'version' => $version]];
        if ($withDev) {
            $packages[] = ['name' => 'phpunit/phpunit', 'version' => '11.0.0'];
        }
        file_put_contents($this->base.'/vendor/composer/installed.json', json_encode(['packages' => $packages]));
    }

    private function stageBundledRuntime(): void
    {
        $dir = $this->base.'/deps-1.0.129';
        mkdir($dir);
        file_put_contents($dir.'/autoload.php', "<?php\n");
        file_put_contents($dir.'/runtime.lock.json', json_encode(['version' => '1.0.129', 'directory' => 'deps-1.0.129',
            'platform' => ['php_min' => '8.2.0', 'extensions' => []],
            'files' => ['autoload.php' => hash_file('sha256', $dir.'/autoload.php')]]));
    }

    private function lifecycle(?\Closure $provenance = null): DependencyRuntimeLifecycle
    {
        $runtime = new DependencyRuntime($this->base, $provenance ?? static fn (): array => ['identity' => 'release-factory']);

        return new DependencyRuntimeLifecycle($runtime, $this->base);
    }

    public function test_fresh_setup_install_uses_verified_vendor_without_update_record(): void
    {
        $this->vendor('v12.1.0');
        $result = $this->lifecycle()->apply('1.0.129', null);
        $this->assertSame('vendor-native', $result['state']);
        $this->assertFileDoesNotExist($this->base.'/storage/app/system/dependency-runtime.json');
    }

    public function test_clean_ci_migration_accepts_vendor_with_dev_packages(): void
    {
        $this->vendor('v12.1.0', true);
        $this->assertSame('vendor-native', $this->lifecycle()->apply('1.0.129', null)['state']);
    }

    public function test_upgrade_without_bundled_runtime_on_old_vendor_is_refused(): void
    {
        $this->vendor('v11.9.0');
        $this->expectExceptionMessage('does not match this release composer.lock');
        $this->lifecycle()->apply('1.0.129', $this->auth);
    }

    public function test_missing_vendor_is_refused(): void
    {
        $this->expectExceptionMessage('vendor/ or composer.lock is missing');
        $this->lifecycle()->apply('1.0.129', null);
    }

    public function test_dashboard_upgrade_without_authorization_is_refused(): void
    {
        $this->vendor('v11.9.0');
        $this->stageBundledRuntime();
        $this->expectExceptionMessage('No authorized');
        $this->lifecycle()->apply('1.0.129', null);
    }

    public function test_dashboard_upgrade_with_invalid_provenance_is_refused(): void
    {
        $this->vendor('v11.9.0');
        $this->stageBundledRuntime();
        $this->expectExceptionMessage('signature');
        $this->lifecycle(static fn () => throw new RuntimeException('Provenance DSSE signature verification failed.'))
            ->apply('1.0.129', $this->auth);
    }

    public function test_authorized_signed_dashboard_upgrade_activates_runtime(): void
    {
        $this->vendor('v11.9.0');
        $this->stageBundledRuntime();
        $result = $this->lifecycle()->apply('1.0.129', $this->auth);
        $this->assertSame('active', $result['state']);
        $this->assertSame('release-factory', $result['signer']);
        $pointer = json_decode((string) file_get_contents($this->base.'/storage/app/system/dependency-runtime.json'), true);
        $this->assertSame('1.0.129', $pointer['app_version']);
        $this->assertSame($this->auth['package_hash'], $pointer['package_sha256']);
    }

    public function test_repeated_migration_reasserts_integrity_without_reauthorization(): void
    {
        $this->vendor('v11.9.0');
        $this->stageBundledRuntime();
        $this->lifecycle()->apply('1.0.129', $this->auth);
        $again = $this->lifecycle()->apply('1.0.129', null);
        $this->assertSame('active', $again['state']);
        $this->assertTrue($again['repeated']);
    }

    public function test_recovery_with_tampered_activated_runtime_fails(): void
    {
        $this->vendor('v11.9.0');
        $this->stageBundledRuntime();
        $this->lifecycle()->apply('1.0.129', $this->auth);
        file_put_contents($this->base.'/deps-1.0.129/runtime.lock.json', '{"version":"1.0.129","tampered":true}');
        $this->expectExceptionMessage('no longer matches');
        $this->lifecycle()->apply('1.0.129', null);
    }
}
