<?php

namespace App\Support\Runtime;

use RuntimeException;

/**
 * Verifies, activates and recovers the bundled dependency runtime.
 *
 * Trust model (reuses the existing FOODEX release chain, no extra keys):
 *  1. Release Factory builds FOODEX-Update.zip on a GitHub-hosted runner and
 *     signs it with Sigstore build provenance (actions/attest-build-provenance).
 *  2. The authorized operator (Gate system.update) uploads the ZIP with the
 *     published SHA-256; the installed 1.0.128 UpdatePackageValidator rejects
 *     any byte difference (hash_equals) before extraction.
 *  3. runtime.lock.json travels inside that authenticated ZIP. Activation is
 *     only allowed while an UpdateHistory run is in progress for the lock's
 *     target version, binding the lock to the verified package hash.
 *  4. Every runtime file is re-hashed against the lock before activation.
 */
final class DependencyRuntime
{
    public function __construct(
        private readonly string $basePath,
        private readonly string $phpBinary = PHP_BINARY,
    ) {}

    public function pointerPath(): string
    {
        return $this->basePath.'/storage/app/system/dependency-runtime.json';
    }

    /**
     * @param  array{to_version:string,package_hash:string,status:string}|null  $authorization  running updater record
     * @return array<string,mixed>
     */
    public function verify(string $directory, ?array $authorization): array
    {
        if (preg_match('/^deps-([0-9]+\.[0-9]+\.[0-9]+)$/', $directory, $m) !== 1) {
            throw new RuntimeException('Invalid runtime directory name.');
        }
        if ($authorization === null || ($authorization['status'] ?? null) !== 'running'
            || ($authorization['to_version'] ?? null) !== $m[1]
            || preg_match('/^[a-f0-9]{64}$/', (string) ($authorization['package_hash'] ?? '')) !== 1) {
            throw new RuntimeException('No authorized, hash-verified Dashboard update is in progress for '.$m[1].'.');
        }
        $dir = $this->basePath.'/'.$directory;
        $lockFile = $dir.'/runtime.lock.json';
        if (! is_file($lockFile)) {
            throw new RuntimeException('Runtime lock missing.');
        }
        $lockBytes = (string) file_get_contents($lockFile);
        $lock = json_decode($lockBytes, true, 512, JSON_THROW_ON_ERROR);
        if (($lock['directory'] ?? null) !== $directory || ($lock['version'] ?? null) !== $m[1]
            || ! is_array($lock['files'] ?? null) || $lock['files'] === []) {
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

        return $lock + ['lock_sha256' => hash('sha256', $lockBytes), 'package_hash' => $authorization['package_hash']];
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

    /** @param array{to_version:string,package_hash:string,status:string}|null $authorization */
    public function activate(string $directory, ?array $authorization): array
    {
        $lock = $this->verify($directory, $authorization);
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
            'package_sha256' => $lock['package_hash'],
            'activated_at' => gmdate('c'),
            'previous' => $backup !== null ? json_decode($backup, true) : 'legacy-vendor',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($pointer.'.tmp', $payload, LOCK_EX);
        if (! rename($pointer.'.tmp', $pointer)) {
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
