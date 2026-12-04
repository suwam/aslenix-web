<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/email-queue.php';

try {
    $mode = $argv[1] ?? 'work';
    if (!in_array($mode, ['setup', 'work', 'status'], true)) {
        throw new RuntimeException('Unknown email worker operation.');
    }
    $config = json_decode(file_get_contents(dirname(__DIR__) . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
    if ($config['database'] !== 'aslenixt_aslenix' || !aslenix_mail_address($config['admin_email'])) {
        throw new RuntimeException('The existing Aslenix MySQL and admin email configuration could not be verified.');
    }
    $db = mysql_connection($config);
    if ($mode === 'setup') {
        if ((int) $db->query('SELECT COUNT(*) FROM aslenix_admin_account WHERE id = 1')->fetchColumn() !== 1) {
            throw new RuntimeException('Install the Nest Nepal admin login first.');
        }
        $db->exec("CREATE TABLE IF NOT EXISTS aslenix_mail_jobs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(20) CHARACTER SET ascii NOT NULL,
            lead_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin,
            credential_version BIGINT UNSIGNED,
            created_at BIGINT UNSIGNED NOT NULL,
            available_at BIGINT UNSIGNED NOT NULL,
            attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            state VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'pending',
            UNIQUE KEY (lead_id), KEY (state, available_at), KEY (kind, credential_version, created_at)
        ) ENGINE=InnoDB");
        $db->exec('CREATE TABLE IF NOT EXISTS aslenix_admin_reset_tokens (
            token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            credential_version BIGINT UNSIGNED NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            KEY (expires_at)
        ) ENGINE=InnoDB');
        echo "Aslenix email queue is ready.\n";
        exit(0);
    }
    if ($mode === 'status') {
        $counts = $db->query('SELECT kind, state, COUNT(*) AS count FROM aslenix_mail_jobs GROUP BY kind, state')->fetchAll();
        echo json_encode(['local_mail' => aslenix_mail_available(), 'jobs' => $counts], JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }

    if (!aslenix_mail_available()) throw new RuntimeException('PHP mail is unavailable for the Aslenix email worker.');
    $summary = process_aslenix_mail($db, $config, 10);
    if (array_sum($summary) > 0) {
        echo 'Aslenix email queue ', json_encode($summary, JSON_THROW_ON_ERROR), PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Aslenix email worker failed: ' . ($error instanceof PDOException || $error instanceof JsonException
        ? get_class($error) : $error->getMessage()) . PHP_EOL);
    exit(1);
}
