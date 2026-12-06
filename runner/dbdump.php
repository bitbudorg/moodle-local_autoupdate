<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Built-in database dump and restore in pure PHP (mysqli / pgsql extensions).
 *
 * Used when mysqldump/mysql or pg_dump/pg_restore are not installed or cannot be used.
 * The dump is plain SQL, compressed with gzip, and can also be loaded by hand with
 * "gunzip -c db.sql.gz | mysql ..." or "gunzip -c db.sql.gz | psql ...".
 *
 * Format rules that the loader relies on: every statement ends with ";" at the end of a
 * line, and string values never contain a raw line break (they are escaped), so a dump
 * can be read line by line without parsing SQL. Dumps made by mysqldump follow the same
 * rules and can be loaded with the same loader.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file is part of the standalone runner, which runs without Moodle.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

/**
 * Built-in database dump and restore.
 *
 * @package    local_autoupdate
 * @copyright  2026 bitbud <info@bitbud.org>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class local_autoupdate_dbdump {
    /** @var int Maximum size of one INSERT statement in bytes. */
    private const BATCH_BYTES = 524288;

    /** @var int Rows fetched per round trip (PostgreSQL cursor). */
    private const FETCH_ROWS = 2000;

    /** @var string First line of a dump written by this class. */
    public const HEADER = '-- local_autoupdate database dump';

    /** @var callable Logger. */
    private $log;

    /**
     * Constructor.
     *
     * @param callable $log function(string $message): void
     */
    public function __construct(callable $log) {
        $this->log = $log;
    }

    /**
     * Dump tables of a MySQL/MariaDB database.
     *
     * @param mysqli $conn
     * @param string[] $tables
     * @param string $file target file (.sql.gz)
     * @return void
     */
    public function dump_mysql(mysqli $conn, array $tables, string $file): void {
        $out = $this->open_out($file);
        $conn->set_charset('utf8mb4');
        $conn->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $conn->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $this->write($out, self::HEADER . ' (MySQL) ' . date('c') . "\n");
        $this->write($out, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n"
            . "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET TIME_ZONE='+00:00';\n");
        $rows = 0;
        foreach ($tables as $table) {
            $q = $this->mysql_ident($table);
            $res = $conn->query('SHOW CREATE TABLE ' . $q);
            $row = $res->fetch_row();
            $res->free();
            // SHOW CREATE TABLE escapes line breaks inside strings, so each statement line is structural.
            $this->write($out, "\nDROP TABLE IF EXISTS " . $q . ";\n" . $row[1] . ";\n");

            $res = $conn->query('SELECT * FROM ' . $q, MYSQLI_USE_RESULT);
            $fields = $res->fetch_fields();
            $binary = [];
            $names = [];
            foreach ($fields as $i => $f) {
                // Character set 63 = binary (BLOB, BINARY, VARBINARY): written as hex literal.
                $binary[$i] = (int) $f->charsetnr === 63;
                $names[] = $this->mysql_ident($f->name);
            }
            $prefix = 'INSERT INTO ' . $q . ' (' . implode(',', $names) . ') VALUES ';
            $batch = '';
            while ($r = $res->fetch_row()) {
                $values = [];
                foreach ($r as $i => $v) {
                    if ($v === null) {
                        $values[] = 'NULL';
                    } else if ($binary[$i]) {
                        $values[] = $v === '' ? "''" : '0x' . bin2hex($v);
                    } else {
                        $values[] = "'" . $conn->real_escape_string($v) . "'";
                    }
                }
                $tuple = '(' . implode(',', $values) . ')';
                if ($batch !== '' && strlen($batch) + strlen($tuple) > self::BATCH_BYTES) {
                    $this->write($out, $prefix . $batch . ";\n");
                    $batch = '';
                }
                $batch .= ($batch === '' ? '' : ',') . $tuple;
                $rows++;
            }
            $res->free();
            if ($batch !== '') {
                $this->write($out, $prefix . $batch . ";\n");
            }
        }
        $conn->query('COMMIT');
        $this->write($out, "\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- Dump completed\n");
        $this->close_out($out, $file);
        ($this->log)(sprintf('Built-in dump: %d tables, %d rows', count($tables), $rows));
    }

    /**
     * Dump tables (with their sequences, constraints and indexes) of a PostgreSQL schema.
     *
     * @param resource|\PgSql\Connection $conn
     * @param string $schema
     * @param string[] $tables
     * @param string $prefix table prefix (sequences with this prefix are included)
     * @param string $file target file (.sql.gz)
     * @return void
     */
    public function dump_pgsql($conn, string $schema, array $tables, string $prefix, string $file): void {
        $out = $this->open_out($file);
        $this->pg($conn, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $s = pg_escape_identifier($conn, $schema);
        $this->write($out, self::HEADER . ' (PostgreSQL) ' . date('c') . "\n");
        $this->write($out, "SET client_encoding = 'UTF8';\nSET standard_conforming_strings = on;\n"
            . 'SET search_path = ' . $s . ";\n");

        // Sequences first: column defaults refer to them.
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%';
        $res = pg_query_params(
            $conn,
            "SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
              WHERE c.relkind = 'S' AND n.nspname = $1 AND c.relname LIKE $2 ORDER BY c.relname",
            [$schema, $like]
        );
        $sequences = pg_fetch_all_columns($res, 0) ?: [];
        foreach ($sequences as $seq) {
            $p = pg_fetch_row(pg_query_params(
                $conn,
                'SELECT format_type(seqtypid, NULL), seqincrement, seqmin, seqmax, seqstart, seqcache, seqcycle
                   FROM pg_sequence WHERE seqrelid = $1::regclass',
                [$schema . '.' . $seq]
            ));
            $this->write($out, 'CREATE SEQUENCE ' . $s . '.' . pg_escape_identifier($conn, $seq)
                . ($p ? ' AS ' . $p[0] . ' INCREMENT BY ' . $p[1] . ' MINVALUE ' . $p[2] . ' MAXVALUE ' . $p[3]
                    . ' START WITH ' . $p[4] . ' CACHE ' . $p[5] . ($p[6] === 't' ? ' CYCLE' : ' NO CYCLE') : '') . ";\n");
        }

        $post = [];
        $foreign = [];
        $rows = 0;
        foreach ($tables as $table) {
            $t = $s . '.' . pg_escape_identifier($conn, $table);
            $oid = (int) pg_fetch_result(pg_query_params($conn, 'SELECT $1::regclass::oid', [$schema . '.' . $table]), 0, 0);
            $cols = pg_fetch_all(pg_query_params(
                $conn,
                'SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type, a.attnotnull,
                        pg_get_expr(d.adbin, d.adrelid) AS def
                   FROM pg_attribute a
              LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum
                  WHERE a.attrelid = $1 AND a.attnum > 0 AND NOT a.attisdropped
               ORDER BY a.attnum',
                [$oid]
            )) ?: [];
            $lines = [];
            $names = [];
            foreach ($cols as $col) {
                $names[] = pg_escape_identifier($conn, $col['attname']);
                $lines[] = '    ' . pg_escape_identifier($conn, $col['attname']) . ' ' . $col['type']
                    . ($col['def'] !== null ? ' DEFAULT ' . $col['def'] : '')
                    . ($col['attnotnull'] === 't' ? ' NOT NULL' : '');
            }
            // The column list is one line each; a default never contains a raw line break in Moodle.
            $this->write($out, "\nCREATE TABLE " . $t . " (\n" . implode(",\n", $lines) . "\n);\n");

            // Data through a cursor, so that large tables are never held in memory.
            $this->pg($conn, 'DECLARE autoupdate_cur NO SCROLL CURSOR FOR SELECT * FROM ' . $t);
            $prefixsql = 'INSERT INTO ' . $t . ' (' . implode(',', $names) . ') VALUES ';
            $batch = '';
            do {
                $res = $this->pg($conn, 'FETCH ' . self::FETCH_ROWS . ' FROM autoupdate_cur');
                $n = pg_num_rows($res);
                while ($r = pg_fetch_row($res)) {
                    $values = [];
                    foreach ($r as $v) {
                        $values[] = $v === null ? 'NULL' : $this->pg_literal($v);
                    }
                    $tuple = '(' . implode(',', $values) . ')';
                    if ($batch !== '' && strlen($batch) + strlen($tuple) > self::BATCH_BYTES) {
                        $this->write($out, $prefixsql . $batch . ";\n");
                        $batch = '';
                    }
                    $batch .= ($batch === '' ? '' : ',') . $tuple;
                    $rows++;
                }
                pg_free_result($res);
            } while ($n === self::FETCH_ROWS);
            $this->pg($conn, 'CLOSE autoupdate_cur');
            if ($batch !== '') {
                $this->write($out, $prefixsql . $batch . ";\n");
            }

            // Constraints and the indexes that do not belong to a constraint: after the data (faster load).
            // Foreign keys come last of all: they need the primary keys of the other tables.
            $res = pg_query_params(
                $conn,
                "SELECT conname, pg_get_constraintdef(oid), contype FROM pg_constraint WHERE conrelid = $1
                  ORDER BY CASE contype WHEN 'p' THEN 0 WHEN 'u' THEN 1 ELSE 2 END, conname",
                [$oid]
            );
            while ($r = pg_fetch_row($res)) {
                $sql = 'ALTER TABLE ' . $t . ' ADD CONSTRAINT ' . pg_escape_identifier($conn, $r[0]) . ' ' . $r[1] . ';';
                if ($r[2] === 'f') {
                    $foreign[] = $sql;
                } else {
                    $post[] = $sql;
                }
            }
            $res = pg_query_params(
                $conn,
                'SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i
                  WHERE i.indrelid = $1 AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid)',
                [$oid]
            );
            while ($r = pg_fetch_row($res)) {
                $post[] = $r[0] . ';';
            }
        }

        // Sequence values and ownership.
        foreach ($sequences as $seq) {
            $qs = $s . '.' . pg_escape_identifier($conn, $seq);
            $r = pg_fetch_row($this->pg($conn, 'SELECT last_value, is_called FROM ' . $qs));
            $post[] = 'SELECT pg_catalog.setval(' . $this->pg_literal($schema . '.' . $seq) . ', ' . (int) $r[0] . ', '
                . ($r[1] === 't' ? 'true' : 'false') . ');';
            $owner = pg_fetch_row(pg_query_params(
                $conn,
                "SELECT t.relname, a.attname FROM pg_depend d
                   JOIN pg_class t ON t.oid = d.refobjid
                   JOIN pg_attribute a ON a.attrelid = d.refobjid AND a.attnum = d.refobjsubid
                  WHERE d.objid = $1::regclass AND d.deptype = 'a' AND d.classid = 'pg_class'::regclass",
                [$schema . '.' . $seq]
            ));
            if ($owner && in_array($owner[0], $tables, true)) {
                $post[] = 'ALTER SEQUENCE ' . $qs . ' OWNED BY ' . $s . '.' . pg_escape_identifier($conn, $owner[0]) . '.'
                    . pg_escape_identifier($conn, $owner[1]) . ';';
            }
        }
        $this->pg($conn, 'COMMIT');
        $post = array_merge($post, $foreign);
        $this->write($out, "\n" . implode("\n", $post) . "\n-- Dump completed\n");
        $this->close_out($out, $file);
        ($this->log)(sprintf('Built-in dump: %d tables, %d sequences, %d rows', count($tables), count($sequences), $rows));
    }

    /**
     * Load a dump (written by this class or by mysqldump) statement by statement.
     * PostgreSQL loads in one transaction; MySQL cannot roll back DDL anyway.
     *
     * @param string $file .sql.gz or .sql
     * @param string $type mysql|pgsql
     * @param mysqli|resource|\PgSql\Connection $conn
     * @return int number of executed statements
     */
    public function load(string $file, string $type, $conn): int {
        $in = gzopen($file, 'rb');
        if (!$in) {
            throw new RuntimeException('Cannot read ' . $file);
        }
        if ($type === 'pgsql') {
            $this->pg($conn, 'BEGIN');
        } else {
            $conn->set_charset('utf8mb4');
        }
        $count = 0;
        $statement = '';
        try {
            while (($line = gzgets($in)) !== false) {
                if ($statement === '') {
                    $trim = ltrim($line);
                    if ($trim === '' || strncmp($trim, '--', 2) === 0) {
                        continue;
                    }
                    // Older mysqldump versions: LOCK TABLES needs a privilege that many users lack.
                    if (strncmp($line, 'LOCK TABLES ', 12) === 0 || strncmp($line, 'UNLOCK TABLES;', 14) === 0) {
                        continue;
                    }
                }
                $statement .= $line;
                if (substr(rtrim($line), -1) !== ';') {
                    continue;
                }
                $sql = rtrim(trim($statement), ';');
                $statement = '';
                if ($type === 'pgsql') {
                    $this->pg($conn, $sql);
                } else {
                    $conn->query($sql);
                }
                $count++;
            }
            if (trim($statement) !== '') {
                throw new RuntimeException('The dump ends in the middle of a statement');
            }
            if ($type === 'pgsql') {
                $this->pg($conn, 'COMMIT');
            }
        } catch (Throwable $e) {
            if ($type === 'pgsql') {
                @pg_query($conn, 'ROLLBACK');
            }
            throw new RuntimeException('Loading the dump failed after ' . $count . ' statements: ' . $e->getMessage());
        } finally {
            gzclose($in);
        }
        ($this->log)('Built-in restore: ' . $count . ' statements executed');
        return $count;
    }

    /**
     * Check a dump without loading it: readable to the end and complete.
     *
     * @param string $file
     * @return void
     */
    public static function verify(string $file): void {
        $in = gzopen($file, 'rb');
        if (!$in) {
            throw new RuntimeException('Cannot read ' . $file);
        }
        $last = '';
        while (($line = gzgets($in)) !== false) {
            if (trim($line) !== '') {
                $last = $line;
            }
        }
        $complete = gzeof($in);
        gzclose($in);
        if (!$complete || strpos($last, 'Dump completed') === false) {
            throw new RuntimeException('The database dump is damaged or incomplete');
        }
    }

    /**
     * Run a PostgreSQL statement, throw on error.
     *
     * @param resource|\PgSql\Connection $conn
     * @param string $sql
     * @return resource|\PgSql\Result
     */
    private function pg($conn, string $sql) {
        $res = @pg_query($conn, $sql);
        if (!$res) {
            throw new RuntimeException(trim((string) pg_last_error($conn)) . ' [' . substr($sql, 0, 200) . ']');
        }
        return $res;
    }

    /**
     * PostgreSQL string literal on one line (line breaks and backslashes escaped).
     *
     * @param string $value
     * @return string
     */
    private function pg_literal(string $value): string {
        if (strpbrk($value, "\\\n\r'") === false) {
            return "'" . $value . "'";
        }
        return "E'" . strtr($value, ['\\' => '\\\\', "'" => "''", "\n" => '\\n', "\r" => '\\r']) . "'";
    }

    /**
     * MySQL identifier in backticks (character 96).
     *
     * @param string $name
     * @return string
     */
    private function mysql_ident(string $name): string {
        $q = chr(96);
        return $q . str_replace($q, $q . $q, $name) . $q;
    }

    /**
     * Open the compressed output file (written to a temporary name first).
     *
     * @param string $file
     * @return resource
     */
    private function open_out(string $file) {
        $out = gzopen($file . '.part', 'wb6');
        if (!$out) {
            throw new RuntimeException('Cannot write ' . $file);
        }
        return $out;
    }

    /**
     * Write to the output file.
     *
     * @param resource $out
     * @param string $data
     * @return void
     */
    private function write($out, string $data): void {
        if (gzwrite($out, $data) === false) {
            throw new RuntimeException('Writing the database dump failed (disk full?)');
        }
    }

    /**
     * Close the output file and give it its final name.
     *
     * @param resource $out
     * @param string $file
     * @return void
     */
    private function close_out($out, string $file): void {
        if (!gzclose($out) || !rename($file . '.part', $file)) {
            throw new RuntimeException('Cannot finish ' . $file);
        }
    }
}
