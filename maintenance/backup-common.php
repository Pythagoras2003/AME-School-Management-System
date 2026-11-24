<?php

declare(strict_types=1);

const AME_BACKUP_MAGIC = 'AMEBKP01';
const AME_BACKUP_CHUNK_SIZE = 1048576;
const AME_BACKUP_PBKDF2_ITERATIONS = 200000;

function ame_backup_key(): string
{
    $key = getenv('AME_BACKUP_KEY');
    if ($key === false || strlen($key) < 32) {
        throw new RuntimeException('Set AME_BACKUP_KEY to a secret of at least 32 characters, stored separately from this application and its backups.');
    }
    return $key;
}

function ame_backup_write_all($handle, string $data): void
{
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
        $written = fwrite($handle, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('A backup file could not be written completely.');
        }
        $offset += $written;
    }
}

function ame_backup_read_exact($handle, int $length): string
{
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread($handle, $length - strlen($data));
        if ($chunk === false || $chunk === '') {
            throw new RuntimeException('The encrypted backup is truncated or unreadable.');
        }
        $data .= $chunk;
    }
    return $data;
}

function ame_backup_encrypt_file(string $sourcePath, string $destinationPath, string $secret): void
{
    $input = fopen($sourcePath, 'rb');
    $output = fopen($destinationPath, 'xb');
    if (!$input || !$output) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        throw new RuntimeException('Encrypted backup files could not be opened.');
    }

    $salt = random_bytes(16);
    $encryptionKey = hash_pbkdf2('sha256', $secret, $salt, AME_BACKUP_PBKDF2_ITERATIONS, 32, true);
    $counter = 0;
    try {
        ame_backup_write_all($output, AME_BACKUP_MAGIC . $salt);
        while (!feof($input)) {
            $plaintext = fread($input, AME_BACKUP_CHUNK_SIZE);
            if ($plaintext === false) throw new RuntimeException('The archive could not be read for encryption.');
            if ($plaintext === '') break;
            $length = strlen($plaintext);
            $nonce = random_bytes(12);
            $aad = AME_BACKUP_MAGIC . $salt . pack('N2', $counter, $length);
            $tag = '';
            $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
            if ($ciphertext === false || strlen($tag) !== 16) {
                throw new RuntimeException('The archive could not be encrypted.');
            }
            ame_backup_write_all($output, pack('N', $length) . $nonce . $tag . $ciphertext);
            $counter++;
        }

        $nonce = random_bytes(12);
        $aad = AME_BACKUP_MAGIC . $salt . pack('N2', $counter, 0);
        $tag = '';
        $finalTag = openssl_encrypt('', 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad, 16);
        if ($finalTag === false || strlen($tag) !== 16) {
            throw new RuntimeException('The archive could not be finalized securely.');
        }
        ame_backup_write_all($output, pack('N', 0) . $nonce . $tag);
        fflush($output);
    } catch (Throwable $exception) {
        fclose($input);
        fclose($output);
        if (is_file($destinationPath)) unlink($destinationPath);
        throw $exception;
    }
    fclose($input);
    fclose($output);
}

function ame_backup_decrypt_file(string $sourcePath, string $destinationPath, string $secret): void
{
    $input = fopen($sourcePath, 'rb');
    $output = fopen($destinationPath, 'xb');
    if (!$input || !$output) {
        if (is_resource($input)) fclose($input);
        if (is_resource($output)) fclose($output);
        throw new RuntimeException('Encrypted backup files could not be opened.');
    }

    try {
        $header = ame_backup_read_exact($input, strlen(AME_BACKUP_MAGIC) + 16);
        if (substr($header, 0, strlen(AME_BACKUP_MAGIC)) !== AME_BACKUP_MAGIC) {
            throw new RuntimeException('This file is not a supported AME backup.');
        }
        $salt = substr($header, strlen(AME_BACKUP_MAGIC));
        $encryptionKey = hash_pbkdf2('sha256', $secret, $salt, AME_BACKUP_PBKDF2_ITERATIONS, 32, true);
        $counter = 0;
        $foundFinalFrame = false;
        while (!feof($input)) {
            $lengthBytes = fread($input, 4);
            if ($lengthBytes === false || $lengthBytes === '') break;
            if (strlen($lengthBytes) !== 4) throw new RuntimeException('The encrypted backup has an incomplete frame.');
            $length = unpack('Nlength', $lengthBytes)['length'];
            if ($length > AME_BACKUP_CHUNK_SIZE) throw new RuntimeException('The encrypted backup contains an invalid frame size.');
            $nonce = ame_backup_read_exact($input, 12);
            $tag = ame_backup_read_exact($input, 16);
            $ciphertext = $length > 0 ? ame_backup_read_exact($input, $length) : '';
            $aad = AME_BACKUP_MAGIC . $salt . pack('N2', $counter, $length);
            $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $nonce, $tag, $aad);
            if ($plaintext === false || strlen($plaintext) !== $length) {
                throw new RuntimeException('The backup failed authentication. Check the key and archive integrity.');
            }
            if ($length === 0) {
                $foundFinalFrame = true;
                if (fread($input, 1) !== '') throw new RuntimeException('Unexpected data follows the authenticated backup end marker.');
                break;
            }
            ame_backup_write_all($output, $plaintext);
            $counter++;
        }
        if (!$foundFinalFrame) throw new RuntimeException('The encrypted backup is missing its authenticated end marker.');
        fflush($output);
    } catch (Throwable $exception) {
        fclose($input);
        fclose($output);
        if (is_file($destinationPath)) unlink($destinationPath);
        throw $exception;
    }
    fclose($input);
    fclose($output);
}

function ame_backup_mysql_option_value(string $value): string
{
    if (preg_match('/[\r\n\x00]/', $value) === 1) {
        throw new RuntimeException('Database connection settings cannot contain line breaks or null bytes.');
    }
    return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
}

function ame_backup_mysql_defaults_file(array $config): string
{
    $lines = [
        '[client]',
        'host=' . ame_backup_mysql_option_value($config['host']),
        'user=' . ame_backup_mysql_option_value($config['user']),
        'password=' . ame_backup_mysql_option_value($config['password']),
        'default-character-set=utf8mb4',
    ];
    if ($config['port'] !== null) $lines[] = 'port=' . (int) $config['port'];
    $path = tempnam(sys_get_temp_dir(), 'ame_mysql_');
    if ($path === false) {
        throw new RuntimeException('A temporary MySQL client configuration could not be created.');
    }
    if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL, LOCK_EX) === false) {
        unlink($path);
        throw new RuntimeException('A temporary MySQL client configuration could not be created.');
    }
    @chmod($path, 0600);
    return $path;
}

function ame_backup_mysql_binary(string $binaryName): string
{
    $environmentName = strtoupper(str_replace(['.', '-'], '_', $binaryName));
    $configured = getenv('AME_' . $environmentName . '_PATH');
    if ($configured !== false && $configured !== '') {
        if (!is_file($configured)) throw new RuntimeException('Configured MySQL utility does not exist: ' . $environmentName . '_PATH.');
        return $configured;
    }
    if (DIRECTORY_SEPARATOR === '\\') {
        $wampRoot = dirname(__DIR__, 3);
        $matches = glob($wampRoot . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysql' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $binaryName . '.exe');
        if ($matches) {
            natsort($matches);
            return (string) end($matches);
        }
        throw new RuntimeException('Could not find ' . $binaryName . '.exe under the WAMP MySQL directories. Set AME_' . $environmentName . '_PATH.');
    }
    return $binaryName;
}

function ame_backup_path_is_public(string $path): bool
{
    $publicRoot = realpath(dirname(__DIR__, 2));
    if ($publicRoot === false) return true;
    $resolvedPath = realpath($path);
    if ($resolvedPath === false) {
        $unresolvedPath = $path;
        $suffix = [];
        while (!file_exists($unresolvedPath)) {
            $parent = dirname($unresolvedPath);
            if ($parent === $unresolvedPath) return true;
            array_unshift($suffix, basename($unresolvedPath));
            $unresolvedPath = $parent;
        }
        $resolvedPath = realpath($unresolvedPath);
        if ($resolvedPath === false) return true;
        foreach ($suffix as $part) $resolvedPath .= DIRECTORY_SEPARATOR . $part;
    }
    $normalize = static function (string $value): string {
        $value = str_replace('\\', '/', $value);
        return DIRECTORY_SEPARATOR === '\\' ? strtolower(rtrim($value, '/')) : rtrim($value, '/');
    };
    $publicRoot = $normalize($publicRoot);
    $resolvedPath = $normalize($resolvedPath);
    return $resolvedPath === $publicRoot || strpos($resolvedPath, $publicRoot . '/') === 0;
}
