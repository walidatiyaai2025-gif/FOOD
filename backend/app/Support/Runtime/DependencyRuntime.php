<?php

namespace App\Support\Runtime;

use RuntimeException;

/**
 * Verifies, activates and recovers the bundled dependency runtime.
 *
 * Activation order: signature -> per-file integrity -> fresh-process probe ->
 * backup current pointer -> atomic pointer swap -> post-swap fresh-process probe
 * -> rollback to the previous pointer on any failure. vendor/ is never modified.
 */
final class DependencyRuntime
{
    public function __construct(
        private readonly string $basePath,
        private readonly string $publicKeyB64,
        private readonly string $phpBinary = PHP_BINARY,
    ) {}

    public function pointerPath(): string
    {
        return $this->basePath.'/storage/app/system/dependency-runtime.json';
    }

    /** @return array<string,mixed> verified lock */
    public function verify(string $directory): array
    {
        if (preg_match('/^deps-[0-9]+\.[0-9]+\.[0-9]+$/', $directory) !== 1) {
            throw new RuntimeException('Invalid runtime directory name.');
        }
        $dir = $this->basePath.'/'.$directory;
        $lockFile = $dir.'/runtime.lock.json';
        $sigFile = $dir.'/runtime.lock.sig';
        if (! is_file($lockFile) || ! is_file($sigFile)) {
            throw new RuntimeException('Runtime lock or signature missing.');
        }
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new RuntimeException('libsodium is unavailable; refusing unsigned activation.');
        }
        $key = base64_decode($this->publicKeyB64, true);
        $sig = base64_decode(trim((string) file_get_contents($sigFile)), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $sig === false) {
            throw new RuntimeException('Runtime trust key or signature malformed.');
        }
        $lockBytes = (string) file_get_contents($lockFile);
        if (! sodium_crypto_sign_verify_detached($sig, $lockBytes, $key)) {
            throw new RuntimeException('Runtime signature verification failed.');
        }
        $lock = json_decode($lockBytes, true, 512, JSON_THROW_ON_ERROR);
        if (($lock['directory'] ?? null) !== $directory || ! is_array($lock['files'] ?? null) || $lock['files'] === []) {
            throw new RuntimeException('Runtime lock does not describe this directory.');
        }
        if (version_compare(PHP_VERSION, (string) ($lock['platform']['php_min'] ?? '8.2.0'), '<')) {
            throw new RuntimeException('PHP '.PHP_VERSION.' is below runtime minimum.');
        }
        foreach ((array) ($lock['platform']['extensions'] ?? []) as $ext) {
            if (! extension_loaded((string) $ext)) {
                throw new RuntimeException('Missing PHP extension: '.$ext);
            }
        }
        foreach ($lock['files'] as $relative => $sha) {
            if (str_contains((string) $relative, '..') || str_starts_with((string) $relative, '/')) {
                throw new RuntimeException('Unsafe path in runtime lock.');
            }
            $path = $dir.'/'.$relative;
            if (! is_file($path) || ! hash_equals((string) $sha, (string) hash_file('sha256', $path))) {
                throw new RuntimeException('Integrity mismatch: '.$relative);
            }
        }

        return $lock + ['lock_sha256' => hash('sha256', $lockBytes)];
    }

    /** @return array{ok:bool,output:string} */
    public function probe(string $directory): array
    {
        if (! function_exists('proc_open')) {
            return ['ok' => false, 'output' => 'proc_open disabled; fresh-process probe impossible'];
        }
        $cmd = [$this->phpBinary, $this->basePath.'/bootstrap/foodex-runtime-probe.php', $this->basePath.'/'.$directory];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->basePath);
        if (! is_resource($proc)) {
            return ['ok' => false, 'output' => 'probe could not start'];
        }
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $json = json_decode(trim(strtok((string) $out, "\n") ?: ''), true);

        return ['ok' => $code === 0 && is_array($json) && ($json['ok'] ?? false) === true, 'output' => (string) $out];
    }

    /** Activates or throws; on failure the previous pointer (or legacy vendor) is restored. */
    public function activate(string $directory): array
    {
        $lock = $this->verify($directory);
        $pre = $this->probe($directory);
        if (! $pre['ok']) {
            throw new RuntimeException('Pre-activation probe failed: '.$pre['output']);
        }
        $pointer = $this->pointerPath();
        @mkdir(dirname($pointer), 0775, true);
        $backup = is_file($pointer) ? (string) file_get_contents($pointer) : null;
        if ($backup !== null) {
            file_put_contents($pointer.'.bak', $backup, LOCK_EX);
        }
        $payload = json_encode([
            'directory' => $directory,
            'lock_sha256' => $lock['lock_sha256'],
            'activated_at' => gmdate('c'),
            'previous' => $backup !== null ? json_decode($backup, true) : 'legacy-vendor',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $tmp = $pointer.'.tmp';
        file_put_contents($tmp, $payload, LOCK_EX);
        if (! rename($tmp, $pointer)) {
            throw new RuntimeException('Atomic pointer swap failed.');
        }
        $post = $this->probe($directory);
        if (! $post['ok']) {
            $this->recover($backup);
            throw new RuntimeException('Post-activation probe failed; recovered. '.$post['output']);
        }
        @touch($this->basePath.'/storage/framework/foodex-queue-restart');

        return $lock;
    }

    public function recover(?string $previousPointer): void
    {
        $pointer = $this->pointerPath();
        if ($previousPointer === null) {
            @unlink($pointer);
        } else {
            file_put_contents($pointer.'.tmp', $previousPointer, LOCK_EX);
            rename($pointer.'.tmp', $pointer);
        }
    }
}
