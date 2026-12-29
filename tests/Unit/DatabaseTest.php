<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Exceptions\UnsupportedStorageFormat;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Drivers\Database\DatabaseStoreOptions;

final class DatabaseTest extends TestCase
{
    private PDO $db;

    private DatabaseStore $s;

    private FilterName $n;

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        DatabaseSchema::install($this->db);
        $this->s = new DatabaseStore($this->db);
        $this->n = new FilterName('Users');
    }

    /** @param class-string<\Throwable> $type */
    private function rejects(string $type, callable $action): void
    {
        try {
            $action();
        } catch (\Throwable $e) {
            self::assertInstanceOf($type, $e);

            return;
        }
        self::fail('Expected '.$type);
    }

    public function test_limits_installation_and_transactions(): void
    {
        foreach ([['tablePrefix' => 'foo;--'], ['tablePrefix' => 'a.b'], ['namespace' => ''], ['transactionAttempts' => 9], ['batchSize' => '4'], ['maxFilterBytes' => PHP_INT_MAX], ['maxFilters' => false]] as $args) {
            $this->rejects(InvalidConfiguration::class, fn () => new DatabaseStoreOptions(...$args));
        }
        $wrong = new class('sqlite::memory:') extends PDO
        {
            public function getAttribute(int $attribute): mixed
            {
                return 'odbc';
            }
        };
        $this->rejects(InvalidConfiguration::class, fn () => new DatabaseStore($wrong));
        $this->rejects(StorageFailure::class, fn () => DatabaseSchema::install($this->db));
        $limited = new DatabaseStore($this->db, new DatabaseStoreOptions(maxFilterBytes: 1));
        $this->rejects(InvalidConfiguration::class, fn () => $limited->create($this->n));
        $this->s->create($this->n);
        $opts = new DatabaseStoreOptions(tablePrefix: 'second_');
        $other = new DatabaseStore($this->db, $opts);
        $this->rejects(StorageFailure::class, fn () => $other->names());
        DatabaseSchema::install($this->db, $opts);
        self::assertFalse($other->exists($this->n));
        $this->db->beginTransaction();
        $this->db->exec('UPDATE bloom_guard SET token=777');
        $this->rejects(StorageFailure::class, fn () => $this->s->clear($this->n));
        $this->rejects(StorageFailure::class, fn () => DatabaseSchema::install($this->db));
        self::assertSame(777, ($this->db->query('SELECT token FROM bloom_guard') ?: throw new \RuntimeException)->fetchColumn());
        self::assertTrue($this->db->rollBack());
        $this->db->exec("UPDATE bloom_guard SET version_tag='bad'");
        $this->rejects(UnsupportedStorageFormat::class, fn () => $this->s->exists($this->n));
        self::assertFalse($this->db->inTransaction());
    }

    public function test_partial_schema_and_historical_replay_limit(): void
    {
        $this->db->exec('CREATE TABLE partial_pages (id INTEGER)');
        $options = new DatabaseStoreOptions(tablePrefix: 'partial_');
        $this->rejects(StorageFailure::class, fn () => DatabaseSchema::install($this->db, $options));
        $this->rejects(UnsupportedStorageFormat::class, fn () => (new DatabaseStore($this->db, $options))->names());

        $filter = $this->s->create($this->n, new FilterOptions(['capacity' => 10]));
        $this->db->exec('CREATE TEMP TABLE saved AS SELECT * FROM bloom_pages');
        $filter->add('later');
        self::assertTrue($filter->mightContain('later'));
        $this->db->exec('DELETE FROM bloom_pages; INSERT INTO bloom_pages SELECT * FROM saved');
        $this->s->verify($this->n);
        // A valid earlier page from the same generation still has a matching digest.
        self::assertFalse($filter->mightContain('later'));
    }

    public function test_damaged_metadata(): void
    {
        $f = $this->s->create($this->n);
        $body = ($this->db->query('SELECT descriptor FROM bloom_filters') ?: throw new \RuntimeException)->fetchColumn();
        if (! is_string($body)) {
            self::fail();
        }
        foreach (['wrong', 'other', 'Other', 'wrong', 'bad', '0', bin2hex(pack('E', 1.0)), '0', '65', '999'] as $i => $value) {
            $parts = explode('|', $body);
            $parts[$i] = $value;
            $bad = implode('|', $parts);
            $this->db->prepare('UPDATE bloom_filters SET descriptor=?,checksum=?')->execute([$bad, hash('sha256', $bad)]);
            $this->rejects($i === 0 ? UnsupportedStorageFormat::class : CorruptFilter::class, fn () => $f->check(1));
        }
        $this->db->exec("UPDATE bloom_filters SET checksum='bad'");
        $this->rejects(CorruptFilter::class, fn () => $this->s->getOrCreate($this->n));
    }

    public function test_damaged_pages_and_early_negative(): void
    {
        $f = $this->s->create($this->n);
        $indices = (new IndexedHashGenerator)->indexes((new TypedValueEncoder)->encode(0), $f->statistics()->dimensions);
        $index = intdiv($indices[1], 32768);
        self::assertNotSame($index, intdiv($indices[0], 32768));
        $this->db->prepare('UPDATE bloom_pages SET payload=zeroblob(10) WHERE page_no=?')->execute([$index]);
        foreach ([fn () => $f->check(0), fn () => $f->add(0), fn () => $this->s->verify($this->n), fn () => $f->statistics()] as $action) {
            $this->rejects(CorruptFilter::class, $action);
        }
    }

    public function test_page_substitution_and_cardinality(): void
    {
        foreach (['UPDATE bloom_pages SET (payload,checksum)=(SELECT payload,checksum FROM bloom_pages WHERE page_no=1) WHERE page_no=0', 'DELETE FROM bloom_pages WHERE page_no=0', 'UPDATE bloom_pages SET page_no=9000 WHERE page_no=1', 'UPDATE bloom_pages SET payload=randomblob(4096) WHERE page_no=0', 'UPDATE bloom_pages SET checksum=(SELECT checksum FROM bloom_pages WHERE page_no=1) WHERE page_no=0', 'INSERT INTO bloom_pages SELECT filter_id,999,payload,checksum FROM bloom_pages WHERE page_no=0'] as $sql) {
            $this->setUp();
            $this->s->create($this->n)->add(9);
            $this->db->exec($sql);
            $this->rejects(CorruptFilter::class, fn () => $this->s->verify($this->n));
        }
    }

    public function test_final_padding_and_generation(): void
    {
        $f = $this->s->create($this->n, new FilterOptions(['capacity' => 1]));
        $body = ($this->db->query('SELECT descriptor FROM bloom_filters') ?: throw new \RuntimeException)->fetchColumn();
        if (! is_string($body)) {
            self::fail();
        }
        $id = $this->s->options->key($this->n->value);
        $bad = "\0\1";
        $digest = hash('sha256', $id.explode('|', $body)[3].pack('N', 0).$bad);
        $stmt = $this->db->prepare('UPDATE bloom_pages SET payload=?,checksum=?');
        $stmt->bindValue(1, $bad, PDO::PARAM_LOB);
        $stmt->bindValue(2, $digest);
        $stmt->execute();
        $this->rejects(CorruptFilter::class, fn () => $f->check(7));
        $parts = explode('|', $body);
        $parts[3] = str_repeat('0', 32);
        $next = implode('|', $parts);
        $this->db->prepare('UPDATE bloom_filters SET descriptor=?,checksum=?')->execute([$next, hash('sha256', $next)]);
        $this->rejects(CorruptFilter::class, fn () => $this->s->verify($this->n));
    }
}
