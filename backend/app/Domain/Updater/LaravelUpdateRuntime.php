<?php

namespace App\Domain\Updater;

use App\Services\Arkan\ArkanPostUpdateConvergenceService;
use App\Services\SchedulerRuntime;
use App\Support\Runtime\DependencyRuntime;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use ZipArchive;

final class LaravelUpdateRuntime implements UpdateRuntime
{
    public function __construct(private readonly SchedulerRuntime $scheduler) {}

    public function preflight(UpdatePackageManifest $manifest, string $packagePath): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZIP support is required for system updates.');
        }

        $packageSize = filesize($packagePath);
        if ($packageSize === false || $packageSize < 1) {
            throw new RuntimeException('Update package is empty or unreadable.');
        }

        $releaseRoot = $this->releaseRoot();
        if (! is_dir($releaseRoot) || ! is_writable($releaseRoot)) {
            throw new RuntimeException('Release root is not writable.');
        }

        $this->assertDiskPreflight($packageSize * 3);

        $this->archiveEntries($packagePath);

        if ($manifest->containsMigrations) {
            $driver = DB::connection()->getDriverName();

            if ($driver === 'sqlite') {
                $database = (string) config('database.connections.sqlite.database');
                if ($database === ':memory:' || ! is_file($database) || ! is_readable($database)) {
                    throw new RuntimeException('SQLite database cannot be backed up safely.');
                }
            } elseif ($driver === 'mysql') {
                $this->runProcess([$this->mysqlDumpBinary(), '--version']);
                $this->runProcess([(string) config('foodex.mysql_client_binary', 'mysql'), '--version']);
            } elseif ($driver === 'pgsql') {
                $this->runProcess([(string) config('foodex.pg_dump_binary', 'pg_dump'), '--version']);
                $this->runProcess([(string) config('foodex.pg_restore_binary', 'pg_restore'), '--version']);
            } else {
                throw new RuntimeException('Database backup is not supported for this database driver.');
            }
        }
    }

    public function backupFiles(string $packagePath): string
    {
        $backupDirectory = $this->newBackupDirectory('files');
        $filesDirectory = $backupDirectory.'/existing';
        $this->ensureDirectory($filesDirectory);

        $targets = [];
        $existing = [];

        foreach ($this->archiveEntries($packagePath) as $relativePath) {
            $targets[] = $relativePath;
            $target = $this->releaseRoot().'/'.$relativePath;

            if (is_file($target)) {
                $backupPath = $filesDirectory.'/'.$relativePath;
                $this->ensureDirectory(dirname($backupPath));

                if (! copy($target, $backupPath)) {
                    throw new RuntimeException('Existing release file could not be backed up.');
                }

                $existing[] = $relativePath;
            } elseif (file_exists($target)) {
                throw new RuntimeException('Update target conflicts with an existing non-file path.');
            }
        }

        $manifest = json_encode([
            'targets' => $targets,
            'existing' => $existing,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($backupDirectory.'/files.json', $manifest.PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('File rollback manifest could not be written.');
        }

        $this->pruneOldBackupsQuietly();

        return $backupDirectory;
    }

    public function backupDatabase(bool $required): ?string
    {
        if (! $required) {
            return null;
        }

        $driver = DB::connection()->getDriverName();
        $backupDirectory = $this->newBackupDirectory('database');

        if ($driver === 'sqlite') {
            $source = (string) config('database.connections.sqlite.database');
            $snapshot = $backupDirectory.'/database.sqlite';

            if ($source === ':memory:' || ! is_file($source)) {
                throw new RuntimeException('SQLite database backup failed.');
            }

            $pdo = DB::connection()->getPdo();
            if ($pdo->inTransaction()) {
                throw new RuntimeException('SQLite database backup requires a committed database state.');
            }

            $quotedSnapshot = $pdo->quote($snapshot);
            if (! is_string($quotedSnapshot) || $quotedSnapshot === '') {
                throw new RuntimeException('SQLite database backup path could not be prepared.');
            }

            try {
                $pdo->exec('VACUUM INTO '.$quotedSnapshot);
            } catch (\Throwable $exception) {
                throw new RuntimeException('SQLite database backup failed.', 0, $exception);
            }

            if (! is_file($snapshot) || filesize($snapshot) === 0) {
                throw new RuntimeException('SQLite database backup did not produce a valid snapshot.');
            }

            $this->writeDatabaseMetadata($backupDirectory, 'sqlite', $snapshot);
            $this->pruneOldBackupsQuietly();

            return $backupDirectory;
        }

        if ($driver === 'mysql') {
            $connection = $this->databaseConnectionConfig();
            $snapshot = $backupDirectory.'/database.sql';
            $this->runProcess([
                $this->mysqlDumpBinary(),
                '--single-transaction',
                '--quick',
                '--skip-lock-tables',
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
                '--port='.(string) ($connection['port'] ?? '3306'),
                '--user='.(string) ($connection['username'] ?? ''),
                (string) ($connection['database'] ?? ''),
            ], [
                'MYSQL_PWD' => (string) ($connection['password'] ?? ''),
            ], null, $snapshot);

            if (! is_file($snapshot) || filesize($snapshot) === 0) {
                throw new RuntimeException('MySQL/MariaDB database backup did not produce a valid snapshot.');
            }

            $this->writeDatabaseMetadata($backupDirectory, 'mysql', $snapshot);
            $this->pruneOldBackupsQuietly();

            return $backupDirectory;
        }

        if ($driver === 'pgsql') {
            $connection = $this->databaseConnectionConfig();
            $snapshot = $backupDirectory.'/database.dump';
            $this->runProcess([
                (string) config('foodex.pg_dump_binary', 'pg_dump'),
                '--format=custom',
                '--no-owner',
                '--no-privileges',
                '--file='.$snapshot,
                '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
                '--port='.(string) ($connection['port'] ?? '5432'),
                '--username='.(string) ($connection['username'] ?? ''),
                (string) ($connection['database'] ?? ''),
            ], [
                'PGPASSWORD' => (string) ($connection['password'] ?? ''),
            ]);

            if (! is_file($snapshot) || filesize($snapshot) === 0) {
                throw new RuntimeException('PostgreSQL database backup did not produce a valid snapshot.');
            }

            $this->writeDatabaseMetadata($backupDirectory, 'pgsql', $snapshot);
            $this->pruneOldBackupsQuietly();

            return $backupDirectory;
        }

        throw new RuntimeException('Database backup is not supported for this database driver.');
    }


    /** @return array{root:string,free_bytes:int|null,required_bytes:int,ok:bool} */
    public function diskPreflight(int $requiredBytes = 0): array
    {
        $root = $this->backupRoot();
        $free = disk_free_space($root);
        $requiredBytes = max(0, $requiredBytes);

        return [
            'root' => $root,
            'free_bytes' => $free === false ? null : (int) $free,
            'required_bytes' => $requiredBytes,
            'ok' => $free !== false && $free >= $requiredBytes,
        ];
    }

    public function assertDiskPreflight(int $requiredBytes = 0): void
    {
        if (! $this->diskPreflight($requiredBytes)['ok']) {
            throw new RuntimeException('Insufficient free disk space for safe update and rollback.');
        }
    }

    /**
     * Pure retention selection (unit-testable). Per kind: newest verified
     * backup is always kept; if none verified, newest overall is kept, so
     * the only usable backup is never deleted. Others older than retention
     * are selected for pruning.
     *
     * @param  list<array{reference:string,kind?:string,created_at:int|string,verified?:bool,available?:bool}>  $backups
     * @return list<string> references to delete
     */
    public static function selectBackupsToPrune(array $backups, int $retentionDays, ?int $nowTimestamp = null): array
    {
        $cutoff = ($nowTimestamp ?? time()) - (max(1, $retentionDays) * 86400);
        $byKind = [];
        foreach ($backups as $backup) {
            $created = is_int($backup['created_at']) ? $backup['created_at'] : strtotime((string) $backup['created_at']);
            $byKind[(string) ($backup['kind'] ?? 'database')][] = [
                'reference' => (string) $backup['reference'],
                'created_at' => $created === false ? 0 : $created,
                'verified' => (bool) ($backup['verified'] ?? $backup['available'] ?? false),
            ];
        }

        $delete = [];
        foreach ($byKind as $rows) {
            usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);
            $keep = null;
            foreach ($rows as $row) {
                if ($row['verified']) {
                    $keep = $row['reference'];
                    break;
                }
            }
            $keep ??= $rows[0]['reference'] ?? null;
            foreach ($rows as $row) {
                if ($row['reference'] !== $keep && $row['created_at'] < $cutoff) {
                    $delete[] = $row['reference'];
                }
            }
        }

        return $delete;
    }

    /** @return list<string> pruned references */
    public function pruneOldBackups(?int $retentionDays = null): array
    {
        $retentionDays = max(1, $retentionDays ?? (int) config('foodex.update_backup_retention_days', 30));
        $root = $this->backupRoot();
        $rows = [];
        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $reference = basename($directory);
            if (preg_match('/^(\d{8}-\d{6})-(database|files)-[a-f0-9]{10}$/', $reference, $m) !== 1) {
                continue;
            }
            $created = \DateTimeImmutable::createFromFormat('Ymd-His', $m[1]);
            $rows[] = [
                'reference' => $reference,
                'kind' => $m[2],
                'created_at' => $created === false ? (int) filemtime($directory) : $created->getTimestamp(),
                'verified' => $this->backupVerified($directory, $m[2]),
            ];
        }

        $pruned = [];
        foreach (self::selectBackupsToPrune($rows, $retentionDays) as $reference) {
            $path = $root.'/'.$reference;
            // Pattern-matched direct child of backup root only.
            if (dirname($path) === $root && is_dir($path) && $this->deleteDirectory($path)) {
                $pruned[] = $reference;
            }
        }

        return $pruned;
    }

    private function pruneOldBackupsQuietly(): void
    {
        try {
            $this->pruneOldBackups();
        } catch (\Throwable) {
            // Retention failure must not fail a successful backup/update.
        }
    }

    private function backupVerified(string $directory, string $kind): bool
    {
        try {
            if ($kind === 'files') {
                $manifest = json_decode((string) @file_get_contents($directory.'/files.json'), true);

                return is_array($manifest) && isset($manifest['targets'], $manifest['existing']);
            }
            $this->verifyDatabaseBackup($directory);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function deleteDirectory(string $path): bool
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        return @rmdir($path);
    }

    public function enterMaintenanceMode(): void
    {
        if (Artisan::call('down') !== 0) {
            throw new RuntimeException('Maintenance mode could not be enabled.');
        }
    }

    public function extractRelease(string $packagePath): void
    {
        $archive = $this->openArchive($packagePath);

        try {
            foreach ($this->archiveEntriesFrom($archive) as $relativePath) {
                $stream = $archive->getStream($relativePath);
                if (! is_resource($stream)) {
                    throw new RuntimeException('Update archive entry could not be read.');
                }

                $target = $this->releaseRoot().'/'.$relativePath;
                $this->ensureDirectory(dirname($target));
                $temporary = $target.'.foodex-update-'.bin2hex(random_bytes(6));
                $destination = fopen($temporary, 'wb');

                if ($destination === false) {
                    fclose($stream);
                    throw new RuntimeException('Update file could not be staged.');
                }

                $copied = stream_copy_to_stream($stream, $destination);
                fclose($stream);
                fclose($destination);

                if ($copied === false) {
                    @unlink($temporary);
                    throw new RuntimeException('Update file could not be written.');
                }

                @chmod($temporary, 0644);

                if (! @rename($temporary, $target)) {
                    @unlink($temporary);
                    throw new RuntimeException('Update file could not be activated.');
                }

                $this->normalizePublicAssetPermissions($relativePath, $target);
            }
        } finally {
            $archive->close();
        }
    }

    public function runMigrations(): void
    {
        $exitCode = Artisan::call('migrate', ['--force' => true]);

        if ($exitCode !== 0) {
            $output = trim((string) Artisan::output());
            $output = preg_replace('/\s+/', ' ', $output) ?? $output;

            if (mb_strlen($output) > 1200) {
                $output = mb_substr($output, 0, 1200).'…';
            }

            throw new RuntimeException(
                $output !== ''
                    ? 'Update migrations failed: '.$output
                    : 'Update migrations failed with exit code '.$exitCode.'.'
            );
        }
    }

    public function rebuildCaches(): void
    {
        if (Artisan::call('optimize:clear') !== 0
            || Artisan::call('config:cache') !== 0
            || Artisan::call('view:cache') !== 0) {
            throw new RuntimeException('Application caches could not be rebuilt.');
        }

        // Built-in role definitions are configuration-authoritative, while live
        // authorization reads the persisted permission_role matrix. Reconcile in
        // a fresh PHP process only after config:cache so upgrades cannot finish
        // with new role definitions but stale database grants.
        $this->reconcileBuiltInJobRoles();

        $this->ensurePublicStorageLink();
        $this->scheduler->provisionCron();
        app(ArkanPostUpdateConvergenceService::class)->converge();
    }

    public function healthCheck(): void
    {
        DB::select('select 1');

        $probeDirectory = storage_path('app/system');
        $this->ensureDirectory($probeDirectory);
        $probe = $probeDirectory.'/update-health-'.bin2hex(random_bytes(5));

        if (file_put_contents($probe, 'ok', LOCK_EX) === false) {
            throw new RuntimeException('Storage health check failed.');
        }

        @unlink($probe);

        $version = trim((string) @file_get_contents(base_path('../VERSION')));
        if ($version === '') {
            throw new RuntimeException('Updated release version could not be read.');
        }

        $this->assertDependencyRuntimeHealthy();
    }

    private function assertDependencyRuntimeHealthy(): void
    {
        $runtime = DependencyRuntime::forApplication();
        $pin = $runtime->pin();

        if ($pin === null) {
            return;
        }

        $runtime->activatePinned();
        $pointer = $runtime->activePointer();
        if (($pointer['lock_sha256'] ?? null) !== ($pin['lock_sha256'] ?? null)) {
            throw new RuntimeException('Bundled dependency runtime is not active after the update.');
        }
    }

    public function rollbackFiles(string $backupReference): void
    {
        $manifestPath = $backupReference.'/files.json';
        if (! is_file($manifestPath)) {
            throw new RuntimeException('File rollback manifest is missing.');
        }

        try {
            $payload = json_decode((string) file_get_contents($manifestPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('File rollback manifest is invalid.');
        }

        if (! is_array($payload)) {
            throw new RuntimeException('File rollback manifest is invalid.');
        }

        $targets = $this->stringList($payload['targets'] ?? []);
        $existing = $this->stringList($payload['existing'] ?? []);

        foreach ($targets as $relativePath) {
            $target = $this->releaseRoot().'/'.$this->safeRelativePath($relativePath);
            if (is_file($target) && ! @unlink($target)) {
                throw new RuntimeException('Updated file could not be removed during rollback.');
            }
        }

        foreach ($existing as $relativePath) {
            $safePath = $this->safeRelativePath($relativePath);
            $source = $backupReference.'/existing/'.$safePath;
            $target = $this->releaseRoot().'/'.$safePath;
            $this->ensureDirectory(dirname($target));

            if (! is_file($source) || ! copy($source, $target)) {
                throw new RuntimeException('Original release file could not be restored.');
            }
        }
    }

    public function verifyDatabaseBackup(string $backupReference): void
    {
        $metadataPath = rtrim($backupReference, '/\\\\').'/database.json';
        try {
            $metadata = json_decode((string) file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Database backup verification metadata is invalid.');
        }

        if (! is_array($metadata) || ! is_string($metadata['driver'] ?? null) || ! is_string($metadata['snapshot'] ?? null)) {
            throw new RuntimeException('Database backup verification metadata is invalid.');
        }

        $snapshot = $metadata['snapshot'];
        if (! is_file($snapshot) || filesize($snapshot) === 0) {
            throw new RuntimeException('Database backup snapshot is missing or empty.');
        }

        if ($metadata['driver'] === 'sqlite') {
            try {
                $pdo = new \PDO('sqlite:'.$snapshot, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                $pdo->query('PRAGMA schema_version')->fetchColumn();
                $result = $pdo->query('PRAGMA integrity_check')->fetchColumn();
            } catch (\Throwable $exception) {
                throw new RuntimeException('SQLite backup verification failed.', 0, $exception);
            }
            if ($result !== 'ok') {
                throw new RuntimeException('SQLite backup integrity verification failed.');
            }

            return;
        }

        if ($metadata['driver'] === 'mysql') {
            $this->runProcess([(string) config('foodex.mysql_client_binary', 'mysql'), '--version']);
            $handle = fopen($snapshot, 'rb');
            $prefix = $handle === false ? false : fread($handle, 4096);
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (! is_string($prefix) || $prefix === '' || (! str_contains($prefix, 'MySQL dump') && ! str_contains($prefix, 'MariaDB dump'))) {
                throw new RuntimeException('MySQL/MariaDB backup does not have a recognized restorable dump header.');
            }

            return;
        }

        if ($metadata['driver'] === 'pgsql') {
            $this->runProcess([(string) config('foodex.pg_restore_binary', 'pg_restore'), '--list', $snapshot]);

            return;
        }

        throw new RuntimeException('Database backup verification driver is unsupported.');
    }

    public function rollbackDatabase(string $backupReference): void
    {
        $metadataPath = $backupReference.'/database.json';

        try {
            $metadata = json_decode((string) file_get_contents($metadataPath), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Database rollback metadata is invalid.');
        }

        if (! is_array($metadata)
            || ! is_string($metadata['driver'] ?? null)
            || ! is_string($metadata['snapshot'] ?? null)) {
            throw new RuntimeException('Database rollback metadata is invalid.');
        }

        $snapshot = $metadata['snapshot'];

        if ($metadata['driver'] === 'sqlite') {
            $database = (string) config('database.connections.sqlite.database');
            DB::purge();

            foreach ([$database.'-wal', $database.'-shm', $database.'-journal'] as $sidecar) {
                if (is_file($sidecar) && ! @unlink($sidecar)) {
                    throw new RuntimeException('SQLite rollback sidecar could not be removed.');
                }
            }

            if (! is_file($snapshot) || ! copy($snapshot, $database)) {
                throw new RuntimeException('SQLite database rollback failed.');
            }

            return;
        }

        if ($metadata['driver'] === 'mysql') {
            $connection = $this->databaseConnectionConfig();
            DB::purge();
            $this->runProcess([
                (string) config('foodex.mysql_client_binary', 'mysql'),
                '--default-character-set=utf8mb4',
                '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
                '--port='.(string) ($connection['port'] ?? '3306'),
                '--user='.(string) ($connection['username'] ?? ''),
                (string) ($connection['database'] ?? ''),
            ], [
                'MYSQL_PWD' => (string) ($connection['password'] ?? ''),
            ], $snapshot);

            return;
        }

        if ($metadata['driver'] === 'pgsql') {
            $connection = $this->databaseConnectionConfig();
            DB::purge();
            $this->runProcess([
                (string) config('foodex.pg_restore_binary', 'pg_restore'),
                '--clean',
                '--if-exists',
                '--no-owner',
                '--no-privileges',
                '--host='.(string) ($connection['host'] ?? '127.0.0.1'),
                '--port='.(string) ($connection['port'] ?? '5432'),
                '--username='.(string) ($connection['username'] ?? ''),
                '--dbname='.(string) ($connection['database'] ?? ''),
                $snapshot,
            ], [
                'PGPASSWORD' => (string) ($connection['password'] ?? ''),
            ]);

            return;
        }

        throw new RuntimeException('Database rollback driver is unsupported.');
    }

    public function exitMaintenanceMode(): void
    {
        if (Artisan::call('up') !== 0) {
            throw new RuntimeException('Maintenance mode could not be disabled.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function archiveEntries(string $packagePath): array
    {
        $archive = $this->openArchive($packagePath);

        try {
            return $this->archiveEntriesFrom($archive);
        } finally {
            $archive->close();
        }
    }

    /**
     * @return array<int, string>
     */
    private function archiveEntriesFrom(ZipArchive $archive): array
    {
        $entries = [];

        for ($index = 0; $index < $archive->numFiles; $index++) {
            $name = $archive->getNameIndex($index);
            if ($name === false || str_ends_with($name, '/')) {
                continue;
            }

            $entries[] = $this->safeRelativePath($name);
        }

        if ($entries === []) {
            throw new RuntimeException('Update archive contains no release files.');
        }

        return array_values(array_unique($entries));
    }

    private function openArchive(string $packagePath): ZipArchive
    {
        $archive = new ZipArchive;
        if ($archive->open($packagePath) !== true) {
            throw new RuntimeException('Update package is not a valid ZIP archive.');
        }

        return $archive;
    }

    private function safeRelativePath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));

        if ($normalized === ''
            || str_starts_with($normalized, '/')
            || str_contains($normalized, "\0")
            || preg_match('/(^|\/)\.\.($|\/)/', $normalized) === 1
            || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            throw new RuntimeException('Update archive contains an unsafe path.');
        }

        if ($normalized === '.env'
            || str_ends_with($normalized, '/.env')
            || preg_match('#(^|/)(storage|vendor|\.git)(/|$)#', $normalized) === 1) {
            throw new RuntimeException('Update archive targets a protected runtime path.');
        }

        return $normalized;
    }

    private function releaseRoot(): string
    {
        $root = realpath(dirname(base_path()));

        return $root !== false ? $root : dirname(base_path());
    }

    /**
     * Prefer an explicitly configured dump tool; otherwise discover the binary
     * that actually exists on the host (cPanel MariaDB ships mariadb-dump).
     */
    private function mysqlDumpBinary(): string
    {
        $configured = trim((string) config('foodex.mysql_dump_binary', ''));
        if ($configured !== '' && $configured !== 'mysqldump') {
            return $configured;
        }

        $finder = new ExecutableFinder;

        return $finder->find('mariadb-dump')
            ?? $finder->find('mysqldump')
            ?? 'mysqldump';
    }

    private function backupRoot(): string
    {
        $path = (string) config('foodex.update_backup_path', storage_path('app/system/update-backups'));
        $this->ensureDirectory($path);

        return $path;
    }

    private function newBackupDirectory(string $kind): string
    {
        $path = $this->backupRoot().'/'.now()->format('Ymd-His').'-'.$kind.'-'.bin2hex(random_bytes(5));
        $this->ensureDirectory($path);

        return $path;
    }

    private function normalizePublicAssetPermissions(string $relativePath, string $target): void
    {
        if (str_starts_with($relativePath, 'backend/public/')) {
            $this->normalizePublicAssetTree($target, rtrim(public_path(), DIRECTORY_SEPARATOR), true);

            return;
        }

        if (preg_match('#^(assets|brand|demo|preview)/#', $relativePath) === 1) {
            // Supported shared-host deployments may serve the release root
            // directly while Laravel remains under backend/. The update bundle
            // mirrors static-only public files there; never mirror PHP/front
            // controller or .htaccess files.
            $this->normalizePublicAssetTree(
                $target,
                rtrim($this->releaseRoot(), DIRECTORY_SEPARATOR),
                false,
            );
        }
    }

    private function normalizePublicAssetTree(string $target, string $publicRoot, bool $normalizeRoot): void
    {
        if (! @chmod($target, 0644)) {
            throw new RuntimeException('Updated public asset permissions could not be normalized.');
        }

        $directory = dirname($target);

        while (str_starts_with($directory.DIRECTORY_SEPARATOR, $publicRoot.DIRECTORY_SEPARATOR)) {
            if ($directory === $publicRoot && ! $normalizeRoot) {
                break;
            }

            if (! @chmod($directory, 0755)) {
                throw new RuntimeException('Public asset directory permissions could not be normalized.');
            }

            if ($directory === $publicRoot) {
                break;
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                break;
            }

            $directory = $parent;
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (! is_dir($path) && ! @mkdir($path, 0750, true) && ! is_dir($path)) {
            throw new RuntimeException('Required updater directory could not be prepared.');
        }
    }

    private function reconcileBuiltInJobRoles(): void
    {
        $php = (string) config('foodex.scheduler_php_binary', PHP_BINDIR.'/php');
        $artisan = base_path('artisan');

        if ($php === '' || ! is_file($artisan)) {
            throw new RuntimeException('Built-in role reconciliation runtime is unavailable.');
        }

        $this->runProcess([
            $php,
            $artisan,
            'db:seed',
            '--class=Database\\Seeders\\BuiltInJobRoleSeeder',
            '--force',
            '--no-interaction',
        ]);
    }

    private function ensurePublicStorageLink(): void
    {
        $publicRoot = (string) config('filesystems.disks.public.root');
        $this->ensureDirectory($publicRoot);

        $publicLink = public_path('storage');
        if (! is_link($publicLink) && ! is_dir($publicLink)) {
            Artisan::call('storage:link');
        }

        if (! is_link($publicLink) && ! is_dir($publicLink)) {
            throw new RuntimeException('The public/storage link could not be prepared after the update.');
        }
    }

    private function writeDatabaseMetadata(string $directory, string $driver, string $snapshot): void
    {
        $json = json_encode([
            'driver' => $driver,
            'snapshot' => $snapshot,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if (file_put_contents($directory.'/database.json', $json.PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('Database rollback metadata could not be written.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseConnectionConfig(): array
    {
        $name = (string) config('database.default');

        return (array) config('database.connections.'.$name, []);
    }

    /**
     * @param  array<int, string>  $command
     * @param  array<string, string>  $extraEnvironment
     */
    private function runProcess(
        array $command,
        array $extraEnvironment = [],
        ?string $stdinPath = null,
        ?string $stdoutPath = null,
    ): void {
        $environment = getenv();

        foreach ($extraEnvironment as $key => $value) {
            $environment[$key] = $value;
        }

        $descriptors = [
            0 => $stdinPath === null ? ['pipe', 'r'] : ['file', $stdinPath, 'r'],
            1 => $stdoutPath === null ? ['pipe', 'w'] : ['file', $stdoutPath, 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, $environment);

        if (! is_resource($process)) {
            throw new RuntimeException('Required database backup tool could not be started.');
        }

        /** @var array<int, resource> $pipes */
        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }
        if (isset($pipes[1])) {
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        if (isset($pipes[2])) {
            stream_get_contents($pipes[2]);
            fclose($pipes[2]);
        }

        if (proc_close($process) !== 0) {
            throw new RuntimeException('Required database backup tool failed.');
        }
    }

    /**
     * @return array<int, string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $items[] = $item;
            }
        }

        return $items;
    }
}
