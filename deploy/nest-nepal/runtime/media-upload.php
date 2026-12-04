<?php
declare(strict_types=1);

require_once __DIR__ . '/media.php';

function media_ready(string $private): bool
{
    foreach (['media-files', 'media-pending'] as $directory) {
        $path = $private . '/' . $directory;
        if (!is_dir($path) || is_link($path) || !is_writable($path)) return false;
    }
    return extension_loaded('fileinfo');
}

function media_pending_info(string $path)
{
    if (!is_file($path)) return null;
    $handle = @fopen($path, 'r');
    if ($handle === false) return null;
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        throw new ApiError(503, 'Could not open this media upload.');
    }
    clearstatcache(true, $path);
    if (!is_file($path)) {
        fclose($handle);
        return null;
    }
    return $handle;
}

function clean_media_uploads(PDO $db, string $private): void
{
    foreach (glob($private . '/media-pending/*.json') ?: [] as $path) {
        $id = basename($path, '.json');
        if (!preg_match('/^' . MEDIA_ID . '$/D', $id) || @filemtime($path) >= time() - MEDIA_UPLOAD_LIFETIME) continue;
        $handle = media_pending_info($path);
        if ($handle === null) continue;
        try {
            if (@filemtime($path) >= time() - MEDIA_UPLOAD_LIFETIME) continue;
            if (media_row($db, $id) === null && is_file($private . '/media-files/' . $id)) {
                if (!@unlink($private . '/media-files/' . $id)) continue;
            }
            @unlink($path);
        } finally {
            fclose($handle);
        }
    }
}

function begin_media_upload(PDO $db, string $private, array $admin): array
{
    $body = admin_request_body();
    $kind = $body['kind'] ?? '';
    if (!in_array($kind, ['image', 'video'], true)) throw new ApiError(400, 'Choose an image or a video.');
    $size = $body['size'] ?? 0;
    $limit = $kind === 'video' ? MEDIA_VIDEO_MAX_BYTES : MEDIA_IMAGE_MAX_BYTES;
    if (!is_int($size) || $size < 1 || $size > $limit) {
        $limitLabel = $kind === 'video' ? '1 GB' : '10 MB';
        throw new ApiError(413, "Choose a nonempty $kind up to $limitLabel.");
    }
    $name = $body['name'] ?? '';
    if (!is_string($name)) throw new ApiError(400, 'Invalid file name.');
    $name = trim(preg_replace('/[\x00-\x1f\x7f\/\\\\]/u', '_', $name) ?? '');
    if ($name === '' || strlen($name) > 255) throw new ApiError(400, 'Use a shorter file name for this upload.');

    clean_media_uploads($db, $private);
    $id = random_uuid();
    atomic_private_file($private . '/media-pending/' . $id . '.json', json_encode([
        'kind' => $kind, 'name' => $name, 'size' => $size, 'owner' => $admin['id'],
    ], JSON_THROW_ON_ERROR));
    return ['id' => $id, 'chunkBytes' => MEDIA_CHUNK_BYTES];
}

function write_media_chunk(string $path, int $size, string $position): int
{
    if (!preg_match('/^[0-9]{1,10}$/D', $position)) throw new ApiError(400, 'Invalid upload position.');
    if (strtolower($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/octet-stream') {
        throw new ApiError(415, 'Send this upload as binary file data.');
    }
    $bytes = file_get_contents('php://input', false, null, 0, MEDIA_CHUNK_BYTES + 1);
    if ($bytes === false || strlen($bytes) < 1) throw new ApiError(400, 'The upload chunk was empty.');
    $length = strlen($bytes);
    $offset = (int) $position;
    if ($length > MEDIA_CHUNK_BYTES || $offset + $length > $size) {
        throw new ApiError(413, 'This upload exceeds the allowed size.');
    }

    $savedMask = umask(0077);
    try {
        $file = @fopen($path, 'c+b');
    } finally {
        umask($savedMask);
    }
    if ($file === false) throw new ApiError(507, 'Nest Nepal could not store the file. Check available hosting space.');
    try {
        $current = fstat($file)['size'];
        if ($current > $offset && $offset + $length <= $current && fseek($file, $offset) === 0
            && fread($file, $length) === $bytes) {
            return $offset + $length;
        }
        if ($offset !== $current) throw new ApiError(409, 'The upload is out of sequence. Start it again.');
        if (fseek($file, $current) !== 0 || @fwrite($file, $bytes) !== $length || !fflush($file)) {
            ftruncate($file, $current);
            throw new ApiError(507, 'Nest Nepal could not store the file. Check available hosting space.');
        }
        return $offset + $length;
    } finally {
        fclose($file);
    }
}

function complete_media_upload(PDO $db, array $schema, string $id, string $path, array $info): array
{
    if (!is_file($path) || filesize($path) !== $info['size']) {
        throw new ApiError(409, 'The file upload is incomplete. Start it again.');
    }
    $type = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    $extension = array_search($type, MEDIA_TYPES, true);
    if ($extension === false || !str_starts_with($type, $info['kind'] . '/')) {
        throw new ApiError(415, $info['kind'] === 'video'
            ? 'Use an MP4, WebM, or MOV video.' : 'Use a JPEG, PNG, WebP, GIF, or AVIF image.');
    }
    if ($info['kind'] === 'image' && $extension !== 'avif') {
        $dimensions = @getimagesize($path);
        if ($dimensions === false || ($dimensions['mime'] ?? null) !== $type) {
            throw new ApiError(415, 'This image file could not be read.');
        }
    }

    $filename = $id . '.' . $extension;
    return insert_with_defaults($db, $schema, 'media_library', [
        'id' => $id,
        'file_name' => $info['name'],
        'storage_path' => 'nestnepal/' . $filename,
        'public_url' => admin_origin() . '/aslenix-api/media.php?file=' . $filename,
        'mime_type' => $type,
        'size_bytes' => $info['size'],
        'uploaded_by' => $info['owner'],
    ]);
}

function media_is_linked(PDO $db, array $schema, string $id): bool
{
    $mediaFields = [
        'announcements' => ['poster_url', 'link'],
        'blogs' => ['featured_image', 'content'],
        'brands' => ['logo_url'],
        'homepage_content' => ['hero_slides'],
        'projects' => ['cover_image', 'gallery', 'full_description'],
        'seo_meta' => ['og_image'],
        'services' => ['full_description', 'cta_link'],
        'site_settings' => ['logo_url'],
        'team_members' => ['photo_url', 'image_url', 'avatar_url'],
        'testimonials' => ['avatar_url'],
    ];
    foreach ($mediaFields as $table => $fields) {
        $fields = array_intersect($fields, array_keys($schema[$table]['columns'] ?? []));
        if (!$fields) continue;
        $conditions = array_map(static fn($field) =>
            'LOCATE(?, LOWER(CAST(' . sql_identifier($field) . ' AS CHAR))) > 0', $fields);
        $query = 'SELECT 1 FROM ' . sql_identifier($table) . ' WHERE ' . implode(' OR ', $conditions) . ' LIMIT 1';
        if (sql_run($db, $query, array_fill(0, count($conditions), $id))->fetchColumn() !== false) return true;
    }
    return false;
}

function remove_media(PDO $db, array $schema, string $private, string $id): void
{
    $row = media_row($db, $id);
    if ($row === null) return;
    $local = local_media_extension($row) !== null;
    if ($local && media_is_linked($db, $schema, $id)) {
        throw new ApiError(409, 'This file is linked from site content. Remove or replace those links first.');
    }
    sql_run($db, 'DELETE FROM media_library WHERE id = ?', [$id]);
    if ($local) {
        @unlink($private . '/media-files/' . $id);
        @unlink($private . '/media-pending/' . $id . '.json');
    }
}

function media_upload_response(PDO $db, array $schema, array $admin, string $private, string $action, string $method): void
{
    if ($method !== 'POST') throw new ApiError(405, 'This media action requires POST.');
    if (!media_ready($private)) throw new ApiError(503, 'Nest Nepal media storage is unavailable.');
    if ($action === 'start') {
        json_response(begin_media_upload($db, $private, $admin), 201);
        return;
    }
    $id = $_GET['id'] ?? '';
    if (!preg_match('/^' . MEDIA_ID . '$/D', $id)) throw new ApiError(400, 'Invalid media ID.');
    if ($action === 'delete') {
        remove_media($db, $schema, $private, $id);
        json_response(null, 204);
        return;
    }
    if (!in_array($action, ['chunk', 'finish'], true)) throw new ApiError(404, 'Unknown media action.');

    $manifest = $private . '/media-pending/' . $id . '.json';
    $lock = media_pending_info($manifest);
    try {
        if ($action === 'finish') {
            $previous = media_row($db, $id);
            if ($previous && $previous['uploaded_by'] === $admin['id'] && local_media_extension($previous) !== null) {
                if ($lock !== null) @unlink($manifest);
                json_response($previous);
                return;
            }
        }
        if ($lock === null) throw new ApiError(404, 'This upload expired. Start it again.');
        $info = json_decode(stream_get_contents($lock), true, 8, JSON_THROW_ON_ERROR);
        if ($info['owner'] !== $admin['id']) throw new ApiError(403, 'This upload belongs to another account.');
        $path = $private . '/media-files/' . $id;

        if ($action === 'chunk') {
            $offset = write_media_chunk($path, $info['size'], $_GET['offset'] ?? '');
            touch($manifest);
            json_response(['offset' => $offset]);
            return;
        }
        try {
            $row = complete_media_upload($db, $schema, $id, $path, $info);
        } catch (ApiError $error) {
            if ($error->status === 415) {
                @unlink($path);
                @unlink($manifest);
            }
            throw $error;
        }
        @unlink($manifest);
        json_response($row, 201);
    } finally {
        if ($lock !== null) fclose($lock);
    }
}
