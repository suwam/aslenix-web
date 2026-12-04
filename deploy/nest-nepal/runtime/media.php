<?php
declare(strict_types=1);

const MEDIA_TYPES = [
    'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
    'gif' => 'image/gif', 'avif' => 'image/avif',
    'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
];
const MEDIA_ID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
const MEDIA_CHUNK_BYTES = 1024 * 1024;
const MEDIA_IMAGE_MAX_BYTES = 10 * 1024 * 1024;
const MEDIA_VIDEO_MAX_BYTES = 1024 * 1024 * 1024;
const MEDIA_UPLOAD_LIFETIME = 3600;

function media_row(PDO $db, string $id): ?array
{
    $row = sql_run($db, 'SELECT id, file_name, storage_path, public_url, mime_type, size_bytes, uploaded_by, alt_text, created_at
        FROM media_library WHERE id = ?', [$id])->fetch();
    return $row ?: null;
}

function local_media_extension(array $row): ?string
{
    $prefix = 'nestnepal/' . $row['id'] . '.';
    if (!str_starts_with($row['storage_path'], $prefix)) return null;
    $extension = substr($row['storage_path'], strlen($prefix));
    return isset(MEDIA_TYPES[$extension]) ? $extension : null;
}
