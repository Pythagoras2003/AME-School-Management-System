<?php

declare(strict_types=1);

function ame_app_base_path(): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($scriptName === '') {
        return '';
    }

    $scriptDirectory = dirname($scriptName);
    if (basename($scriptDirectory) === 'api') {
        $scriptDirectory = dirname($scriptDirectory);
    }

    return $scriptDirectory === '/' || $scriptDirectory === '.'
        ? ''
        : rtrim($scriptDirectory, '/');
}

function ame_app_url(string $path): string
{
    return ame_app_base_path() . '/' . ltrim($path, '/');
}

function ame_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = ame_db_config();
    $dsn = 'mysql:host=' . $config['host'] . ';dbname=' . $config['name'] . ';charset=utf8mb4';
    if ($config['port'] !== null) $dsn .= ';port=' . $config['port'];
    $pdo = new PDO($dsn, $config['user'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function ame_db_config(): array
{
    $name = getenv('AME_DB_NAME');
    $host = getenv('AME_DB_HOST');
    $user = getenv('AME_DB_USER');
    $password = getenv('AME_DB_PASSWORD');
    $port = getenv('AME_DB_PORT');
    $name = $name !== false && $name !== '' ? $name : 'ame_school_management';
    if (strlen($name) > 64 || !preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
        throw new RuntimeException('AME_DB_NAME must contain 1 to 64 letters, numbers, or underscores.');
    }
    if ($host !== false && preg_match('/[;\r\n\x00]/', $host) === 1) {
        throw new RuntimeException('AME_DB_HOST contains invalid characters.');
    }
    if ($port !== false && $port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
        throw new RuntimeException('AME_DB_PORT must be a TCP port from 1 to 65535.');
    }

    return [
        'host' => $host !== false && $host !== '' ? $host : '127.0.0.1',
        'name' => $name,
        'user' => $user !== false && $user !== '' ? $user : 'root',
        'password' => $password !== false ? $password : '',
        'port' => $port !== false && $port !== '' ? (int) $port : null,
    ];
}

function ame_private_storage_directory(string $type): string
{
    $directories = [
        'documents' => ['AME_PRIVATE_DOCUMENTS_DIR', 'ame_private_documents'],
        'facility_photos' => ['AME_PRIVATE_FACILITY_PHOTOS_DIR', 'ame_private_facility_photos'],
    ];
    if (!isset($directories[$type])) {
        throw new InvalidArgumentException('Unknown private storage type.');
    }
    [$environmentVariable, $defaultName] = $directories[$type];
    $configured = getenv($environmentVariable);
    if ($configured !== false && trim($configured) !== '') return $configured;
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . $defaultName;
}
