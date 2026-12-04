<?php
declare(strict_types=1);

require_once __DIR__ . '/email-queue.php';

function queue_admin_password_reset(PDO $db, array $config, array $body): void
{
    rate_limit_admin($db, 'request-password-reset', 6);
    $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
    $db->beginTransaction();
    try {
        $version = $db->query('SELECT credential_version FROM aslenix_admin_account WHERE id = 1 FOR UPDATE')->fetchColumn();
        $recent = sql_run($db, "SELECT COUNT(*) AS count, MAX(created_at) AS last_request FROM aslenix_mail_jobs
            WHERE kind = 'reset' AND credential_version = ? AND created_at >= ?", [$version, time() - 1800])->fetch();
        if ($version !== false && $email === strtolower($config['admin_email'])
            && (int) $recent['count'] < 3 && time() - (int) $recent['last_request'] >= 60) {
            queue_aslenix_mail($db, 'reset', null, (int) $version);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }

    json_response(null, 204);
    queue_aslenix_mail_after_response($db, $config);
}

function admin_reset_token(PDO $db, string $digest): ?array
{
    $row = sql_run($db, 'SELECT credential_version, expires_at FROM aslenix_admin_reset_tokens
        WHERE token_hash = ? AND expires_at > ?', [$digest, time()])->fetch();
    return $row ?: null;
}

function complete_admin_password_reset(PDO $db, array $config, array $body): void
{
    rate_limit_admin($db, 'complete-password-reset', 8);
    $token = $body['token'] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        throw new ApiError(400, 'This reset link is invalid or expired. Request a new one.');
    }

    $digest = hash('sha256', $token);
    $reset = admin_reset_token($db, $digest);
    if (!$reset) throw new ApiError(400, 'This reset link is invalid or expired. Request a new one.');
    $password = read_admin_password($body['newPassword'] ?? null);
    $hash = new_admin_password_hash($password ?? '');
    $db->beginTransaction();
    try {
        $version = $db->query('SELECT credential_version FROM aslenix_admin_account WHERE id = 1 FOR UPDATE')->fetchColumn();
        $reset = admin_reset_token($db, $digest);
        if (!$reset || $version === false || (int) $reset['credential_version'] !== (int) $version) {
            throw new ApiError(400, 'This reset link is invalid or expired. Request a new one.');
        }
        sql_run($db, 'UPDATE aslenix_admin_account SET password_hash = ?, credential_version = credential_version + 1 WHERE id = 1', [$hash]);
        $db->exec('DELETE FROM aslenix_admin_reset_tokens');
        $db->exec('DELETE FROM aslenix_admin_sessions');
        queue_aslenix_mail($db, 'password_changed');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }

    write_admin_cookie('');
    json_response(null, 204);
    queue_aslenix_mail_after_response($db, $config);
}
