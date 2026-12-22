<?php

namespace App\Support\Runtime;

use RuntimeException;

/**
 * Decides how a release's dependencies are established. The decision is based on
 * what is physically installed, never on the mere absence of an update record:
 *
 *  - No bundled runtime directory (Setup ZIP fresh install, clean CI checkout):
 *    dependencies live in vendor/, installed from this release's composer.lock.
 *    vendor/ must match composer.lock exactly, otherwise migration fails. This also
 *    blocks an upgrade that would run new code on an older vendor/.
 *  - Bundled runtime present (Dashboard Update ZIP): activation requires an
 *    authorized running update, Sigstore provenance, per-file integrity and
 *    fresh-process probes (DependencyRuntime::activate).
 *  - Runtime already activated for this version (repeated/recovery migration):
 *    integrity of the activated runtime is re-asserted; nothing is re-authorized.
 */
final class DependencyRuntimeLifecycle
{
    public function __construct(private readonly DependencyRuntime $runtime, private readonly string $basePath) {}

    /**
     * @param  array{to_version:string,package_hash:string,status:string}|null  $authorization
     * @return array<string,mixed>
     */
    public function apply(string $version, ?array $authorization): array
    {
        $directory = 'deps-'.$version;
        if (! is_dir($this->basePath.'/'.$directory)) {
            return ['state' => 'vendor-native'] + $this->assertVendorMatchesLock();
        }

        if (is_file($this->runtime->pointerPath())) {
            $pointer = $this->runtime->activePointer();
            if (($pointer['app_version'] ?? null) === $version && ($pointer['directory'] ?? null) === $directory) {
                $this->runtime->activatePinned();

                return [
                    'state' => 'active',
                    'repeated' => true,
                    'lock_sha256' => $pointer['lock_sha256'] ?? null,
                    'package_sha256' => $pointer['package_sha256'] ?? null,
                    'signer' => $pointer['signer'] ?? null,
                ];
            }
        }

        $lock = $this->runtime->activate($directory, $authorization);
        $provenance = is_array($lock['provenance'] ?? null) ? $lock['provenance'] : [];

        return [
            'state' => 'active',
            'lock_sha256' => $lock['lock_sha256'] ?? null,
            'package_sha256' => $lock['package_hash'] ?? null,
            'signer' => $provenance['identity'] ?? null,
        ];
    }

    /** @return array{vendor_packages:int} */
    public function assertVendorMatchesLock(): array
    {
        $lock = json_decode((string) @file_get_contents($this->basePath.'/composer.lock'), true);
        $installed = json_decode((string) @file_get_contents($this->basePath.'/vendor/composer/installed.json'), true);
        if (! is_array($lock) || ! is_array($lock['packages'] ?? null) || ! is_array($installed)) {
            throw new RuntimeException('vendor/ or composer.lock is missing; dependencies cannot be established.');
        }
        $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : $installed;
        $versions = [];
        foreach ($packages as $package) {
            if (is_array($package) && isset($package['name'], $package['version'])) {
                $versions[(string) $package['name']] = (string) $package['version'];
            }
        }
        foreach ($lock['packages'] as $package) {
            $name = is_array($package) ? (string) ($package['name'] ?? '') : '';
            $wanted = is_array($package) ? (string) ($package['version'] ?? '') : '';
            if ($name === '' || ($versions[$name] ?? null) !== $wanted) {
                throw new RuntimeException('vendor/ does not match this release composer.lock ('.$name.'); a bundled runtime is required.');
            }
        }

        return ['vendor_packages' => count($lock['packages'])];
    }
}
