<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/admin-auth.php';

try {
    if ($argc !== 3 || !in_array($argv[1], ['install', 'reset'], true)) {
        throw new RuntimeException('Unsupported credential setup operation.');
    }
    $config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    if ($config['database'] !== 'aslenixt_aslenix' || $config['admin_email'] !== 'info.aslenix.np@gmail.com') {
        throw new RuntimeException('The existing Aslenix MySQL configuration could not be verified.');
    }
    $db = mysql_connection($config);
    if ((int) $db->query('SELECT completed FROM aslenix_migration WHERE id = 1')->fetchColumn() !== 1) {
        throw new RuntimeException('The Aslenix MySQL import is pending.');
    }

    $input = stream_get_contents(STDIN, 1024);
    $fields = explode("\0", $input);
    if (count($fields) !== 3 || $fields[0] !== $fields[1] || $fields[2] !== '') {
        throw new RuntimeException('The two passwords must match.');
    }
    $password = $fields[0];
    $hash = new_admin_password_hash($password);
    $reset = $argv[1] === 'reset';

    if (!$reset) {
        $db->exec('CREATE TABLE IF NOT EXISTS aslenix_admin_account (
            id TINYINT UNSIGNED PRIMARY KEY,
            user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            credential_version BIGINT UNSIGNED NOT NULL DEFAULT 1
        ) ENGINE=InnoDB');
        $db->exec('CREATE TABLE IF NOT EXISTS aslenix_admin_sessions (
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            credential_version BIGINT UNSIGNED NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            KEY (expires_at)
        ) ENGINE=InnoDB');
        $db->exec('CREATE TABLE IF NOT EXISTS aslenix_admin_attempts (
            subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            window_start BIGINT UNSIGNED NOT NULL,
            attempts INT UNSIGNED NOT NULL,
            PRIMARY KEY (subject_hash, window_start), KEY (window_start)
        ) ENGINE=InnoDB');
    }
    $db->beginTransaction();
    $existing = $db->query('SELECT password_hash FROM aslenix_admin_account WHERE id = 1 FOR UPDATE')->fetchColumn();
    if ($existing === false && $reset) {
        throw new RuntimeException('Install the Nest Nepal admin login first.');
    }
    if ($existing === false) {
        sql_run($db, 'INSERT INTO aslenix_admin_account (id, user_id, password_hash) VALUES (1, ?, ?)',
            [random_uuid(), $hash]);
    } elseif ($reset) {
        sql_run($db, 'UPDATE aslenix_admin_account SET password_hash = ?, credential_version = credential_version + 1 WHERE id = 1', [$hash]);
        $db->exec('DELETE FROM aslenix_admin_sessions');
        $db->exec('DELETE FROM aslenix_admin_attempts');
    } elseif (!password_verify($password, $existing)) {
        throw new RuntimeException('Use the password you set on the first attempt, or run the installer with the reset argument to set a new one.');
    }
    $db->commit();
    echo $reset ? "Admin password set. Previous sign-ins have expired.\n" : "Nest Nepal admin account is ready.\n";
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    $message = $error instanceof PDOException || $error instanceof JsonException
        ? 'Could not update the Nest Nepal MySQL admin account.'
        : $error->getMessage();
    fwrite(STDERR, $message . "\n");
    exit(1);
}
