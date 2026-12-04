<?php
declare(strict_types=1);

const ASLENIX_MAIL_FROM = 'admin@aslenix.tech';
const ASLENIX_HR_EMAIL = 'hr@aslenix.tech';
const ASLENIX_RESET_SECONDS = 20 * 60;

function aslenix_mail_address($value): bool
{
    return is_string($value) && strlen($value) <= 254 && !preg_match('/[\x00-\x20\x7f]/', $value)
        && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
}

function aslenix_mail_available(): bool
{
    if (!function_exists('mail')) return false;
    $command = trim((string) ini_get('sendmail_path'));
    $path = preg_split('/\s+/', $command, 2)[0] ?? '';
    return $path !== '' && is_executable($path);
}

function send_aslenix_mail(string $to, string $subject, string $text, ?string $replyTo = null): bool
{
    if (!aslenix_mail_available() || !aslenix_mail_address($to)) return false;
    $headers = [
        'From' => 'Aslenix Tech and Solution <' . ASLENIX_MAIL_FROM . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'quoted-printable',
    ];
    if (aslenix_mail_address($replyTo)) $headers['Reply-To'] = $replyTo;
    $lines = str_replace(["\r\n", "\r"], "\n", $text);
    $body = quoted_printable_encode(str_replace("\n", "\r\n", $lines));
    return @mail($to, $subject, $body, $headers, '-f' . ASLENIX_MAIL_FROM);
}

function queue_aslenix_mail(PDO $db, string $kind, ?string $leadId = null, ?int $version = null): void
{
    $now = time();
    sql_run($db, 'INSERT INTO aslenix_mail_jobs (kind, lead_id, credential_version, created_at, available_at)
        VALUES (?, ?, ?, ?, ?)', [$kind, $leadId, $version, $now, $now]);
}

function send_lead_email(PDO $db, string $id): string
{
    $lead = sql_run($db, 'SELECT name, email, phone, message FROM leads WHERE id = ?', [$id])->fetch();
    if (!$lead) return 'expired';

    $body = "A new enquiry was submitted on aslenix.tech.\n\n"
        . "Name: " . $lead['name'] . "\n"
        . "Email: " . $lead['email'] . "\n"
        . "Phone: " . ($lead['phone'] ?: 'None provided') . "\n\n"
        . "Message:\n" . $lead['message'] . "\n\n"
        . "View in Leads: https://aslenix.tech/admin/leads\n";
    return send_aslenix_mail(ASLENIX_HR_EMAIL, 'New Aslenix website enquiry', $body, $lead['email'])
        ? 'accepted' : 'retry';
}

function send_reset_email(PDO $db, string $email, array $job): string
{
    if ((int) $job['created_at'] <= time() - ASLENIX_RESET_SECONDS) return 'expired';

    $token = bin2hex(random_bytes(32));
    $digest = hash('sha256', $token);
    $version = (int) $job['credential_version'];
    $record = sql_run($db, 'INSERT INTO aslenix_admin_reset_tokens (token_hash, credential_version, expires_at)
        SELECT ?, credential_version, ? FROM aslenix_admin_account WHERE id = 1 AND credential_version = ?',
        [$digest, time() + ASLENIX_RESET_SECONDS, $version]);
    if ($record->rowCount() !== 1) return 'expired';

    $url = 'https://aslenix.tech/admin/reset-password#token=' . $token;
    $message = "A password reset was requested for your Aslenix admin account.\n\n"
        . "Open this link to choose a new password:\n" . $url . "\n\n"
        . "This link expires in 20 minutes and works once. If you did not make this request, you can ignore this email.";
    if (send_aslenix_mail($email, 'Reset your Aslenix admin password', $message)) return 'accepted';

    sql_run($db, 'DELETE FROM aslenix_admin_reset_tokens WHERE token_hash = ?', [$digest]);
    return 'retry';
}

function process_aslenix_mail(PDO $db, array $config, int $limit): array
{
    $summary = ['accepted' => 0, 'retry' => 0, 'expired' => 0, 'failed' => 0];
    if (!aslenix_mail_available()) return $summary;
    $lock = 'aslenix-mail-' . substr(hash('sha256', $config['database']), 0, 24);
    if ((int) sql_run($db, 'SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) return $summary;
    try {
        $jobs = sql_run($db, "SELECT * FROM aslenix_mail_jobs WHERE state = 'pending' AND available_at <= ?
            ORDER BY kind = 'reset' DESC, id ASC LIMIT " . min(15, max(1, $limit)), [time()])->fetchAll();
        foreach ($jobs as $job) {
            try {
                $result = match ($job['kind']) {
                    'lead' => send_lead_email($db, $job['lead_id']),
                    'reset' => send_reset_email($db, $config['admin_email'], $job),
                    'password_changed' => send_aslenix_mail(
                        $config['admin_email'],
                        'Your Aslenix admin password was changed',
                        "Your Aslenix admin password was reset and previous sessions were signed out.\n"
                        . "If you did not reset it, contact the Aslenix hosting administrator.\n"
                    ) ? 'accepted' : 'retry',
                    default => 'expired',
                };
            } catch (Throwable $error) {
                error_log('Aslenix mail job failed: ' . get_class($error));
                $result = 'retry';
            }

            $attempt = (int) $job['attempts'] + 1;
            if ($result === 'retry' && $attempt >= 12) $result = 'failed';
            $state = $result === 'retry' ? 'pending' : $result;
            $retryAt = time() + min(1800, 60 * (2 ** min(5, $attempt - 1)));
            sql_run($db, 'UPDATE aslenix_mail_jobs SET state = ?, attempts = ?, available_at = ? WHERE id = ?',
                [$state, $attempt, $retryAt, $job['id']]);
            ++$summary[$result];
        }

        sql_run($db, 'DELETE FROM aslenix_admin_reset_tokens WHERE expires_at <= ? LIMIT 100', [time()]);
        sql_run($db, "DELETE FROM aslenix_mail_jobs WHERE state IN ('accepted','expired') AND created_at < ? LIMIT 100",
            [time() - 30 * 86400]);
        return $summary;
    } finally {
        sql_run($db, 'SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function aslenix_response_finisher(): ?string
{
    if (function_exists('fastcgi_finish_request')) return 'fastcgi_finish_request';
    if (function_exists('litespeed_finish_request')) return 'litespeed_finish_request';
    return null;
}

function queue_aslenix_mail_after_response(PDO $db, array $config): void
{
    $finish = aslenix_response_finisher();
    if ($finish === null || !aslenix_mail_available()) return;
    register_shutdown_function(static function () use ($finish, $db, $config): void {
        try {
            $finish();
            process_aslenix_mail($db, $config, 1);
        } catch (Throwable $error) {
            error_log('Aslenix mail queue: ' . get_class($error));
        }
    });
}
