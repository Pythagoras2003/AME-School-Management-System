<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/backup-common.php';

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'Backup failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
});

function ame_backup_run_dump(array $config, string $dumpPath, string $errorPath, string $defaultsPath): void
{
    $command = [
        ame_backup_mysql_binary('mysqldump'),
        '--defaults-extra-file=' . $defaultsPath,
        '--single-transaction',
        '--quick',
        '--hex-blob',
        '--default-character-set=utf8mb4',
        $config['name'],
    ];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['file', $dumpPath, 'wb'],
        2 => ['file', $errorPath, 'wb'],
    ], $pipes);
    if (!is_resource($process)) throw new RuntimeException('MySQL dump could not be started.');
    fclose($pipes[0]);
    $status = proc_close($process);
    $error = is_file($errorPath) ? trim((string) file_get_contents($errorPath)) : '';
    if ($status !== 0 || !is_file($dumpPath) || filesize($dumpPath) < 1) {
        throw new RuntimeException('MySQL dump failed' . ($error !== '' ? ': ' . $error : '.'));
    }
}

function ame_backup_add_private_files(ZipArchive $archive, PDO $pdo, string $table, string $directory, string $archivePrefix): array
{
    $query = $table === 'documents'
        ? 'SELECT storage_key FROM documents ORDER BY id'
        : 'SELECT storage_key FROM facility_photos ORDER BY id';
    $storageKeys = $pdo->query($query)->fetchAll(PDO::FETCH_COLUMN);
    if ($storageKeys && ame_backup_path_is_public($directory)) {
        throw new RuntimeException('Private file storage must be outside the web-accessible project directory.');
    }
    $manifestEntries = [];
    $seen = [];
    foreach ($storageKeys as $storageKey) {
        $storageKey = (string) $storageKey;
        if (!preg_match('/\A[a-f0-9]{48}\.(?:pdf|jpg|jpeg|png|webp)\z/i', $storageKey)) {
            throw new RuntimeException('A stored private-file reference has an unsafe or unsupported storage key.');
        }
        if (isset($seen[$storageKey])) throw new RuntimeException('Duplicate private-file storage keys were found.');
        $seen[$storageKey] = true;
        $source = $directory . DIRECTORY_SEPARATOR . $storageKey;
        if (!is_file($source) || !is_readable($source)) {
            throw new RuntimeException('A referenced private file is missing or unreadable: ' . $storageKey);
        }
        $archivePath = $archivePrefix . '/' . $storageKey;
        if (!$archive->addFile($source, $archivePath)) {
            throw new RuntimeException('A referenced private file could not be added to the archive.');
        }
        $manifestEntries[] = [
            'path' => $archivePath,
            'size' => filesize($source),
            'sha256' => hash_file('sha256', $source),
        ];
    }
    return $manifestEntries;
}

$config = ame_db_config();
$secret = ame_backup_key();
$configuredDirectory = getenv('AME_BACKUP_DIR');
$backupDirectory = $configuredDirectory !== false && trim($configuredDirectory) !== ''
    ? $configuredDirectory
    : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'ame_backups';
if (ame_backup_path_is_public($backupDirectory)) {
    throw new RuntimeException('Backups must be stored outside the web-accessible project directory.');
}
if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0700, true) && !is_dir($backupDirectory)) {
    throw new RuntimeException('Backup directory could not be created.');
}
$backupDirectory = realpath($backupDirectory) ?: $backupDirectory;
if (!class_exists('ZipArchive')) throw new RuntimeException('PHP Zip support is required to create backups.');
if (!extension_loaded('openssl')) throw new RuntimeException('PHP OpenSSL support is required to encrypt backups.');

$temporaryFiles = [];
$defaultsPath = null;
$archivePath = tempnam($backupDirectory, '.ame-archive_');
$dumpPath = tempnam($backupDirectory, '.ame-dump_');
$errorPath = tempnam(sys_get_temp_dir(), 'ame_dump_error_');
$temporaryFiles = array_values(array_filter([$archivePath, $dumpPath, $errorPath], 'is_string'));
if ($archivePath === false || $dumpPath === false || $errorPath === false) {
    foreach ($temporaryFiles as $temporaryFile) if (is_file($temporaryFile)) unlink($temporaryFile);
    throw new RuntimeException('Temporary backup files could not be created.');
}
@chmod($archivePath, 0600);
@chmod($dumpPath, 0600);
@chmod($errorPath, 0600);

try {
    $defaultsPath = ame_backup_mysql_defaults_file($config);
    $temporaryFiles[] = $defaultsPath;
    ame_backup_run_dump($config, $dumpPath, $errorPath, $defaultsPath);

    $archive = new ZipArchive();
    if ($archive->open($archivePath, ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('A temporary backup archive could not be opened.');
    }
    try {
        if (!$archive->addFile($dumpPath, 'database.sql')) {
            throw new RuntimeException('The database dump could not be added to the archive.');
        }
        $files = [[
            'path' => 'database.sql',
            'size' => filesize($dumpPath),
            'sha256' => hash_file('sha256', $dumpPath),
        ]];
        $pdo = ame_db();
        $files = array_merge(
            $files,
            ame_backup_add_private_files($archive, $pdo, 'documents', ame_private_storage_directory('documents'), 'documents'),
            ame_backup_add_private_files($archive, $pdo, 'facility_photos', ame_private_storage_directory('facility_photos'), 'facility_photos')
        );
        $manifest = [
            'format' => 1,
            'created_at_utc' => gmdate('c'),
            'source_database' => $config['name'],
            'files' => $files,
        ];
        if (!$archive->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('The backup manifest could not be written.');
        }
        if (!$archive->close()) throw new RuntimeException('The backup archive could not be finalized.');
    } catch (Throwable $exception) {
        $archive->close();
        throw $exception;
    }

    $timestamp = gmdate('Ymd_His');
    $destination = $backupDirectory . DIRECTORY_SEPARATOR . 'ame-backup-' . $timestamp . '.amebackup';
    $encryptedTemporaryPath = $backupDirectory . DIRECTORY_SEPARATOR . '.ame-encrypted_' . bin2hex(random_bytes(8)) . '.part';
    $temporaryFiles[] = $encryptedTemporaryPath;
    ame_backup_encrypt_file($archivePath, $encryptedTemporaryPath, $secret);
    if (!rename($encryptedTemporaryPath, $destination)) {
        throw new RuntimeException('The encrypted backup could not be moved into its final location.');
    }

    $cutoff = time() - (30 * 86400);
    foreach (glob($backupDirectory . DIRECTORY_SEPARATOR . 'ame-backup-*.amebackup') ?: [] as $oldBackup) {
        if ($oldBackup !== $destination && filemtime($oldBackup) !== false && filemtime($oldBackup) < $cutoff && !unlink($oldBackup)) {
            fwrite(STDERR, 'Warning: an expired backup could not be removed: ' . basename($oldBackup) . PHP_EOL);
        }
    }
    fwrite(STDOUT, 'Encrypted backup created: ' . $destination . PHP_EOL);
} finally {
    foreach ($temporaryFiles as $temporaryFile) {
        if (is_file($temporaryFile)) unlink($temporaryFile);
    }
}
