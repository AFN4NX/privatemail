<?php
declare(strict_types=1);

// Only server configuration may choose private paths and declare edge TLS.
$project = dirname(__DIR__);
$private = getenv('PRIVATEMAIL_PRIVATE_DIR');
if ($private === false || $private === '') {
    // Keep the complete installation self-contained. The application root
    // contains deny rules for storage, config, database and session files.
    // A deployment may still override this with an absolute private path.
    $private = $project;
}
// Accept POSIX paths, Windows drive paths and UNC paths. PHP on Windows
// accepts either slash style, so the value is normalized before it is used.
$isAbsolute = str_starts_with($private, '/')
    || (bool)preg_match('/^[A-Za-z]:[\\\\\/]/', $private)
    || str_starts_with($private, '\\\\');
if (!$isAbsolute || str_contains($private, "\0")) {
    throw new RuntimeException('Configure an absolute private directory.');
}
define('PM_PRIVATE', rtrim($private, '/\\'));
define('PM_STORAGE', PM_PRIVATE.DIRECTORY_SEPARATOR.'storage');
define('PM_CONFIG', PM_PRIVATE.DIRECTORY_SEPARATOR.'config');

function pmHttps(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || getenv('PRIVATEMAIL_HTTPS') === '1';
}

function pmLocalHost(): bool {
    $host = strtolower(trim((string)($_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/:\d+$/', '', $host) ?: '';
    return in_array($host, ['localhost','127.0.0.1','::1','[::1]'], true)
        || str_ends_with($host, '.test')
        || str_ends_with($host, '.localhost')
        || str_ends_with($host, '.local');
}

function pmLocal(): bool {
    // Laragon commonly serves PHP through Apache, so this must not depend on
    // PHP's built-in cli-server SAPI. The host and client address are both
    // restricted to loopback names and local development suffixes.
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
        && pmLocalHost();
}

function pmRequireTransport(): void {
    if (PHP_SAPI !== 'cli' && !pmHttps() && !pmLocal()) {
        http_response_code(403);
        exit('PrivateMail requires HTTPS.');
    }
}
