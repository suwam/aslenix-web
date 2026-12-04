<?php
declare(strict_types=1);

const ADMIN_COOKIE = '__Host-AslenixAdmin';
const ADMIN_SESSION_SECONDS = 8 * 60 * 60;
const ADMIN_ATTEMPT_WINDOW = 5 * 60;
const ASLENIX_ORIGINS = ['https://aslenix.tech', 'https://www.aslenix.tech'];

function admin_origin(): string
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    $origin = 'https://' . strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (!in_array($https, ['on', '1'], true) || !in_array($origin, ASLENIX_ORIGINS, true)) {
        throw new ApiError(403, 'Open the Aslenix website over HTTPS.');
    }
    return $origin;
}

function require_admin_write(): void
{
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== admin_origin()
        || ($_SERVER['HTTP_X_ASLENIX_REQUEST'] ?? '') !== '1') {
        throw new ApiError(403, 'This request must come from the Aslenix website.');
    }
}

function read_admin_password($value): ?string
{
    if (!is_string($value) || $value === '' || strlen($value) > 72 || str_contains($value, "\0")) {
        return null;
    }
    return $value;
}

function new_admin_password_hash(string $password): string
{
    if (read_admin_password($password) === null || !preg_match('/^.{8,}$/usD', $password)
        || trim($password) === '') {
        throw new ApiError(400, 'Use at least 8 characters and up to 72 bytes for your new password.');
    }
    if (in_array('argon2id', password_algos(), true)) {
        return password_hash($password, PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function admin_request_body(): array
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($type !== 'application/json') {
        throw new ApiError(415, 'Send this request as JSON.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) {
        throw new ApiError(400, 'The sign-in request is too large.');
    }
    $body = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    if (!$body instanceof stdClass) {
        throw new ApiError(400, 'Invalid sign-in request.');
    }
    return (array) $body;
}

function rate_limit_admin(PDO $db, string $action, int $limit): void
{
    $ip = inet_pton($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $subject = hash('sha256', $action . ':' . ($ip === false ? '' : $ip));
    $now = time();
    $window = $now - $now % ADMIN_ATTEMPT_WINDOW;
    $db->beginTransaction();
    try {
        sql_run($db, 'INSERT INTO aslenix_admin_attempts (subject_hash, window_start, attempts) VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE attempts = attempts + 1', [$subject, $window]);
        $attempts = (int) sql_run($db, 'SELECT attempts FROM aslenix_admin_attempts
            WHERE subject_hash = ? AND window_start = ?', [$subject, $window])->fetchColumn();
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    if (random_int(1, 64) === 1) {
        sql_run($db, 'DELETE FROM aslenix_admin_attempts WHERE window_start < ? LIMIT 500', [$window]);
    }
    if ($attempts > $limit) {
        header('Retry-After: ' . ($window + ADMIN_ATTEMPT_WINDOW - $now));
        throw new ApiError(429, 'Too many attempts. Try again in a few minutes.');
    }
}

function admin_cookie_hash(): ?string
{
    $token = $_COOKIE[ADMIN_COOKIE] ?? null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
    return hash('sha256', $token);
}

function request_admin(PDO $db, array $config): ?array
{
    $digest = admin_cookie_hash();
    if ($digest === null) return null;
    admin_origin();
    $session = sql_run($db, 'SELECT a.user_id, a.credential_version FROM aslenix_admin_sessions s
        JOIN aslenix_admin_account a ON a.id = 1 AND a.credential_version = s.credential_version
        WHERE s.token_hash = ? AND s.expires_at > ?', [$digest, time()])->fetch();
    if (!$session) return null;
    return ['id' => $session['user_id'], 'email' => $config['admin_email'], 'version' => (int) $session['credential_version']];
}

function write_admin_cookie(string $token): void
{
    if (!setcookie(ADMIN_COOKIE, $token, [
        'expires' => $token === '' ? 1 : 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ])) {
        throw new RuntimeException('Could not set the admin session cookie.');
    }
}

function create_admin_session(PDO $db, int $version): string
{
    $token = bin2hex(random_bytes(32));
    $result = sql_run($db, 'INSERT INTO aslenix_admin_sessions (token_hash, credential_version, expires_at)
        SELECT ?, credential_version, ? FROM aslenix_admin_account WHERE id = 1 AND credential_version = ?',
        [hash('sha256', $token), time() + ADMIN_SESSION_SECONDS, $version]);
    if ($result->rowCount() !== 1) {
        throw new ApiError(409, 'The admin password changed. Sign in again.');
    }
    return $token;
}

function admin_auth_response(PDO $db, array $config, string $action, string $method): void
{
    admin_origin();
    if ($action === 'session' && $method === 'GET') {
        $user = request_admin($db, $config);
        unset($user['version']);
        json_response(['user' => $user]);
        return;
    }
    if ($method !== 'POST' || !in_array($action, ['login', 'logout', 'password', 'forgot-password', 'reset-password'], true)) {
        throw new ApiError(405, 'Sign-in method is unavailable.');
    }
    require_admin_write();
    if ($action === 'logout') {
        $digest = admin_cookie_hash();
        if ($digest !== null) sql_run($db, 'DELETE FROM aslenix_admin_sessions WHERE token_hash = ?', [$digest]);
        write_admin_cookie('');
        json_response(null, 204);
        return;
    }
    $body = admin_request_body();
    if ($action === 'forgot-password' || $action === 'reset-password') {
        require_once __DIR__ . '/admin-reset.php';
        if ($action === 'forgot-password') queue_admin_password_reset($db, $config, $body);
        else complete_admin_password_reset($db, $config, $body);
        return;
    }
    if ($action === 'login') {
        rate_limit_admin($db, 'login', 8);
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
        $password = read_admin_password($body['password'] ?? null);
        $account = $db->query('SELECT user_id, password_hash, credential_version FROM aslenix_admin_account WHERE id = 1')->fetch();
        if (!$account) throw new ApiError(503, 'Admin sign-in setup is pending.');
        $verified = $password !== null && password_verify($password, $account['password_hash']);
        if (!$verified || $email !== strtolower($config['admin_email'])) {
            throw new ApiError(401, 'Invalid email or password.');
        }
        sql_run($db, 'DELETE FROM aslenix_admin_sessions WHERE expires_at <= ? LIMIT 500', [time()]);
        $token = create_admin_session($db, (int) $account['credential_version']);
        $oldDigest = admin_cookie_hash();
        if ($oldDigest !== null) sql_run($db, 'DELETE FROM aslenix_admin_sessions WHERE token_hash = ?', [$oldDigest]);
        write_admin_cookie($token);
        json_response(['user' => ['id' => $account['user_id'], 'email' => $config['admin_email']]]);
        return;
    }

    $user = request_admin($db, $config);
    if (!$user) throw new ApiError(401, 'Your session expired. Sign in again.');
    rate_limit_admin($db, 'password', 8);
    $current = read_admin_password($body['currentPassword'] ?? null);
    $new = read_admin_password($body['newPassword'] ?? null);
    $hash = sql_run($db, 'SELECT password_hash FROM aslenix_admin_account WHERE id = 1 AND credential_version = ?',
        [$user['version']])->fetchColumn();
    if (!is_string($hash) || $current === null || !password_verify($current, $hash)) {
        throw new ApiError(400, 'Current password is incorrect.');
    }
    if ($new === null || $new === $current) {
        throw new ApiError(400, 'Enter a different password within the password length limits.');
    }
    $updatedHash = new_admin_password_hash($new);
    $db->beginTransaction();
    try {
        $updated = sql_run($db, 'UPDATE aslenix_admin_account SET password_hash = ?, credential_version = credential_version + 1
            WHERE id = 1 AND credential_version = ?', [$updatedHash, $user['version']]);
        if ($updated->rowCount() !== 1) throw new ApiError(409, 'The admin password changed. Sign in again.');
        $db->exec('DELETE FROM aslenix_admin_sessions');
        $token = create_admin_session($db, $user['version'] + 1);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    write_admin_cookie($token);
    json_response(null, 204);
}
