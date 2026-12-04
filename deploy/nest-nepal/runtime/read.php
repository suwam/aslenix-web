<?php
declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/access.php';

function column_list(string $fields, array $allowed): array
{
    if ($fields === '*') return $allowed;
    $names = explode(',', $fields);
    if (!$names || array_diff($names, $allowed)) throw new ApiError(400, 'Unknown or unavailable selected column.');
    return array_values(array_unique($names));
}

function select_plan(string $table, array $schema, array $allowed, string $select, bool $admin): array
{
    $base = [];
    $relations = [];
    $select = preg_replace('/\s+/', '', $select);
    $fields = preg_split('/,(?![^(]*\))/', $select);
    foreach ($fields as $expression) {
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\(([A-Za-z0-9_,*]+)\)$/D', $expression, $match)) {
            $relation = EMBEDDED_RELATIONS[$table][$match[1]] ?? null;
            if (!$admin || !$relation) throw new ApiError(400, 'This relation is unavailable.');
            $relations[$match[1]] = [$relation, column_list($match[2], array_keys($schema[$match[1]]['columns']))];
        } else {
            $base = array_merge($base, column_list($expression, $allowed));
        }
    }
    return [array_values(array_unique($base)), $relations];
}

function where_sql(array $columns, array $allowed, array $parameters, array $conditions = []): array
{
    $values = [];
    $numberOfFilters = 0;
    $compare = ['eq'=>'=', 'gt'=>'>', 'gte'=>'>=', 'lt'=>'<', 'lte'=>'<=', 'neq'=>'<>'];
    foreach ($parameters as $field => $filter) {
        if (in_array($field, ['resource','select','order','limit','offset','on_conflict'], true)) continue;
        if (!is_string($filter) || !in_array($field, $allowed, true)) throw new ApiError(400, 'Unknown or unavailable filter column.');
        $identifier = sql_identifier($field);
        if ($filter === 'not.is.null' || $filter === 'is.null') {
            $conditions[] = $identifier . ($filter === 'is.null' ? ' IS NULL' : ' IS NOT NULL');
        } else {
            [$operator, $value] = array_pad(explode('.', $filter, 2), 2, null);
            if ($value === null || !isset($compare[$operator])) throw new ApiError(400, 'Unsupported filter.');
            $conditions[] = $identifier . ' ' . $compare[$operator] . ' ?';
            $values[] = db_value($columns[$field], $value);
        }
        ++$numberOfFilters;
    }
    return [$conditions ? ' WHERE ' . implode(' AND ', $conditions) : '', $values, $numberOfFilters];
}

function read_order(array $allowed, string $request): string
{
    if ($request === '') return '';
    $order = [];
    foreach (explode(',', $request) as $clause) {
        [$column, $direction, $nulls] = array_pad(explode('.', $clause), 3, null);
        if (!in_array($column, $allowed, true) || !in_array($direction, [null,'asc','desc'], true)
            || !in_array($nulls, [null,'nullsfirst','nullslast'], true)) {
            throw new ApiError(400, 'Unsupported sort order.');
        }
        $field = sql_identifier($column);
        $first = $nulls === 'nullsfirst' || ($nulls === null && $direction === 'desc');
        $order[] = $field . ' IS NULL ' . ($first ? 'DESC' : 'ASC');
        $order[] = $field . ($direction === 'desc' ? ' DESC' : ' ASC');
    }
    return ' ORDER BY ' . implode(', ', $order);
}

function mapped_row(array $row, array $fields, array $metadata): array
{
    $result = [];
    foreach ($fields as $field) $result[$field] = wire_value($metadata[$field], $row[$field]);
    return $result;
}

function map_rows(PDO $db, array $schema, string $table, array $rows, array $fields, array $relations): array
{
    $result = [];
    foreach ($rows as $row) $result[] = mapped_row($row, $fields, $schema[$table]['columns']);
    foreach ($relations as $target => [$description, $selected]) {
        [$local, $remote, $multiple] = $description;
        $keys = array_values(array_unique(array_filter(array_column($rows, $local), static fn($key) => $key !== null)));
        $groups = [];
        if ($keys) {
            $remoteFields = array_values(array_unique(array_merge($selected, [$remote])));
            $records = sql_run($db, 'SELECT ' . sql_columns($remoteFields) . ' FROM ' . sql_identifier($target)
                . ' WHERE ' . sql_identifier($remote) . ' IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys);
            foreach ($records as $record) {
                $groups[$record[$remote]][] = mapped_row($record, $selected, $schema[$target]['columns']);
            }
        }
        foreach ($rows as $i => $row) {
            $group = $groups[$row[$local]] ?? [];
            $result[$i][$target] = $multiple ? $group : ($group[0] ?? null);
        }
    }
    return $result;
}

function content_range(int $offset, int $returned, int $count): void
{
    $range = $returned > 0 ? $offset . '-' . ($offset + $returned - 1) : '*';
    header('Content-Range: ' . $range . '/' . $count);
}

function read_table(PDO $db, array $schema, string $table, bool $admin, array $parameters, string $prefer): array
{
    $columns = $schema[$table]['columns'];
    $allowed = $admin ? array_keys($columns) : array_values(array_intersect(PUBLIC_COLUMNS[$table], array_keys($columns)));
    $conditions = [];
    if (!$admin) {
        if (in_array($table, ['announcements','brands','services','team_members','testimonials'], true)) $conditions[] = 'active = 1';
        if ($table === 'blogs') $conditions[] = 'published = 1';
        if ($table === 'announcements' && isset($columns['starts_at'], $columns['ends_at'])) {
            $conditions[] = '(starts_at IS NULL OR starts_at <= UTC_TIMESTAMP())';
            $conditions[] = '(ends_at IS NULL OR ends_at >= UTC_TIMESTAMP())';
        }
    }
    [$fields, $relations] = select_plan($table, $schema, $allowed, $parameters['select'] ?? '*', $admin);
    $readFields = $fields;
    foreach ($relations as [$description]) $readFields[] = $description[0];
    [$where, $values] = where_sql($columns, $allowed, $parameters, $conditions);
    $order = read_order($allowed, $parameters['order'] ?? '');
    $limit = min(1000, max(0, (int) ($parameters['limit'] ?? 1000)));
    $offset = max(0, (int) ($parameters['offset'] ?? 0));
    $source = ' FROM ' . sql_identifier($table) . $where;
    $sql = 'SELECT ' . sql_columns(array_values(array_unique($readFields))) . $source
        . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
    $rows = sql_run($db, $sql, $values)->fetchAll();
    if (str_contains($prefer, 'count=exact')) {
        $count = (int) sql_run($db, 'SELECT COUNT(*)' . $source, $values)->fetchColumn();
        content_range($offset, count($rows), $count);
    }
    return map_rows($db, $schema, $table, $rows, $fields, $relations);
}

function portfolio(PDO $db, array $schema): array
{
    $config = $db->query('SELECT featured_project_ids FROM homepage_content WHERE id = 1')->fetchColumn();
    $ids = $config ? json_decode($config, true) : [];
    $ids = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    $fields = array_values(array_intersect(PORTFOLIO_COLUMNS, array_keys($schema['projects']['columns'])));
    $where = ' WHERE featured = 1';
    if ($ids) $where .= ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    $sql = 'SELECT ' . sql_columns($fields) . ' FROM projects' . $where . ' ORDER BY display_order, created_at DESC LIMIT 1000';
    $rows = sql_run($db, $sql, $ids)->fetchAll();
    return map_rows($db, $schema, 'projects', $rows, $fields, []);
}
