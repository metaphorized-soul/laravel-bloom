<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\StandardBloomFilter;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final class BinaryFixtureTest extends TestCase
{
    public function test_reference_snapshots(): void
    {
        /** @var array{encoder:string,profile:string,policy:string,order:string,cases:list<array{capacity:int,target:float,bits:int,hashes:int,bytes:int,rows:list<array{kind:string,value:string,encoded:string,positions:list<int>,payload:string,occupied:int,conditional:float,result:string,membership:string}>}>} $data */
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/binary-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        $encoder = new TypedValueEncoder;
        $generator = new IndexedHashGenerator;
        foreach ($data['cases'] as $case) {
            $f = StandardBloomFilter::create(new FilterName('vectors'), new FilterOptions(['capacity' => $case['capacity'], 'error_rate' => $case['target']]));
            $stats = $f->statistics();
            $d = $stats->dimensions;
            self::assertSame([$data['encoder'], $data['profile'], $data['policy'], $data['order']], [$stats->encoderId, $stats::PROFILE, $stats::POLICY, $stats::BIT_ORDER]);
            self::assertSame([$case['bits'], $case['hashes'], $case['bytes']], [$d->bitCount, $d->hashCount, $d->byteCount]);
            $inputs = [];
            foreach ($case['rows'] as $row) {
                $value = $row['kind'] === 'int' ? (int) $row['value'] : hex2bin($row['value']);
                $inputs[] = $value;
                $encoded = $encoder->encode($value);
                self::assertSame($row['encoded'], bin2hex($encoded));
                self::assertSame($row['positions'], $generator->indexes($encoded, $d));
                self::assertSame($row['result'], $f->add($value)->name);
                self::assertSame($row['membership'], $f->check($value)->name);
                self::assertSame($row['payload'], bin2hex($f->snapshot()));
                self::assertSame($row['occupied'], $f->statistics()->occupiedBitCount);
                self::assertEqualsWithDelta($row['conditional'], $f->statistics()->conditionalErrorRate, 1e-15);
            }
            self::assertSame(array_fill(0, count($inputs), true), $f->mightContainMany($inputs));
        }
    }
}
