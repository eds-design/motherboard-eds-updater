<?php
namespace EdsUpdater;

use PDO;
use RuntimeException;

final class Backup
{
    public static function database(PDO $pdo, string $destination): void
    {
        // Unsupported database objects must not disappear from a claimed complete backup.
        foreach (['SHOW TRIGGERS', 'SHOW EVENTS'] as $query) {
            if ($pdo->query($query)->fetch()) {
                throw new RuntimeException('Database triggers/events require a manual backup and update.');
            }
        }
        $routine = $pdo->query('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() LIMIT 1');
        if ($routine->fetch()) {
            throw new RuntimeException('Stored routines require a manual update.');
        }
        $tables = $pdo->query('SHOW TABLE STATUS')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tables as $table) {
            if (strtolower((string) $table['Engine']) !== 'innodb') {
                throw new RuntimeException('Automatic backup supports InnoDB tables only (no views).');
            }
        }
        $stream = fopen($destination, 'xb');
        if ($stream === false) {
            throw new RuntimeException('Cannot create database backup.');
        }
        chmod($destination, 0600);
        $write = static function (string $sql) use ($stream): void {
            if (fwrite($stream, $sql) !== strlen($sql)) {
                throw new RuntimeException('Cannot write database backup.');
            }
        };
        $sqlMode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        try {
            $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
            $write("-- EDS Updater pre-update database snapshot\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
            foreach ($tables as $table) {
                $name = self::identifier($table['Name']);
                $ddl = $pdo->query('SHOW CREATE TABLE ' . $name)->fetch(PDO::FETCH_NUM)[1];
                $write('DROP TABLE IF EXISTS ' . $name . ";\n" . $ddl . ";\n");
                $columns = $pdo->query('SHOW FULL COLUMNS FROM ' . $name)->fetchAll(PDO::FETCH_ASSOC);
                $columns = array_values(array_filter($columns, static fn(array $column): bool => !preg_match('/(?:VIRTUAL|STORED) GENERATED/i', $column['Extra'])));
                $names = implode(',', array_map(static fn(array $column): string => self::identifier($column['Field']), $columns));
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $rows = $pdo->query('SELECT ' . $names . ' FROM ' . $name);
                while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                    $values = array_map(static fn($value): string => $value === null ? 'NULL' : $pdo->quote((string) $value), $row);
                    $write('INSERT INTO ' . $name . ' (' . $names . ') VALUES (' . implode(',', $values) . ");\n");
                }
                $rows->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }
            $write("SET FOREIGN_KEY_CHECKS=1;\n-- END EDS BACKUP\n");
            if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) {
                throw new RuntimeException('Could not flush database backup.');
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote((string) $sqlMode));
            fclose($stream);
        }
    }

    private static function identifier(string $value): string
    {
        return '`' . str_replace('`', '``', $value) . '`';
    }
}
