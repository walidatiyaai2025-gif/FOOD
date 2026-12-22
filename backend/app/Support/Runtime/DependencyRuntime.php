<?php

namespace App\Support\Runtime;

use Closure;
use RuntimeException;

/**
 * Verifies, activates and recovers the bundled dependency runtime.
 *
 * Authentication: Sigstore keyless provenance of runtime.lock.json (Release
 * Factory workflow identity on main, GitHub OIDC issuer, Fulcio chain, digest),
 * then per-file SHA-256 of every runtime file against the authenticated lock.
 * Authorization: an in-progress Dashboard UpdateHistory run for the version.
 */
final class DependencyRuntime
{
    /** @param Closure(string):array<string,mixed> $provenance verifies the lock file, throws on failure */
    public function __construct(
        private readonly string $basePath,
        private readonly Closure $provenance,
        private readonly string $phpBinary = PHP_BINARY,
    ) {}

    /** Application instance bound to the installed release and its shipped Sigstore trust root. */
    public static function forApplication(): self
    {
        $base = base_path();
        $version = trim((string) @file_get_contents(dirname($base).'/VERSION'));
        $dir = $base.'/deps-'.$version;

        return new self($base, static function (string $lockPath) use ($dir): array {
            $root = (string) @file_get_contents($dir.'/sigstore-trusted-root.jsonl');
            $bundle = (string) @file_get_contents($dir.'/runtime.lock.sigstore.json');
            if ($root === '' || $bundle === '') {
                throw new RuntimeException('Runtime provenance bundle or Sigstore trusted root is missing.');
            }

            return SigstoreBundleVerifier::fromTrustedRootJsonl($root)->verify($bundle, (string) hash_file('sha256', $lockPath));
        });
    }

    public function pointerPath(): string
    {
        return $this->basePath.'/storage/app/system/dependency-runtime.json';
    }

    private function installedVersion(): string
    {
        return trim((string) @file_get_contents(dirname($this->basePath).'/VERSION'));
    }

    /**
     * Activation record for the installed release, or null when this release has no bundled runtime.
     * A recorded failed activation is fatal for the health check.
     *
     * @return array<string,mixed>|null
     */
    public function pin(): ?array
    {
        $status = json_decode((string) @file_get_contents($this->basePath.'/storage/app/system/dependency-runtime-status.json'), true);
        if (! is_array($status) || ($status['version'] ?? null) !== $this->installedVersion()) {
            return null;
        }
        $state = (string) ($status['state'] ?? 'pending');
        if ($state === 'active') {
            return $status;
        }
        if ($state === 'pending') {
            return null;
        }

        throw new RuntimeException('Bundled dependency runtime activation state is '.$state.'.');
    }

    /**
     * Asserts the activated runtime is consistent: pointer bound to the installed version and
     * the runtime lock still hashing to the activated value. Never activates outside the updater.
     */
    public function activatePinned(): void
    {
        $pointer = $this->activePointer();
        if (($pointer['app_version'] ?? null) !== $this->installedVersion()) {
            throw new RuntimeException('Dependency runtime pointer does not belong to the installed release.');
        }
        $directory = (string) ($pointer['directory'] ?? '');
        if (preg_match('/^deps-[0-9]+\.[0-9]+\.[0-9]+$/', $directory) !== 1) {
            throw new RuntimeException('Dependency runtime pointer is corrupt.');
        }
        $lock = $this->basePath.'/'.$directory.'/runtime.lock.json';
        if (! is_file($lock) || ! hash_equals((string) ($pointer['lock_sha256'] ?? ''), (string) hash_file('sha256', $lock))) {
            throw new RuntimeException('Dependency runtime lock no longer matches its activation pointer.');
        }
    }

    /** @return array<string,mixed> */
    public function activePointer(): array
    {
        $pointer = json_decode((string) @file_get_contents($this->pointerPath()), true);
        if (! is_array($pointer)) {
            throw new RuntimeException('Dependency runtime activation pointer is missing.');
        }

        return $pointer;
    }

    /**
     * @param  array{to_version:string,package_hash:string,status:string}|null  $authorization
     * @return array<string,mixed>
     */
    public function verify(string $directory, ?array $authorization): array
    {
        if (preg_match('/^deps-([0-9]+\.[0-9]+\.[0-9]+)$/', $directory, $m) !== 1) {
            throw new RuntimeException('Invalid runtime directory name.');
        }
        if ($authorization === null
            || $authorization['status'] !== 'running'
            || $authorization['to_version'] !== $m[1]
            || preg_match('/^[a-f0-9]{64}$/', $authorization['package_hash']) !== 1) {
            throw new RuntimeException('No authorized Dashboard update is in progress for '.$m[1].'.');
        }
        $dir = $this->basePath.'/'.$directory;
        $lockFile = $dir.'/runtime.lock.json';
        if (! is_file($lockFile)) {
            throw new RuntimeException('Runtime lock missing.');
        }
        $provenance = ($this->provenance)($lockFile);
        $lockBytes = (string) file_get_contents($lockFile);
        $lock = json_decode($lockBytes, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($lock) || ($lock['directory'] ?? null) !== $directory || ($lock['version'] ?? null) !== $m[1]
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

        return $lock + [
            'lock_sha256' => hash('sha256', $lockBytes),
            'package_hash' => $authorization['package_hash'],
            'provenance' => $provenance,
        ];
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

    /**
     * @param  array{to_version:string,package_hash:string,status:string}|null  $authorization
     * @return array<string,mixed>
     */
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
        $payload = json_encode([
            'app_version' => $lock['version'],
            'directory' => $directory,
            'lock_sha256' => $lock['lock_sha256'],
            'package_sha256' => $lock['package_hash'],
            'signer' => $lock['provenance']['identity'] ?? null,
            'activated_at' => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($pointer.'.tmp', (string) $payload, LOCK_EX);
        if (! rename($pointer.'.tmp', $pointer)) {
            throw new RuntimeException('Atomic pointer swap failed.');
        }
        $post = $this->probe($directory);
        if (! $post['ok']) {
            $this->recover($backup);
            throw new RuntimeException('Post-activation probe failed; pointer restored. '.$post['output']);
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
