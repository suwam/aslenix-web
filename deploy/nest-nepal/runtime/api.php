<?php
declare(strict_types=1);

require_once __DIR__ . '/write.php';
require_once __DIR__ . '/admin-auth.php';
require_once __DIR__ . '/email-queue.php';

header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function json_response($data, int $status = 200): void
{
    http_response_code($status);
    if ($status !== 204 && $_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}

try {
    $private = dirname(__DIR__);
    $config = json_decode(file_get_contents($private . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
    $schema = json_decode(file_get_contents($private . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET','HEAD','POST','PATCH','DELETE'], true)) {
        throw new ApiError(405, 'Method is unavailable.');
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && !in_array($origin, ASLENIX_ORIGINS, true)) {
        throw new ApiError(403, 'This request must come from the Aslenix website.');
    }
    if ($method === 'GET' && ($_GET['health'] ?? '') === '1') {
        $ready = mysql_connection($config)->query('SELECT completed FROM aslenix_migration WHERE id = 1')->fetchColumn();
        if ((int) $ready !== 1) throw new ApiError(503, 'The MySQL import is pending.');
        json_response(['status' => 'ok', 'engine' => 'mysql']);
        return;
    }
    foreach ($_GET as $parameter) {
        if (!is_string($parameter)) throw new ApiError(400, 'Unsupported query parameter.');
    }
    if ($method === 'GET' && ($_GET['health'] ?? '') === 'mail') {
        $db = mysql_connection($config);
        $db->query('SELECT id FROM aslenix_mail_jobs LIMIT 0');
        $db->query('SELECT token_hash FROM aslenix_admin_reset_tokens LIMIT 0');
        json_response(['status' => 'ok', 'queue' => 'mysql',
            'instant' => aslenix_response_finisher() !== null && aslenix_mail_available()]);
        return;
    }
    if (isset($_GET['auth'])) {
        admin_auth_response(mysql_connection($config), $config, $_GET['auth'], $method);
        return;
    }
    if (isset($_GET['media'])) {
        require_once __DIR__ . '/media-upload.php';
        if ($_GET['media'] === 'ready' && $method === 'GET') {
            if (!media_ready($private)) throw new ApiError(503, 'Nest Nepal media storage is unavailable.');
            json_response([
                'status' => 'ok', 'storage' => 'local', 'chunkBytes' => MEDIA_CHUNK_BYTES,
                'videoMaxBytes' => MEDIA_VIDEO_MAX_BYTES,
            ]);
            return;
        }
        $db = mysql_connection($config);
        $admin = request_admin($db, $config);
        if (!$admin) throw new ApiError(401, 'Admin sign-in is required.', '42501');
        require_admin_write();
        media_upload_response($db, $schema, $admin, $private, $_GET['media'], $method);
        return;
    }
    $resource = $_GET['resource'] ?? '';
    if ($resource === 'rpc/aslenix_public_portfolio' && in_array($method, ['GET','HEAD','POST'], true)) {
        json_response(portfolio(mysql_connection($config), $schema));
        return;
    }
    if (!in_array($resource, ASLENIX_TABLES, true)) throw new ApiError(404, 'Data resource was not found.');
    $isRead = in_array($method, ['GET','HEAD'], true);
    $publicInsert = $method === 'POST' && in_array($resource, ['leads','testimonials','error_logs'], true);
    $db = mysql_connection($config);
    $admin = request_admin($db, $config);
    if ($admin && !$isRead) require_admin_write();
    if (!$admin && !(($isRead && isset(PUBLIC_COLUMNS[$resource])) || $publicInsert)) {
        throw new ApiError(401, 'Admin sign-in is required.', '42501');
    }
    if (!$isRead && !$publicInsert && !in_array($method, ADMIN_WRITES[$resource] ?? [], true)) {
        throw new ApiError(405, 'This change is unavailable.');
    }
    $prefer = $_SERVER['HTTP_PREFER'] ?? '';
    if ($isRead) {
        $rows = read_table($db, $schema, $resource, (bool) $admin, $_GET, $prefer);
    } else {
        $rows = write_table($db, $schema, $resource, $method, $admin, $_GET, $prefer);
        if ($resource === 'leads' && $method === 'POST') queue_aslenix_mail_after_response($db, $config);
        if (!$admin || !str_contains($prefer, 'return=representation')) {
            json_response(null, 204);
            return;
        }
    }
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/vnd.pgrst.object+json')) {
        if (count($rows) !== 1) throw new ApiError(406, 'Expected exactly one matching record.', 'PGRST116');
        json_response($rows[0], $method === 'POST' ? 201 : 200);
    } else {
        json_response($rows, $method === 'POST' ? 201 : 200);
    }
} catch (ApiError $error) {
    json_response(['code' => $error->errorCode, 'message' => $error->getMessage(), 'details' => null, 'hint' => null], $error->status);
} catch (InvalidArgumentException | JsonException $error) {
    json_response(['code' => '22023', 'message' => $error instanceof JsonException ? 'Invalid JSON data.' : $error->getMessage(),
        'details' => null, 'hint' => null], 400);
} catch (PDOException $error) {
    $duplicate = in_array($error->errorInfo[1] ?? null, [1062,1451,1452], true);
    error_log('Aslenix MySQL API SQLSTATE ' . $error->getCode());
    json_response(['code' => $duplicate ? '23505' : 'ASLENIX_DB', 'message' => $duplicate
        ? 'This change conflicts with an existing record.' : 'The database could not complete this request.',
        'details' => null, 'hint' => null], $duplicate ? 409 : 503);
} catch (Throwable $error) {
    error_log('Aslenix MySQL API ' . get_class($error));
    json_response(['code' => 'ASLENIX_API', 'message' => 'The site data service could not complete this request.',
        'details' => null, 'hint' => null], 500);
}
