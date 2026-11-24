<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/backup-common.php';

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, 'Restore failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
});

function ame_restore_copy_entry(ZipArchive $archive, array $entry, string $archivePath, array &$restoredFiles): void
{
    $name = $entry['path'] ?? '';
    if (!is_string($name) || !preg_match('~\A(documents|facility_photos)/([a-f0-9]{48}\.(?:pdf|jpg|jpeg|png|webp))\z~i', $name, $matches)) {
        throw new RuntimeException('The backup manifest contains an unsafe private-file path.');
    }
    if (!isset($entry['size'], $entry['sha256']) || !is_int($entry['size']) || $entry['size'] < 0
        || !is_string($entry['sha256']) || !preg_match('/\A[a-f0-9]{64}\z/i', $entry['sha256'])) {
        throw new RuntimeException('The backup manifest contains invalid file verification data.');
    }
    $relativePath = $matches[1] . '/' . $matches[2];
    if (isset($restoredFiles[$relativePath])) throw new RuntimeException('The backup manifest contains duplicate private-file paths.');
    $stream = $archive->getStream($relativePath);
    if (!is_resource($stream)) throw new RuntimeException('A private file listed in the backup manifest is missing.');
    $targetDirectory = $archivePath . DIRECTORY_SEPARATOR . $matches[1];
    if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0700, true) && !is_dir($targetDirectory)) {
        fclose($stream);
        throw new RuntimeException('A recovery directory could not be created.');
    }
    $targetPath = $targetDirectory . DIRECTORY_SEPARATOR . $matches[2];
    $output = fopen($targetPath, 'xb');
    if (!$output) {
        fclose($stream);
        throw new RuntimeException('A recovered private file could not be created.');
    }
    $restoredFiles[$relativePath] = $targetPath;
    $hash = hash_init('sha256');
    $size = 0;
    try {
        while (!feof($stream)) {
            $chunk = fread($stream, AME_BACKUP_CHUNK_SIZE);
            if ($chunk === false) throw new RuntimeException('A private file could not be read from the archive.');
            if ($chunk === '') break;
            ame_backup_write_all($output, $chunk);
            hash_update($hash, $chunk);
            $size += strlen($chunk);
        }
        fflush($output);
    } finally {
        fclose($stream);
        fclose($output);
    }
    if ($size !== $entry['size'] || !hash_equals(strtolower($entry['sha256']), hash_final($hash))) {
        throw new RuntimeException('A recovered private file failed its size or checksum verification.');
    }
}

function ame_restore_run_mysql(array $command, string $outputPath, string $errorPath, ?string $inputPath = null): void
{
    $descriptors = [
        0 => $inputPath === null ? ['pipe', 'r'] : ['file', $inputPath, 'r'],
        1 => ['file', $outputPath, 'wb'],
        2 => ['file', $errorPath, 'wb'],
    ];
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) throw new RuntimeException('The MySQL restore command could not be started.');
    if ($inputPath === null) fclose($pipes[0]);
    $status = proc_close($process);
    $error = is_file($errorPath) ? trim((string) file_get_contents($errorPath)) : '';
    if ($status !== 0) throw new RuntimeException('The MySQL restore command failed' . ($error !== '' ? ': ' . $error : '.'));
}

$archivePath = $argv[1] ?? '';
if ($archivePath === '' || !is_file($archivePath) || !is_readable($archivePath)) {
    throw new RuntimeException('Usage: php maintenance/restore.php <encrypted-backup-file>');
}
$archivePath = realpath($archivePath) ?: $archivePath;
$secret = ame_backup_key();
$config = ame_db_config();
$targetDatabase = getenv('AME_RESTORE_DATABASE');
if ($targetDatabase === false || !preg_match('/\A[A-Za-z0-9_]+\z/', $targetDatabase)) {
    throw new RuntimeException('Set AME_RESTORE_DATABASE to the name of a separately created, empty database.');
}
if (strcasecmp($targetDatabase, $config['name']) === 0) {
    throw new RuntimeException('Restore is blocked because the target database is the currently configured live database.');
}
if (!class_exists('ZipArchive')) throw new RuntimeException('PHP Zip support is required to restore backups.');
if (!extension_loaded('openssl')) throw new RuntimeException('PHP OpenSSL support is required to decrypt backups.');

$temporaryFiles = [];
$restoredFiles = [];
$restoreComplete = false;
$defaultsPath = null;
$decryptedPath = tempnam(sys_get_temp_dir(), 'ame_decrypt_');
$sqlPath = tempnam(sys_get_temp_dir(), 'ame_restore_sql_');
$outputPath = tempnam(sys_get_temp_dir(), 'ame_restore_out_');
$errorPath = tempnam(sys_get_temp_dir(), 'ame_restore_err_');
$temporaryFiles = array_values(array_filter([$decryptedPath, $sqlPath, $outputPath, $errorPath], 'is_string'));
if ($decryptedPath === false || $sqlPath === false || $outputPath === false || $errorPath === false) {
    foreach ($temporaryFiles as $temporaryFile) if (is_file($temporaryFile)) unlink($temporaryFile);
    throw new RuntimeException('Temporary restore files could not be created.');
}
foreach ($temporaryFiles as $temporaryFile) @chmod($temporaryFile, 0600);

try {
    if (!unlink($decryptedPath)) throw new RuntimeException('The temporary decryption destination could not be prepared.');
    ame_backup_decrypt_file($archivePath, $decryptedPath, $secret);
    $archive = new ZipArchive();
    if ($archive->open($decryptedPath) !== true) throw new RuntimeException('The decrypted backup is not a valid archive.');
    $manifestContents = $archive->getFromName('manifest.json');
    $manifest = is_string($manifestContents) ? json_decode($manifestContents, true) : null;
    if (!is_array($manifest) || ($manifest['format'] ?? null) !== 1 || !is_array($manifest['files'] ?? null)
        || !is_string($manifest['source_database'] ?? null)) {
        $archive->close();
        throw new RuntimeException('The backup manifest is missing or unsupported.');
    }
    if (strcasecmp($targetDatabase, $manifest['source_database']) === 0) {
        $archive->close();
        throw new RuntimeException('Restore target must differ from the database recorded in this backup.');
    }
    $sqlEntry = null;
    foreach ($manifest['files'] as $entry) {
        if (is_array($entry) && ($entry['path'] ?? null) === 'database.sql') {
            if ($sqlEntry !== null) {
                $archive->close();
                throw new RuntimeException('The backup manifest contains duplicate database dumps.');
            }
            $sqlEntry = $entry;
        }
    }
    if ($sqlEntry === null) {
        $archive->close();
        throw new RuntimeException('The backup does not contain a database dump.');
    }
    $sqlStream = $archive->getStream('database.sql');
    if (!is_resource($sqlStream)) {
        $archive->close();
        throw new RuntimeException('The database dump could not be read from the backup.');
    }
    $sqlOutput = fopen($sqlPath, 'wb');
    if (!$sqlOutput) {
        fclose($sqlStream);
        $archive->close();
        throw new RuntimeException('A temporary database dump could not be created.');
    }
    $sqlHash = hash_init('sha256');
    $sqlSize = 0;
    while (!feof($sqlStream)) {
        $chunk = fread($sqlStream, AME_BACKUP_CHUNK_SIZE);
        if ($chunk === false) {
            fclose($sqlStream);
            fclose($sqlOutput);
            $archive->close();
            throw new RuntimeException('The database dump could not be read completely.');
        }
        if ($chunk === '') break;
        ame_backup_write_all($sqlOutput, $chunk);
        hash_update($sqlHash, $chunk);
        $sqlSize += strlen($chunk);
    }
    fclose($sqlStream);
    fclose($sqlOutput);
    if (!is_int($sqlEntry['size'] ?? null) || !is_string($sqlEntry['sha256'] ?? null)
        || $sqlSize !== $sqlEntry['size'] || !hash_equals(strtolower($sqlEntry['sha256']), hash_final($sqlHash))) {
        $archive->close();
        throw new RuntimeException('The database dump failed its size or checksum verification.');
    }

    $recoveryRoot = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'ame_recovery_' . gmdate('Ymd_His');
    $documentsTarget = getenv('AME_RESTORE_DOCUMENTS_DIR');
    $facilityPhotosTarget = getenv('AME_RESTORE_FACILITY_PHOTOS_DIR');
    $documentsTarget = $documentsTarget !== false && trim($documentsTarget) !== ''
        ? $documentsTarget
        : $recoveryRoot . DIRECTORY_SEPARATOR . 'documents';
    $facilityPhotosTarget = $facilityPhotosTarget !== false && trim($facilityPhotosTarget) !== ''
        ? $facilityPhotosTarget
        : $recoveryRoot . DIRECTORY_SEPARATOR . 'facility_photos';
    if (ame_backup_path_is_public(dirname($documentsTarget)) || ame_backup_path_is_public(dirname($facilityPhotosTarget))) {
        $archive->close();
        throw new RuntimeException('Recovered private files must be stored outside the web-accessible project directory.');
    }
    foreach ([$documentsTarget, $facilityPhotosTarget] as $targetDirectory) {
        if (file_exists($targetDirectory)) {
            $archive->close();
            throw new RuntimeException('A recovery target already exists; choose new, empty directories.');
        }
    }
    foreach ([$documentsTarget, $facilityPhotosTarget] as $targetDirectory) {
        if (!mkdir($targetDirectory, 0700, true) || !is_dir($targetDirectory)) {
            $archive->close();
            throw new RuntimeException('A recovery target directory could not be created.');
        }
    }
    foreach ($manifest['files'] as $entry) {
        if (!is_array($entry) || ($entry['path'] ?? null) === 'database.sql') continue;
        if (!is_string($entry['path'] ?? null)) {
            $archive->close();
            throw new RuntimeException('The backup manifest contains an invalid private-file path.');
        }
        ame_restore_copy_entry($archive, $entry, strpos($entry['path'], 'documents/') === 0 ? $documentsTarget : $facilityPhotosTarget, $restoredFiles);
    }
    $archive->close();

    $targetConfig = $config;
    $targetConfig['name'] = $targetDatabase;
    $defaultsPath = ame_backup_mysql_defaults_file($targetConfig);
    $temporaryFiles[] = $defaultsPath;
    $pdo = new PDO(
        'mysql:host=' . $config['host'] . ';dbname=' . $targetDatabase . ';charset=utf8mb4' . ($config['port'] !== null ? ';port=' . $config['port'] : ''),
        $config['user'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    if ($pdo->query('SHOW TABLES')->fetchColumn() !== false) {
        throw new RuntimeException('The restore target database is not empty. No data was imported.');
    }

    ame_restore_run_mysql([
        ame_backup_mysql_binary('mysql'),
        '--defaults-extra-file=' . $defaultsPath,
        '--default-character-set=utf8mb4',
        $targetDatabase,
    ], $outputPath, $errorPath, $sqlPath);
    $pdo->query('SELECT 1 FROM schools LIMIT 0');
    fwrite(STDOUT, "Database restored to {$targetDatabase}.\n");
    fwrite(STDOUT, 'Document files restored to ' . $documentsTarget . PHP_EOL);
    fwrite(STDOUT, 'Facility-photo files restored to ' . $facilityPhotosTarget . PHP_EOL);
    fwrite(STDOUT, "The running application was not reconfigured or overwritten.\n");
    $restoreComplete = true;
} finally {
    foreach ($temporaryFiles as $temporaryFile) {
        if (is_file($temporaryFile)) unlink($temporaryFile);
    }
    if (!$restoreComplete) {
        foreach ($restoredFiles as $restoredFile) {
            if (is_file($restoredFile)) @unlink($restoredFile);
        }
        foreach (array_unique(array_map('dirname', array_values($restoredFiles))) as $createdDirectory) {
            if (is_dir($createdDirectory)) @rmdir($createdDirectory);
        }
        foreach ([$documentsTarget ?? null, $facilityPhotosTarget ?? null] as $targetDirectory) {
            if (is_string($targetDirectory) && is_dir($targetDirectory)) @rmdir($targetDirectory);
        }
    }
}
