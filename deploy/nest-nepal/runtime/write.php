<?php
declare(strict_types=1);

require_once __DIR__ . '/read.php';
require_once __DIR__ . '/email-queue.php';

function body_rows(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 1048577);
    if (strlen($raw) > 1048576) throw new ApiError(413, 'The submitted data is too large.');
    $decoded = json_decode($raw, false, 128, JSON_THROW_ON_ERROR);
    $records = is_array($decoded) ? $decoded : [$decoded];
    if (!$records || count($records) > 1000) throw new ApiError(400, 'Invalid number of submitted records.');
    foreach ($records as $record) {
        if (!is_object($record)) throw new ApiError(400, 'Each submitted record must be an object.');
    }
    return array_map('get_object_vars', $records);
}

function text_field(array $row, string $field, int $maximum, bool $required = false): ?string
{
    $value = $row[$field] ?? null;
    if ($value === null && !$required) return null;
    if (!is_string($value) || ($required && trim($value) === '')) throw new ApiError(400, 'Enter a valid ' . $field . '.');
    $value = trim($value);
    if (preg_match_all('/./us', $value) > $maximum) throw new ApiError(400, ucfirst($field) . ' is too long.');
    return $value;
}

function public_record(string $table, array $row): array
{
    if ($table === 'leads') {
        $email = text_field($row, 'email', 254, true);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError(400, 'Enter a valid email address.');
        return [
            'name' => text_field($row, 'name', 120, true), 'email' => $email,
            'phone' => text_field($row, 'phone', 40), 'message' => text_field($row, 'message', 5000, true),
            'is_read' => false, 'status' => 'new', 'source' => 'website',
        ];
    }
    if ($table === 'testimonials') {
        $email = text_field($row, 'email', 254);
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError(400, 'Enter a valid email address.');
        $rating = filter_var($row['rating'] ?? 5, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        if ($rating === false) throw new ApiError(400, 'Select a rating from 1 to 5.');
        return [
            'name' => text_field($row, 'name', 120, true), 'email' => $email ?: null,
            'role' => text_field($row, 'role', 150), 'quote' => text_field($row, 'quote', 5000, true),
            'rating' => $rating, 'active' => false,
        ];
    }
    $severity = $row['severity'] ?? 'error';
    if (!in_array($severity, ['error','warning','info'], true)) throw new ApiError(400, 'Invalid log severity.');
    $duration = $row['load_time_ms'] ?? null;
    if ($duration !== null && filter_var($duration, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
        throw new ApiError(400, 'Invalid load time.');
    }
    return [
        'page_path' => text_field($row, 'page_path', 500),
        'message' => text_field($row, 'message', 500, true),
        'stack' => text_field($row, 'stack', 2000), 'severity' => $severity,
        'user_agent' => text_field($row, 'user_agent', 1000), 'load_time_ms' => $duration,
    ];
}

function normalized_fields(array $columns, array $values): array
{
    $fields = [];
    foreach ($values as $field => $value) {
        if (!isset($columns[$field])) throw new ApiError(400, 'Unknown column ' . $field . '.');
        $fields[$field] = db_value($columns[$field], $value);
    }
    return $fields;
}

function select_by_key(PDO $db, string $table, array $primary, array $row): array
{
    $where = [];
    $values = [];
    foreach ($primary as $field) {
        $where[] = sql_identifier($field) . ' = ?';
        $values[] = $row[$field];
    }
    return sql_run($db, 'SELECT * FROM ' . sql_identifier($table) . ' WHERE ' . implode(' AND ', $where), $values)->fetch() ?: [];
}

function insert_with_defaults(PDO $db, array $schema, string $table, array $values, bool $upsert = false): array
{
    $columns = $schema[$table]['columns'];
    $record = normalized_fields($columns, $values);
    foreach ($columns as $field => $column) {
        if (array_key_exists($field, $record) || is_identity($column)) continue;
        $record[$field] = db_value($column, default_value($column));
    }
    if ($upsert) {
        $changed = $values;
        unset($changed['id']);
        if (isset($columns['updated_at'])) $changed['updated_at'] = utc_now();
        $updates = normalized_fields($columns, $changed);
        $set = array_map(static fn($name) => sql_identifier($name) . ' = ?', array_keys($updates));
        if (!$set) $set[] = 'id = id';
        $sql = 'INSERT INTO ' . sql_identifier($table) . ' (' . sql_columns(array_keys($record))
            . ') VALUES (' . implode(',', array_fill(0, count($record), '?')) . ') ON DUPLICATE KEY UPDATE ' . implode(',', $set);
        sql_run($db, $sql, array_merge(array_values($record), array_values($updates)));
    } else {
        insert_record($db, $table, $record);
    }
    foreach ($schema[$table]['primary'] as $field) {
        if (!array_key_exists($field, $record)) $record[$field] = $db->lastInsertId();
    }
    return $record;
}

function patch_fields(string $table, array $columns, array $primary, array $parameters): array
{
    $records = body_rows();
    if (count($records) !== 1) throw new ApiError(400, 'Submit one record to edit.');
    $row = $records[0];

    // The admin forms can send back the row they read, including its key and display-only relations.
    if (array_intersect($primary, array_keys($row))) {
        foreach ($primary as $field) {
            $filter = $parameters[$field] ?? '';
            if (!str_starts_with($filter, 'eq.')) {
                throw new ApiError(400, 'Select one record by its key.');
            }
            if (array_key_exists($field, $row)
                && db_value($columns[$field], $row[$field]) !== db_value($columns[$field], substr($filter, 3))) {
                throw new ApiError(400, 'The record key cannot be changed.');
            }
            unset($row[$field]);
        }
        $readOnlyRelations = array_diff_key(EMBEDDED_RELATIONS[$table] ?? [], $columns);
        $row = array_diff_key($row, $readOnlyRelations);
    }

    if (!$row) throw new ApiError(400, 'The update is empty.');
    if (isset($columns['updated_at'])) $row['updated_at'] = utc_now();
    return normalized_fields($columns, $row);
}

function write_table(PDO $db, array $schema, string $table, string $method, ?array $admin, array $parameters, string $prefer): array
{
    $columns = $schema[$table]['columns'];
    $primary = $schema[$table]['primary'];
    $represent = $admin && str_contains($prefer, 'return=representation');
    [$projection, $relations] = $represent
        ? select_plan($table, $schema, array_keys($columns), $parameters['select'] ?? '*', true)
        : [[], []];
    $returned = [];
    $db->beginTransaction();
    try {
        if ($method === 'POST') {
            $records = body_rows();
            if (!$admin && count($records) !== 1) throw new ApiError(400, 'Submit one record at a time.');
            foreach ($records as $row) {
                if (!$admin) $row = public_record($table, $row);
                if ($table === 'messages') {
                    $row['sender_id'] = $admin['id'];
                    $row['sender_role'] = 'admin';
                }
                if ($table === 'activity_logs') {
                    $row['user_id'] = $admin['id'];
                    $row['user_email'] = $admin['email'];
                }
                $upsert = $admin && in_array($table, ['homepage_content','site_settings'], true)
                    && str_contains($prefer, 'resolution=merge-duplicates');
                $saved = insert_with_defaults($db, $schema, $table, $row, $upsert);
                if ($table === 'leads') {
                    insert_with_defaults($db, $schema, 'automation_logs', [
                        'workflow' => 'lead.created',
                        'payload' => ['lead_id' => $saved['id'], 'email' => $saved['email'], 'name' => $saved['name']],
                    ]);
                    if (($saved['source'] ?? null) === 'website') queue_aslenix_mail($db, 'lead', $saved['id']);
                }
                if ($table === 'messages') {
                    sql_run($db, 'UPDATE conversations SET last_message_at = ?, unread_client = unread_client + 1 WHERE id = ?',
                        [utc_now(), $saved['conversation_id']]);
                }
                if ($represent) $returned[] = select_by_key($db, $table, $primary, $saved);
            }
        } else {
            [$where, $values, $filters] = where_sql($columns, array_keys($columns), $parameters);
            if (!$filters) throw new ApiError(400, 'Select the records to change.');
            if ($represent) {
                $returned = sql_run($db, 'SELECT * FROM ' . sql_identifier($table) . $where . ' FOR UPDATE', $values)->fetchAll();
            }
            if ($method === 'DELETE') {
                sql_run($db, 'DELETE FROM ' . sql_identifier($table) . $where, $values);
            } else {
                $row = patch_fields($table, $columns, $primary, $parameters);
                $set = array_map(static fn($field) => sql_identifier($field) . ' = ?', array_keys($row));
                sql_run($db, 'UPDATE ' . sql_identifier($table) . ' SET ' . implode(', ', $set) . $where,
                    array_merge(array_values($row), $values));
                if ($represent) $returned = array_map(static fn($record) => select_by_key($db, $table, $primary, $record), $returned);
            }
        }
        $response = $represent ? map_rows($db, $schema, $table, $returned, $projection, $relations) : [];
        $db->commit();
        return $response;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
