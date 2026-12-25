<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DependencyRuntimeCarryForwardTest extends TestCase
{
    public function test_130_keeps_the_129_signed_runtime_pointer_and_refuses_corruption(): void
    {
        $root = sys_get_temp_dir().'/foodex-runtime-'.bin2hex(random_bytes(8));
        $backend = $root.'/backend';
        $system = $backend.'/storage/app/system';
        foreach ([$system, $backend.'/bootstrap', $backend.'/vendor', $backend.'/deps-1.0.129'] as $directory) {
            mkdir($directory, 0775, true);
        }
        try {
            copy(dirname(__DIR__, 2).'/bootstrap/foodex-autoload.php', $backend.'/bootstrap/foodex-autoload.php');
            file_put_contents($backend.'/vendor/autoload.php', '<?php echo "legacy";');
            file_put_contents($backend.'/deps-1.0.129/autoload.php', '<?php echo "signed-129";');
            $lock = $backend.'/deps-1.0.129/runtime.lock.json';
            file_put_contents($lock, '{"version":"1.0.129"}');
            $pointer = $system.'/dependency-runtime.json';
            $original = json_encode(['app_version' => '1.0.129', 'directory' => 'deps-1.0.129', 'lock_sha256' => hash_file('sha256', $lock)], JSON_THROW_ON_ERROR);
            file_put_contents($pointer, $original);
            file_put_contents($system.'/dependency-runtime-status.json', '{"version":"1.0.129","state":"active"}');
            file_put_contents($root.'/VERSION', "1.0.130\n");
            $process = new Process([PHP_BINARY, $backend.'/bootstrap/foodex-autoload.php'], $backend, ['FOODEX_FORCE_LEGACY_VENDOR' => '0']);
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.131\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.132\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.133\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.134\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.135\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.136\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.137\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.138\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            self::assertSame($original, file_get_contents($pointer));
            file_put_contents($root.'/VERSION', "1.0.129\n");
            $process->mustRun();
            self::assertSame('signed-129', $process->getOutput());
            file_put_contents($root.'/VERSION', "1.0.130\n");
            file_put_contents($lock, '{}');
            self::assertSame(78, $process->run());
            unlink($pointer);
            self::assertSame(78, $process->run());
            unlink($system.'/dependency-runtime-status.json');
            $process->mustRun();
            self::assertSame('legacy', $process->getOutput());
        } finally {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}
