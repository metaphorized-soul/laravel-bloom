<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use PDO;
use SunnyNath\Bloom\Core\Contracts\BitStorage;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Storage\BinaryBitSet;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\ScalableLayout;

/** @internal Validated, transaction-local page set. */
final class DatabasePages implements BitStorage
{
    /** @var array<int,BinaryBitSet> */
    private array $pages = [];

    /** @var array<int,true> */
    private array $dirty = [];

    private readonly string $table;

    private readonly string $id;

    public function __construct(private readonly DatabaseTransaction $tx, private readonly DatabaseManifest $head)
    {
        $this->table = $tx->prefix.'pages';
        $this->id = $tx->options->key($head->name->value);
    }

    public function bitCount(): int
    {
        return $this->head->dimensions->bitCount;
    }

    private function digest(int $i, string $bytes): string
    {
        return hash('sha256', $this->id.$this->head->generation.pack('N', $i).$bytes);
    }

    /** @param list<int> $indices */
    public function load(array $indices): void
    {
        foreach (array_chunk($indices, 64) as $group) {
            $marks = implode(',', array_fill(0, count($group), '?'));
            $valid = $this->tx->engine === 'sqlite' ? "typeof(payload)='blob' AND length(payload)<=4096" : 'octet_length(payload)<=4096';
            $stmt = $this->tx->sql("SELECT page_no,CASE WHEN $valid THEN payload ELSE NULL END AS data_bytes, {$this->tx->textColumn('checksum', 64)} FROM {$this->table} WHERE filter_id=? AND page_no IN ($marks)", [$this->id, ...$group]);
            $pending = array_fill_keys($group, true);
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (! is_int($row['page_no']) && ! is_string($row['page_no'])) {
                    throw new CorruptFilter('Invalid page index.');
                }
                $i = (int) $row['page_no'];
                $data = $row['data_bytes'];
                if (is_resource($data)) {
                    $data = stream_get_contents($data, 4097);
                }
                if (! isset($pending[$i]) || (string) $i !== (string) $row['page_no'] || ! is_string($data) || strlen($data) !== $this->head->size($i) || $row['checksum'] !== $this->digest($i, $data)) {
                    throw new CorruptFilter('Invalid database page.');
                }
                if ($i === 0 && $this->head->dimensions instanceof CountingLayout && CountingLayout::revision($data) !== $this->head->revision) {
                    throw new CorruptFilter('Counting revision mismatch.');
                }
                $bits = min(32768, $this->bitCount() - 32768 * $i);
                if (ord($data[-1]) & ((1 << ((8 - $bits % 8) % 8)) - 1)) {
                    throw new CorruptFilter('Invalid database padding.');
                }
                $this->pages[$i] = BinaryBitSet::fromBytes($bits, $data);
                unset($pending[$i]);
            }
            if ($pending) {
                throw new CorruptFilter('Missing database page.');
            }
        }
    }

    public function occupiedBitCount(): int
    {
        $total = 0;
        foreach ($this->pages as $page) {
            $total += $page->occupiedBitCount();
        }

        return $total;
    }

    /** @param list<int> $ids
     * @return array<int,string> */
    public function read(array $ids): array
    {
        $this->load($ids);
        $data = [];
        foreach ($ids as $id) {
            $data[$id] = $this->pages[$id]->bytes();
            unset($this->pages[$id]);
        }

        return $data;
    }

    /** @param array<int,string> $data */
    public function replace(array $data): void
    {
        foreach (array_chunk($data, self::WRITE_LIMIT, true) as $group) {
            $this->write($group, false);
        }
    }

    public function verify(): int
    {
        if ((int) $this->tx->sql("SELECT COUNT(*) FROM {$this->table} WHERE filter_id=?", [$this->id])->fetchColumn() !== $this->head->count) {
            throw new CorruptFilter('Unexpected database page count.');
        }
        if (($this->head->dimensions instanceof ScalableLayout || $this->head->dimensions instanceof CountingLayout)) {
            $this->head->dimensions->verify(function (int $i) {
                if (! isset($this->pages[$i])) {
                    $this->pages = [];
                    $this->load(range($i, min($this->head->count - 1, $i + 63)));
                }

                return $this->pages[$i]->bytes();
            });

            return 0;
        }
        $total = 0;
        for ($i = 0; $i < $this->head->count; $i += 64) {
            $this->load(range($i, min($i + 63, $this->head->count - 1)));
            $total += $this->occupiedBitCount();
            $this->pages = [];
        }

        return $total;
    }

    public function testAll(array $positions): bool
    {
        return $this->apply($positions, false);
    }

    public function setMany(array $positions): bool
    {
        return $this->apply($positions, true);
    }

    /** @param array<array-key,mixed> $positions */
    private function apply(array $positions, bool $write): bool
    {
        $changed = false;
        foreach ($positions as $p) {
            if (! is_int($p)) {
                throw new \OutOfBoundsException;
            }
            $i = intdiv($p, 32768);
            $page = $this->pages[$i] ?? throw new CorruptFilter('Unloaded page.');
            if (! $write) {
                if (! $page->test($p % 32768)) {
                    return false;
                }
            } elseif ($page->set($p % 32768)) {
                $changed = true;
                $this->dirty[$i] = true;
            }
        }

        return $write ? $changed : true;
    }

    private const WRITE_LIMIT = 12;

    public function insert(?string $payload): void
    {
        $rows = [];
        for ($i = 0; $i < $this->head->count; $i++) {
            $len = $this->head->size($i);
            $rows[$i] = $payload === null ? str_repeat("\0", $len) : substr($payload, $i * 4096, $len);
            if (count($rows) === self::WRITE_LIMIT || $i + 1 === $this->head->count) {
                $this->write($rows, true);
                $rows = [];
            }
        }
    }

    /** @param non-empty-array<int,string> $rows */
    private function write(array $rows, bool $new): void
    {
        $n = count($rows);
        if ($new) {
            $sql = "INSERT INTO {$this->table} (filter_id,page_no,checksum,payload) VALUES ".implode(',', array_fill(0, $n, '(?,?,?,?)'));
        } else {
            $cases = str_repeat(' WHEN ? THEN ?', $n);
            $in = implode(',', array_fill(0, $n, '?'));
            $sql = "UPDATE {$this->table} SET checksum=CASE page_no{$cases} ELSE checksum END, payload=CASE page_no{$cases} ELSE payload END WHERE filter_id=? AND page_no IN ($in)";
        }
        $stmt = $this->tx->pdoStatement($sql);
        $p = 1;
        foreach ($rows as $i => $data) {
            if ($new) {
                $stmt->bindValue($p++, $this->id);
            }
            $stmt->bindValue($p++, $i, PDO::PARAM_INT);
            $stmt->bindValue($p++, $this->digest($i, $data));
            if ($new) {
                $stmt->bindValue($p++, $data, PDO::PARAM_LOB);
            }
        }
        if (! $new) {
            foreach ($rows as $i => $data) {
                $stmt->bindValue($p++, $i, PDO::PARAM_INT);
                $stmt->bindValue($p++, $data, PDO::PARAM_LOB);
            }
            $stmt->bindValue($p++, $this->id);
            foreach ($rows as $i => $_) {
                $stmt->bindValue($p++, $i, PDO::PARAM_INT);
            }
        }
        if (! $stmt->execute() || $stmt->rowCount() !== $n) {
            throw new StorageFailure('Page write failed.');
        }
    }

    public function flush(): void
    {
        foreach (array_chunk(array_keys($this->dirty), self::WRITE_LIMIT) as $indices) {
            $rows = [];
            foreach ($indices as $i) {
                $rows[$i] = $this->pages[$i]->bytes();
            }
            $this->write($rows, false);
        }
    }
}
