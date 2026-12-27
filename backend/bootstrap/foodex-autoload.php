<?php

/*
 * FOODEX dependency runtime selector (1.0.129+). Fail-closed:
 *  - valid pointer for the installed VERSION      -> bundled runtime
 *  - pointer for another VERSION (updater rollback) -> legacy vendor/ (matches that code)
 *  - no pointer and activation never recorded      -> legacy vendor/ (pre-activation, used by
 *                                                     the updater while it runs migrations)
 *  - corrupt/missing pointer after activation      -> refuse to boot (no silent fallback)
 * FOODEX_FORCE_LEGACY_VENDOR=1 is an explicit, logged emergency override.
 */

(static function (): void {
    $base = dirname(__DIR__);
    $legacy = $base.'/vendor/autoload.php';
    $system = $base.'/storage/app/system';
    $version = trim((string) @file_get_contents(dirname($base).'/VERSION'));

    $useLegacy = static function (string $why) use ($legacy): void {
        define('FOODEX_DEPENDENCY_RUNTIME', 'legacy-vendor');
        define('FOODEX_DEPENDENCY_RUNTIME_REASON', $why);
        require $legacy;
    };
    $refuse = static function (string $why) use ($useLegacy): void {
        if (getenv('FOODEX_FORCE_LEGACY_VENDOR') === '1') {
            error_log('FOODEX: emergency legacy vendor override: '.$why);
            $useLegacy('override: '.$why);

            return;
        }
        if (PHP_SAPI !== 'cli' && ! headers_sent()) {
            http_response_code(503);
        }
        fwrite(STDERR, 'FOODEX dependency runtime unavailable: '.$why.PHP_EOL);
        exit(78);
    };

    $pointerFile = $system.'/dependency-runtime.json';
    if (is_file($pointerFile)) {
        $pointer = json_decode((string) @file_get_contents($pointerFile), true);
        if (! is_array($pointer) || ! isset($pointer['app_version'], $pointer['directory'], $pointer['lock_sha256'])
            || preg_match('/^deps-[0-9]+\.[0-9]+\.[0-9]+$/', (string) $pointer['directory']) !== 1) {
            $refuse('activation pointer is corrupt');

            return;
        }
        // 1.0.130–1.0.132 intentionally share the exact Composer requirements
        // with 1.0.129. Retain the signed 129 activation pointer cleanly.
        $carryForward = in_array($version, ['1.0.130', '1.0.131', '1.0.132', '1.0.133', '1.0.134', '1.0.135', '1.0.136', '1.0.137', '1.0.138', '1.0.139', '1.0.140', '1.0.141', '1.0.142', '1.0.143', '1.0.144', '1.0.145', '1.0.146', '1.0.147', '1.0.148', '1.0.149', '1.0.150', '1.0.151'], true)
            && $pointer['app_version'] === '1.0.129'
            && $pointer['directory'] === 'deps-1.0.129';
        if ((string) $pointer['app_version'] !== $version && ! $carryForward) {
            $useLegacy('pointer belongs to '.$pointer['app_version'].', installed '.$version);

            return;
        }
        $dir = $base.'/'.$pointer['directory'];
        $lock = $dir.'/runtime.lock.json';
        if (! is_file($dir.'/autoload.php') || ! is_file($lock)
            || ! hash_equals((string) $pointer['lock_sha256'], (string) hash_file('sha256', $lock))) {
            $refuse('runtime '.$pointer['directory'].' does not match its activation pointer');

            return;
        }
        putenv('COMPOSER_VENDOR_DIR='.$dir);
        $_ENV['COMPOSER_VENDOR_DIR'] = $_SERVER['COMPOSER_VENDOR_DIR'] = $dir;
        define('FOODEX_DEPENDENCY_RUNTIME', $dir);
        require $dir.'/autoload.php';

        return;
    }

    $status = json_decode((string) @file_get_contents($system.'/dependency-runtime-status.json'), true);
    if (is_array($status) && (($status['version'] ?? null) === $version
            || (in_array($version, ['1.0.130', '1.0.131', '1.0.132', '1.0.133', '1.0.134', '1.0.135', '1.0.136', '1.0.137', '1.0.138', '1.0.139', '1.0.140', '1.0.141', '1.0.142', '1.0.143', '1.0.144', '1.0.145', '1.0.146', '1.0.147', '1.0.148', '1.0.149', '1.0.150', '1.0.151'], true) && ($status['version'] ?? null) === '1.0.129'))
        && ($status['state'] ?? 'pending') !== 'pending') {
        $refuse('activation state is '.$status['state'].' but no pointer exists');

        return;
    }
    $useLegacy('pre-activation');
})();
