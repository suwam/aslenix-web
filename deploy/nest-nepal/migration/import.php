<?php
declare(strict_types=1);

require_once __DIR__ . '/../runtime/schema.php';
require_once __DIR__ . '/../runtime/write.php';

const INCOMING_TABLES = ['leads', 'testimonials', 'automation_logs'];

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function export_document(string $path): object
{
    $contents = file_get_contents($path);
    if ($contents === false) throw new InvalidArgumentException('The Supabase export file could not be read.');
    $contents = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $contents));

    if ($contents !== '' && in_array($contents[0], ['[', '{'], true)) {
        $document = json_decode($contents, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (is_array($document)) $document = $document[0] ?? null;
        $document = $document->aslenix_export ?? $document;
        if (is_string($document)) $document = json_decode($document, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } else {
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, $contents);
        rewind($handle);
        $header = fgetcsv($handle, 0, ',', '"', '');
        $row = fgetcsv($handle, 0, ',', '"', '');
        fclose($handle);
        $column = is_array($header) ? array_search('aslenix_export', $header, true) : false;
        if ($column === false || !isset($row[$column])) throw new InvalidArgumentException('Download the result of the Aslenix export SQL as CSV.');
        $document = json_decode($row[$column], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
    if (($document->format ?? null) !== 'aslenix-mysql-v1' || !is_object($document->tables ?? null)) {
        throw new InvalidArgumentException('This file is not an Aslenix MySQL export.');
    }
    return $document;
}

function table_schema(object $document): array
{
    $schema = [];
    foreach (ASLENIX_TABLES as $name) {
        $table = $document->tables->$name ?? null;
        if (!is_object($table) || !is_array($table->columns ?? null) || !is_array($table->rows ?? null)) {
            throw new InvalidArgumentException('The export is missing ' . $name . '.');
        }
        $columns = [];
        foreach ($table->columns as $metadata) {
            $column = get_object_vars($metadata);
            sql_identifier($column['name']);
            kind($column);
            default_value($column);
            $columns[$column['name']] = $column;
        }
        $primary = $table->primary ?? [];
        $unique = $table->unique ?? [];
        if (!$primary) throw new InvalidArgumentException('The export is missing a primary key for ' . $name . '.');
        foreach (array_merge([$primary], $unique) as $index) {
            foreach ($index as $field) {
                if (!isset($columns[$field])) throw new InvalidArgumentException('An exported index has an unknown field.');
            }
        }
        $foreign = array_map('get_object_vars', $table->foreign ?? []);
        $schema[$name] = ['columns' => $columns, 'primary' => $primary, 'unique' => $unique, 'foreign' => $foreign];
    }
    foreach ($schema as $table) {
        foreach ($table['foreign'] as $relation) {
            if (!isset($schema[$relation['table']]) || count($relation['fields']) !== count($relation['reference'])) {
                throw new InvalidArgumentException('An exported foreign key has an unknown table.');
            }
            foreach ($relation['fields'] as $i => $field) {
                if (!isset($table['columns'][$field], $schema[$relation['table']]['columns'][$relation['reference'][$i]])) {
                    throw new InvalidArgumentException('An exported foreign key has an unknown field.');
                }
            }
            foreign_action($relation['on_delete']);
            foreign_action($relation['on_update']);
        }
    }
    return $schema;
}

function foreign_action(string $action): string
{
    return match ($action) {
        'a', 'r' => 'RESTRICT',
        'c' => 'CASCADE',
        'n' => 'SET NULL',
        default => throw new InvalidArgumentException('Unsupported foreign key action.'),
    };
}

function build_tables(PDO $db, array $schema): void
{
    foreach ($schema as $name => $table) {
        $indexed = array_merge($table['primary'], ...$table['unique']);
        foreach ($table['foreign'] as $relation) $indexed = array_merge($indexed, $relation['fields']);
        $definitions = [];
        foreach ($table['columns'] as $field => $column) {
            $definitions[] = sql_identifier($field) . ' ' . mysql_type($column, in_array($field, $indexed, true))
                . ($column['nullable'] ? ' NULL' : ' NOT NULL') . (is_identity($column) ? ' AUTO_INCREMENT' : '');
        }
        $definitions[] = 'PRIMARY KEY (' . sql_columns($table['primary']) . ')';
        foreach ($table['unique'] as $fields) $definitions[] = 'UNIQUE KEY (' . sql_columns($fields) . ')';
        if ($name === 'leads') $definitions[] = 'KEY leads_inbox (is_read, created_at)';
        if (in_array($name, ['site_settings','homepage_content'], true)) $definitions[] = 'CHECK (id = 1)';
        $db->exec('CREATE TABLE IF NOT EXISTS ' . sql_identifier($name) . ' (' . implode(', ', $definitions)
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }
    $checks = $db->query('SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()')
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($schema as $name => $table) {
        foreach ($table['foreign'] as $relation) {
            $constraint = 'fk_' . substr(hash('sha256', $name . json_encode($relation)), 0, 25);
            if (in_array($constraint, $checks, true)) continue;
            $db->exec('ALTER TABLE ' . sql_identifier($name) . ' ADD CONSTRAINT ' . sql_identifier($constraint)
                . ' FOREIGN KEY (' . sql_columns($relation['fields']) . ') REFERENCES ' . sql_identifier($relation['table'])
                . ' (' . sql_columns($relation['reference']) . ') ON DELETE ' . foreign_action($relation['on_delete'])
                . ' ON UPDATE ' . foreign_action($relation['on_update']));
        }
    }
}

function import_row(PDO $db, string $table, array $schema, object $source): void
{
    $row = [];
    foreach ($schema[$table]['columns'] as $name => $column) {
        if (!property_exists($source, $name)) throw new InvalidArgumentException('Export row is missing ' . $table . '.' . $name . '.');
        $row[$name] = db_value($column, $source->$name);
    }
    insert_record($db, $table, $row);
}

function verify_relationships(PDO $db, array $schema): void
{
    foreach ($schema as $name => $table) {
        foreach ($table['foreign'] as $relation) {
            $eligible = [];
            $matches = [];
            foreach ($relation['fields'] as $i => $field) {
                $child = 'c.' . sql_identifier($field);
                $eligible[] = $child . ' IS NOT NULL';
                $matches[] = 'p.' . sql_identifier($relation['reference'][$i]) . ' = ' . $child;
            }
            $orphans = $db->query('SELECT 1 FROM ' . sql_identifier($name) . ' c WHERE ' . implode(' AND ', $eligible)
                . ' AND NOT EXISTS (SELECT 1 FROM ' . sql_identifier($relation['table']) . ' p WHERE '
                . implode(' AND ', $matches) . ') LIMIT 1');
            if ($orphans->fetchColumn() !== false) throw new RuntimeException('Unmatched rows in ' . $name . '.');
        }
    }
}

function import_all(PDO $db, array $schema, object $document): void
{
    $signature = hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR));
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if ($tables && (!in_array('aslenix_migration', $tables, true) ||
        array_diff($tables, array_merge(ASLENIX_TABLES, ['aslenix_migration','aslenix_imported_ids'])))) {
        throw new RuntimeException('Select a dedicated empty MySQL database for Aslenix.');
    }
    $db->exec('CREATE TABLE IF NOT EXISTS aslenix_migration (id INT PRIMARY KEY, signature CHAR(64) NOT NULL, completed TINYINT NOT NULL) ENGINE=InnoDB');
    $previous = $db->query('SELECT signature, completed FROM aslenix_migration WHERE id = 1')->fetch();
    if ($previous && $previous['signature'] !== $signature) throw new RuntimeException('The database already has a different migration schema.');
    if ($previous && (int) $previous['completed'] === 1) {
        echo 'Initial MySQL import is already complete.', PHP_EOL;
        return;
    }
    if (!$previous) sql_run($db, 'INSERT INTO aslenix_migration (id, signature, completed) VALUES (1, ?, 0)', [$signature]);
    $db->exec('CREATE TABLE IF NOT EXISTS aslenix_imported_ids (source_table VARCHAR(32) NOT NULL, source_id VARCHAR(191) NOT NULL, PRIMARY KEY (source_table, source_id)) ENGINE=InnoDB');

    build_tables($db, $schema);
    $db->exec('SET SESSION FOREIGN_KEY_CHECKS = 0');
    $db->beginTransaction();
    try {
        foreach (ASLENIX_TABLES as $table) {
            $rows = $document->tables->$table->rows;
            foreach ($rows as $source) {
                import_row($db, $table, $schema, $source);
                if (in_array($table, INCOMING_TABLES, true)) {
                    sql_run($db, 'INSERT INTO aslenix_imported_ids VALUES (?, ?)', [$table, $source->id]);
                }
            }
            if ((int) $db->query('SELECT COUNT(*) FROM ' . sql_identifier($table))->fetchColumn() !== count($rows)) {
                throw new RuntimeException('The import row count did not match for ' . $table . '.');
            }
        }
        verify_relationships($db, $schema);
        $db->exec('UPDATE aslenix_migration SET completed = 1 WHERE id = 1');
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    } finally {
        $db->exec('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }
    echo 'Imported and verified ' . count(ASLENIX_TABLES) . ' Aslenix application tables.', PHP_EOL;
}

function merge_incoming(PDO $db, array $schema, object $document): void
{
    $count = 0;
    $db->beginTransaction();
    try {
        foreach (INCOMING_TABLES as $table) {
            foreach ($document->tables->$table->rows as $source) {
                $id = db_value($schema[$table]['columns']['id'], $source->id);
                if (sql_run($db, 'SELECT 1 FROM aslenix_imported_ids WHERE source_table = ? AND source_id = ?', [$table, $id])->fetchColumn() !== false) continue;
                if (sql_run($db, 'SELECT 1 FROM ' . sql_identifier($table) . ' WHERE id = ?', [$id])->fetchColumn() === false) {
                    import_row($db, $table, $schema, $source);
                    ++$count;
                }
                sql_run($db, 'INSERT INTO aslenix_imported_ids VALUES (?, ?)', [$table, $id]);
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
    echo "Imported $count late contact, testimonial or automation records.", PHP_EOL;
}

function verify_initial_write(PDO $db, array $schema): void
{
    $db->beginTransaction();
    try {
        $lead = insert_with_defaults($db, $schema, 'leads', [
            'name' => 'Migration verification', 'email' => 'aslenix-verification@example.com',
            'message' => 'Tested as part of the Aslenix MySQL migration.',
        ]);
        if (sql_run($db, 'SELECT 1 FROM leads WHERE id = ?', [$lead['id']])->fetchColumn() === false) {
            throw new RuntimeException('MySQL did not return the test enquiry.');
        }
    } finally {
        $db->rollBack();
    }
    echo 'Verified a MySQL enquiry write and rolled back the test record.', PHP_EOL;
}

try {
    [$program, $mode, $private, $file] = $argv;
    $document = export_document($file);
    $schema = table_schema($document);

    if ($mode === 'install') {
        [$database, $user, $password, $publishable] = explode(chr(0), stream_get_contents(STDIN));
        if ($user === '' || $password === '' || !preg_match('/^sb_publishable_[A-Za-z0-9_-]{12,}$/D', $publishable)) {
            throw new InvalidArgumentException('The database credentials or existing public browser key could not be read.');
        }
        $config = [
            'database' => $database, 'user' => $user, 'password' => $password,
            'port' => (int) ($argv[4] ?? 0),
            'supabase_url' => 'https://wqimtugzzzebwvmjpkpj.supabase.co', 'publishable_key' => $publishable,
            'admin_email' => 'info.aslenix.np@gmail.com',
        ];
    } elseif ($mode === 'merge') {
        $config = json_decode(file_get_contents($private . '/config.json'), true, 512, JSON_THROW_ON_ERROR);
        $deployedSchema = json_decode(file_get_contents($private . '/schema.json'), true, 512, JSON_THROW_ON_ERROR);
        if ($deployedSchema !== $schema) throw new RuntimeException('This export has a different schema from the installed MySQL database.');
    } else {
        throw new InvalidArgumentException('Unknown import command.');
    }

    $db = mysql_connection($config);
    $lock = 'aslenix-import-' . substr(hash('sha256', $config['database']), 0, 32);
    if ((int) sql_run($db, 'SELECT GET_LOCK(?, 5)', [$lock])->fetchColumn() !== 1) {
        throw new RuntimeException('An Aslenix database import is already running.');
    }
    try {
        if ($mode === 'install') {
            import_all($db, $schema, $document);
            verify_initial_write($db, $schema);
            atomic_private_file($private . '/schema.json', json_encode($schema, JSON_THROW_ON_ERROR));
            atomic_private_file($private . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        } else {
            merge_incoming($db, $schema, $document);
        }
    } finally {
        sql_run($db, 'SELECT RELEASE_LOCK(?)', [$lock]);
    }
} catch (Throwable $error) {
    if (isset($private) && is_dir($private)) {
        atomic_private_file($private . '/last-import-error.txt', $error->getMessage());
    }
    $message = $error instanceof PDOException
        ? 'MySQL reported error ' . $error->getCode() . '. Check the database name, assigned user and privileges.'
        : $error->getMessage();
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
