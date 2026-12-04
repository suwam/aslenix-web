<?php
declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/media.php';

require_once __DIR__ . '/admin-auth.php';

header('Vary: Origin', false);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ASLENIX_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
}

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: no-store');

function serve_media(): void
{
    $method = $_SERVER['REQUEST_METHOD'];
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        return;
    }
    $filename = $_GET['file'] ?? '';
    if (!is_string($filename) || !preg_match('/^(' . MEDIA_ID . ')\.([a-z0-9]+)$/D', $filename, $match)
        || !isset(MEDIA_TYPES[$match[2]])) {
        http_response_code(404);
        return;
    }

    [, $id, $extension] = $match;
    $private = dirname(__DIR__);
    $path = $private . '/media-files/' . $id;
    if (!is_file($path) || is_link($path)) {
        http_response_code(404);
        return;
    }
    $config = json_decode(file_get_contents($private . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
    $row = media_row(mysql_connection($config), $id);
    if ($row === null || local_media_extension($row) !== $extension) {
        http_response_code(404);
        return;
    }
    $file = @fopen($path, 'rb');
    if ($file === false) {
        http_response_code(404);
        return;
    }

    try {
        $size = fstat($file)['size'];
        if ($size < 1 || $size !== (int) $row['size_bytes']) {
            http_response_code(404);
            return;
        }
        $etag = '"' . $filename . '"';
        header('ETag: ' . $etag);
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            header('Cache-Control: public, max-age=3600');
            http_response_code(304);
            return;
        }

        $start = 0;
        $end = $size - 1;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if ($range !== '' && ($_SERVER['HTTP_IF_RANGE'] ?? $etag) === $etag
            && preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $bounds)) {
            if ($bounds[1] === '') {
                $start = max(0, $size - (int) $bounds[2]);
            } else {
                $start = (int) $bounds[1];
                if ($bounds[2] !== '') $end = min($end, (int) $bounds[2]);
            }
            if ($start >= $size || $start > $end) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                return;
            }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }

        $length = $end - $start + 1;
        header('Content-Type: ' . MEDIA_TYPES[$extension]);
        header('Cache-Control: public, max-age=3600');
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $length);
        if ($method === 'HEAD') return;
        ini_set('zlib.output_compression', '0');
        while (ob_get_level() > 0 && ob_end_clean()) {}
        fseek($file, $start);
        stream_copy_to_stream($file, fopen('php://output', 'wb'), $length);
    } finally {
        fclose($file);
    }
}

try {
    serve_media();
} catch (Throwable $error) {
    error_log('Aslenix media response ' . get_class($error));
    if (!headers_sent()) http_response_code(503);
}
