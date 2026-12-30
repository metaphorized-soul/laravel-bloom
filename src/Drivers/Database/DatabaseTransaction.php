<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\FilterNotFound;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use Throwable;

/** @internal */
final class DatabaseTransaction
{
    public readonly string $prefix;

    public readonly string $engine;

    private bool $broken = false;

    private bool $counting = false;

    public function countingWrite(): void
    {
        $this->counting = true;
    }

    public function __construct(private readonly PDO $pdo, public readonly DatabaseStoreOptions $options)
    {
        $this->prefix = $options->tablePrefix;
        $this->engine = DatabaseSchema::engine($pdo);
    }

    public function textColumn(string $column, int $limit): string
    {
        // Canonical ASCII takes two storage bytes in UTF-16. PHP checks the exact value.
        $maxBytes = 2 * $limit;

        return $this->engine === 'sqlite'
            ? "CASE WHEN typeof($column)='text' AND length(CAST($column AS BLOB)) <= $maxBytes THEN $column END AS $column"
            : $column;
    }

    public function columns(): string
    {
        return implode(',', [$this->textColumn('filter_id', 64), $this->textColumn('scope_id', 64), $this->textColumn('descriptor', 1024), $this->textColumn('checksum', 64)]);
    }

    /** @internal */
    public function current(FilterName $name, ?string $generation = null): DatabaseManifest
    {
        $key = $this->options->key($name->value);
        $p = $this->prefix;
        $row = $this->sql("SELECT {$this->columns()} FROM {$p}filters WHERE filter_id=?", [$key])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            if ($this->sql("SELECT 1 FROM {$p}pages WHERE filter_id=? LIMIT 1", [$key])->fetchColumn() !== false) {
                throw new CorruptFilter('Orphan database pages.');
            }
            if ($generation !== null) {
                throw new StaleFilterHandle;
            }
            throw new FilterNotFound;
        }
        $head = DatabaseManifest::parse($this->options, $row);
        if ($name->value !== $head->name->value) {
            throw new CorruptFilter('Mismatched logical name.');
        }
        if ($generation !== null && $head->generation !== $generation) {
            throw new StaleFilterHandle;
        }

        if (($head->dimensions instanceof ScalableLayout || $head->dimensions instanceof CountingLayout)) {
            // Composite primary key uniqueness proves completeness only for integer keys.
            $integer = $this->engine === 'sqlite' ? "typeof(page_no)='integer' AND " : '';
            $limit = $head->count + 1;
            $sql = "SELECT COUNT(*) AS total, COUNT(CASE WHEN valid_page=1 THEN 1 END) AS valid_count
                FROM (SELECT CASE WHEN {$integer}page_no BETWEEN 0 AND ? THEN 1 ELSE 0 END AS valid_page
                FROM {$p}pages WHERE filter_id=? LIMIT $limit) page_keys";
            $counts = $this->sql($sql, [$head->count - 1, $key])->fetch(PDO::FETCH_NUM);
            $expected = [$head->count, (string) $head->count];
            if (! $counts || ! in_array($counts[0], $expected, true) || ! in_array($counts[1], $expected, true)) {
                throw new CorruptFilter('Incomplete scalable page set.');
            }
        }

        return $head;
    }

    public function pdoStatement(string $sql): PDOStatement
    {
        return $this->pdo->prepare($sql);
    }

    /** @param list<int|string> $args */
    public function sql(string $sql, array $args = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($args as $i => $v) {
            $stmt->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        if (! $stmt->execute()) {
            throw new StorageFailure('Statement execution failed.');
        }

        return $stmt;
    }

    private function checkTables(): void
    {
        $p = $this->prefix;
        if ($this->engine === 'sqlite' && (int) $this->sql('PRAGMA read_uncommitted')->fetchColumn() !== 0) {
            throw new StorageFailure('SQLite requires read_uncommitted=OFF.');
        }
        if ($this->engine === 'mysql') {
            $count = $this->sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN (?,?,?) AND engine='InnoDB'", [$p.'guard', $p.'filters', $p.'pages'])->fetchColumn();
            if ((int) $count !== 3) {
                throw new StorageFailure('All Bloom tables require InnoDB.');
            }
        }
    }

    private function lock(bool $write): void
    {
        $p = $this->prefix;
        if ($write) {
            if ($this->sql("UPDATE {$p}guard SET token=1-token WHERE id=1 AND token IN (0,1)")->rowCount() !== 1) {
                throw new CorruptFilter('Invalid guard token.');
            }
        }
        $suffix = $write ? '' : match ($this->engine) {
            'mysql' => ' LOCK IN SHARE MODE','pgsql' => ' FOR SHARE',default => ''
        };
        $version = $this->sql("SELECT {$this->textColumn('version_tag', 32)} FROM {$p}guard WHERE id=1 AND token IN (0,1)$suffix")->fetchColumn();
        if ($version !== DatabaseStore::FORMAT) {
            throw new UnsupportedStorageFormat('Missing or unsupported database schema.');
        }

    }

    private function rollbackActive(): void
    {
        if (! $this->pdo->rollBack() || $this->pdo->inTransaction()) {
            throw new StorageFailure('Rollback failed.');
        }
    }

    /** @template T
     * @param Closure():T $operation
     * @return T */
    public function run(bool $write, Closure $operation): mixed
    {
        if ($this->broken) {
            throw new StorageFailure('Discard the failed database connection.');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                DatabaseSchema::engine($this->pdo);
            } catch (StorageFailure $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->broken = true;
                throw new StorageFailure('Cannot establish connection state.', 0, $e);
            }
            $this->counting = false;
            $begun = $beginAttempted = $committing = false;
            try {
                $this->checkTables();
                // The idle connection belongs exclusively to this operation until cleanup.
                $beginAttempted = true;
                if (! $this->pdo->beginTransaction()) {
                    throw new StorageFailure('Cannot start Bloom transaction.');
                }
                $begun = true;
                $this->lock($write);
                $result = $operation();
                $committing = true;
                if (! $this->pdo->commit()) {
                    throw new StorageFailure('Commit failed.');
                }

                return $result;
            } catch (Throwable $e) {
                try {
                    if ($beginAttempted && $this->pdo->inTransaction()) {
                        $this->rollbackActive();
                    }
                } catch (Throwable) {
                    $this->broken = true;
                    throw new StorageFailure('Transaction state unknown. Discard connection and reconcile.', 0, $e);
                }
                if ($committing) {
                    $this->broken = $this->counting;
                    throw new StorageFailure('Commit outcome unknown. Reconcile before retrying.', 0, $e);
                }
                if ($beginAttempted && ! $begun && ! $e instanceof PDOException && ! $e instanceof StorageFailure) {
                    throw new StorageFailure('Database operation failed.', 0, $e);
                }
                if (! $e instanceof PDOException) {
                    throw $e;
                }
                $code = $e->errorInfo[1] ?? 0;
                if (! is_int($code) && ! is_string($code)) {
                    $code = 0;
                }
                $retry = match ($this->engine) {
                    'sqlite' => in_array(((int) $code) & 255, [5, 6], true),
                    'mysql' => in_array((int) $code, [1205, 1213], true),
                    default => in_array($e->getCode(), ['40001', '40P01'], true)
                };
                if (! $retry || $attempt >= $this->options->transactionAttempts) {
                    throw new StorageFailure('Bloom database operation failed.', 0, $e);
                }
                usleep(random_int(1000, 3000) * $attempt);
            }
        }
    }
}
