<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use PDO;
use PDOException;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;

final class DatabaseSchema
{
    /** @internal */
    public static function engine(PDO $pdo): string
    {
        $engine = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (! in_array($engine, ['mysql', 'pgsql', 'sqlite'], true) || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidConfiguration('Use SQLite, PostgreSQL or MySQL PDO with exception mode.');
        }
        if ($pdo->inTransaction() || ($engine === 'mysql' && ! $pdo->getAttribute(PDO::ATTR_AUTOCOMMIT))) {
            throw new StorageFailure('A separate idle autocommit connection is required.');
        }

        return $engine;
    }

    public static function install(PDO $pdo, DatabaseStoreOptions $options = new DatabaseStoreOptions): void
    {
        $engine = self::engine($pdo);
        $p = $options->tablePrefix;
        $blob = $engine === 'pgsql' ? 'BYTEA' : 'BLOB';
        $suffix = $engine === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin' : '';
        try {
            // Install the version row last. A partial DDL installation cannot serve traffic.
            $pdo->exec("CREATE TABLE {$p}guard (id INTEGER PRIMARY KEY, version_tag VARCHAR(32) NOT NULL, token INTEGER NOT NULL)$suffix");
            $pdo->exec("CREATE TABLE {$p}filters (filter_id VARCHAR(64) PRIMARY KEY, scope_id VARCHAR(64) NOT NULL, descriptor VARCHAR(1024) NOT NULL, checksum VARCHAR(64) NOT NULL)$suffix");
            $pdo->exec("CREATE INDEX {$p}by_scope ON {$p}filters(scope_id)");
            $pdo->exec("CREATE TABLE {$p}pages (filter_id VARCHAR(64) NOT NULL, page_no INTEGER NOT NULL, payload $blob NOT NULL, checksum VARCHAR(64) NOT NULL, PRIMARY KEY(filter_id,page_no), FOREIGN KEY(filter_id) REFERENCES {$p}filters(filter_id) ON DELETE CASCADE)$suffix");
            $stmt = $pdo->prepare("INSERT INTO {$p}guard (id,version_tag,token) VALUES (1,?,0)");
            $stmt->execute([DatabaseStore::FORMAT]);
        } catch (PDOException $e) {
            throw new StorageFailure('Schema installation failed. Check privileges and prefix ownership.', 0, $e);
        }
    }
}
