<?php
/**
 * Local database bootstrap template.
 * Copy to config/db.php and provide DB_* values in the local PHP/Apache
 * environment. config/db.php is ignored by Git.
 */
declare(strict_types=1);

require_once __DIR__ . '/config.php';

$socket = (string)getenv('DB_SOCKET');
if (($socket === '' && DB_HOST === '') || DB_NAME === '' || DB_USER === '') {
    http_response_code(503);
    throw new RuntimeException('Database environment configuration is incomplete.');
}

try {
    $endpoint = $socket === '' ? 'host=' . DB_HOST . ';port=' . DB_PORT : 'unix_socket=' . $socket;
    $pdo = new PDO(
        'mysql:' . $endpoint . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection failed; details withheld.');
    http_response_code(503);
    throw new RuntimeException('Database connection failed. Check local configuration.');
}
