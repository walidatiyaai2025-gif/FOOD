<?php

/*
 * FOODEX dependency runtime selector (1.0.129).
 *
 * The installed 1.0.128 updater refuses to write inside vendor/. 1.0.129 ships
 * production dependencies in backend/deps-<version>/ and activates them only
 * through a pointer written after signature + integrity + fresh-process checks.
 * Any missing, tampered or unreadable state falls back to the legacy vendor/.
 */

(static function (): void {
    $base = dirname(__DIR__);
    $legacy = $base.'/vendor/autoload.php';
    $pointerFile = $base.'/storage/app/system/dependency-runtime.json';
    $selected = null;

    if (getenv('FOODEX_FORCE_LEGACY_VENDOR') !== '1' && is_file($pointerFile)) {
        $pointer = json_decode((string) @file_get_contents($pointerFile), true);
        if (is_array($pointer) && isset($pointer['directory'], $pointer['lock_sha256'])
            && preg_match('/^deps-[0-9]+\.[0-9]+\.[0-9]+$/', (string) $pointer['directory']) === 1) {
            $dir = $base.'/'.$pointer['directory'];
            $lock = $dir.'/runtime.lock.json';
            if (is_file($dir.'/autoload.php') && is_file($lock)
                && hash_equals((string) $pointer['lock_sha256'], (string) hash_file('sha256', $lock))) {
                $selected = $dir;
            }
        }
    }

    if ($selected !== null) {
        putenv('COMPOSER_VENDOR_DIR='.$selected);
        $_ENV['COMPOSER_VENDOR_DIR'] = $_SERVER['COMPOSER_VENDOR_DIR'] = $selected;
        define('FOODEX_DEPENDENCY_RUNTIME', $selected);
        require $selected.'/autoload.php';

        return;
    }

    define('FOODEX_DEPENDENCY_RUNTIME', 'legacy-vendor');
    require $legacy;
})();
