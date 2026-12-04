<?php
declare(strict_types=1);

require_once __DIR__ . '/policy.php';

function sql_identifier(string $name): string
{
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name)) {
        throw new InvalidArgumentException('Invalid database identifier.');
    }
    return chr(96) . $name . chr(96);
}

function sql_columns(array $names): string
{
    return implode(', ', array_map('sql_identifier', $names));
}

function mysql_connection(array $config): PDO
{
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $config['database'])) {
        throw new InvalidArgumentException('Enter the full cPanel database name.');
    }
    $port = (int) ($config['port'] ?? 0);
    $address = $port > 0 ? 'host=127.0.0.1;port=' . $port : 'host=localhost';
    $pdo = new PDO(
        'mysql:' . $address . ';dbname=' . $config['database'] . ';charset=utf8mb4',
        $config['user'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 8]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    return $pdo;
}

function kind(array $column): string
{
    return match ($column['type']) {
        'uuid' => 'uuid',
        'boolean' => 'bool',
        'smallint', 'integer', 'bigint' => 'int',
        'numeric', 'decimal', 'double precision', 'real' => 'number',
        'timestamp with time zone', 'timestamp without time zone' => 'timestamp',
        'date' => 'date',
        'json', 'jsonb', 'ARRAY' => 'json',
        'enum' => 'enum',
        'text', 'character varying', 'character' => 'string',
        default => throw new InvalidArgumentException('Unsupported source column type: ' . $column['type']),
    };
}

function mysql_type(array $column, bool $indexed): string
{
    return match (kind($column)) {
        'uuid' => 'CHAR(36) CHARACTER SET ascii COLLATE ascii_bin',
        'bool' => 'TINYINT(1)',
        'int' => match ($column['type']) { 'smallint' => 'SMALLINT', 'integer' => 'INT', default => 'BIGINT' },
        'number' => numeric_type($column),
        'timestamp' => 'DATETIME(6)',
        'date' => 'DATE',
        'json' => 'JSON',
        'enum' => 'VARCHAR(64)',
        default => $indexed ? 'VARCHAR(191)' : 'LONGTEXT',
    };
}

function numeric_type(array $column): string
{
    if (in_array($column['type'], ['double precision', 'real'], true)) {
        return 'DOUBLE';
    }
    $precision = $column['precision'] ?? 38;
    $scale = $column['scale'] ?? 12;
    if ($precision < 1 || $precision > 65 || $scale < 0 || $scale > min(30, $precision)) {
        throw new InvalidArgumentException('Unsupported numeric precision.');
    }
    return "DECIMAL($precision,$scale)";
}

function is_identity(array $column): bool
{
    return $column['identity'] || str_starts_with((string) $column['default'], 'nextval(');
}

function utc_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
}

function random_uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
    $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
    $hex = bin2hex($bytes);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
        . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
}

function default_value(array $column)
{
    $value = $column['default'];
    if ($value === null || is_identity($column)) {
        return null;
    }
    if (preg_match('/^(?:[a-z_]+\.)?(?:gen_random_uuid|uuid_generate_v4)\(\)$/D', $value)) {
        return random_uuid();
    }
    if (
        $value === 'now()' || strtoupper($value) === 'CURRENT_TIMESTAMP' ||
        preg_match("/^timezone\('utc'(?:::text)?, now\(\)\)$/iD", $value)
    ) {
        return utc_now();
    }
    if (strtoupper($value) === 'CURRENT_DATE') {
        return gmdate('Y-m-d');
    }
    if (preg_match("/^encode\((?:extensions\.)?gen_random_bytes\(16\), 'hex'(?:::text)?\)$/D", $value)) {
        return bin2hex(random_bytes(16));
    }
    if (preg_match('/^ARRAY\[\]::/i', $value)) {
        return [];
    }
    if (preg_match("/^'((?:''|[^'])*)'(?:::.*)?$/sD", $value, $match)) {
        $literal = str_replace("''", "'", $match[1]);
        if ($column['type'] === 'ARRAY') {
            return $literal === '{}' ? [] : str_getcsv(substr($literal, 1, -1), ',', '"', '\\');
        }
        if (kind($column) === 'json') {
            return json_decode($literal, false, 512, JSON_THROW_ON_ERROR);
        }
        return $literal;
    }
    if (preg_match('/^(true|false|null)(?:::.*)?$/iD', $value, $match)) {
        return match (strtolower($match[1])) { 'true' => true, 'false' => false, default => null };
    }
    if (preg_match('/^([-+]?\d+(?:\.\d+)?)(?:::.*)?$/D', $value, $match)) {
        return $match[1];
    }
    throw new InvalidArgumentException('Unsupported default for ' . $column['name'] . '.');
}

function db_value(array $column, $value)
{
    if ($value === null) {
        if (!$column['nullable']) {
            throw new InvalidArgumentException($column['name'] . ' is required.');
        }
        return null;
    }
    $invalid = $column['name'] . ' has an invalid value.';
    switch (kind($column)) {
        case 'bool':
            return match ($value) {
                true, 1, '1', 'true' => 1,
                false, 0, '0', 'false' => 0,
                default => throw new InvalidArgumentException($invalid),
            };
        case 'int':
            $number = filter_var($value, FILTER_VALIDATE_INT);
            if ($number === false) throw new InvalidArgumentException($invalid);
            return $number;
        case 'number':
            if (!is_numeric($value) || !is_finite((float) $value)) throw new InvalidArgumentException($invalid);
            return (string) $value;
        case 'json':
            if ($column['type'] === 'ARRAY' && !is_array($value)) throw new InvalidArgumentException($invalid);
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        case 'timestamp':
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}(?::?\d{2})?)?$/D', $value)) {
                throw new InvalidArgumentException($invalid);
            }
            $utc = new DateTimeZone('UTC');
            return (new DateTimeImmutable($value, $utc))->setTimezone($utc)->format('Y-m-d H:i:s.u');
        case 'date':
            if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match)
                || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
                throw new InvalidArgumentException($invalid);
            }
            return $value;
        case 'uuid':
            if (!is_string($value) || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value)) {
                throw new InvalidArgumentException($invalid);
            }
            return strtolower($value);
        case 'enum':
            if (!in_array($value, $column['enum_values'], true)) throw new InvalidArgumentException($invalid);
            return $value;
        default:
            if (!is_string($value)) throw new InvalidArgumentException($invalid);
            return $value;
    }
}

function wire_value(array $column, $value)
{
    if ($value === null) return null;
    return match (kind($column)) {
        'bool' => (bool) $value,
        'int' => (int) $value,
        'number' => (float) $value,
        'json' => json_decode($value, false, 512, JSON_THROW_ON_ERROR),
        'timestamp' => str_replace(' ', 'T', $value) . 'Z',
        default => $value,
    };
}

function atomic_private_file(string $path, string $contents): void
{
    $temp = tempnam(dirname($path), '.aslenix-');
    if ($temp === false) throw new RuntimeException('Cannot create a private configuration file.');
    try {
        if (!chmod($temp, 0600) || file_put_contents($temp, $contents) === false || !rename($temp, $path)) {
            throw new RuntimeException('Cannot save the private configuration file.');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

function sql_run(PDO $db, string $sql, array $values = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute(array_values($values));
    return $statement;
}

function insert_record(PDO $db, string $table, array $row): void
{
    $parameters = implode(', ', array_fill(0, count($row), '?'));
    sql_run($db, 'INSERT INTO ' . sql_identifier($table) . ' (' . sql_columns(array_keys($row)) .
        ') VALUES (' . $parameters . ')', $row);
}
