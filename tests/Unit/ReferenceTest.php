<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Algorithms\FilterSizer;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;
use SunnyNath\Bloom\Core\Hashing\IndexedHashGenerator;
use SunnyNath\Bloom\Core\ValueObjects\FilterDimensions;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Tests\Diagnostics\DoubleHashIndexGenerator;

final class ReferenceTest extends TestCase
{
    private static function bytes(string $hex): string
    {
        $bytes = hex2bin($hex);
        if ($bytes === false) {
            throw new \UnexpectedValueException('Invalid fixture bytes');
        }

        return $bytes;
    }

    public function test_independent_vectors(): void
    {
        /** @var array{reduction:list<array{string,int,int}>,sizing:list<array{int,float,int,int,float}>,vectors:list<array{kind:string,value:string,encoder:string,encoded:string,profile:string,domains:list<string>,digests:list<string>,bits:int,hashes:int,start:int,step:int,positions:list<int>}>} $data */
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/portable-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        foreach ($data['reduction'] as [$hex,$m,$expected]) {
            self::assertSame($expected, IndexedHashGenerator::reduce(self::bytes($hex), $m));
        }
        foreach ($data['sizing'] as [$n,$p,$m,$k,$rate]) {
            [$bits,$hashes,$historical] = DoubleHashIndexGenerator::shape($n, $p);
            self::assertSame([$m, $k], [$bits, $hashes]);
            self::assertEqualsWithDelta($rate, $historical, $rate * 1e-12);
        }
        $encoder = new TypedValueEncoder;
        $generator = new DoubleHashIndexGenerator;
        foreach ($data['vectors'] as $v) {
            $value = $v['kind'] === 'int' ? (int) $v['value'] : self::bytes($v['value']);
            $frame = $encoder->encode($value);
            self::assertSame($v['encoder'], $encoder->id());
            self::assertSame($v['profile'], $generator::PROFILE);
            self::assertSame($v['encoded'], bin2hex($frame));
            foreach ([0, 1] as $i) {
                $domain = chr($i).$frame;
                self::assertSame($v['domains'][$i], bin2hex($domain));
                self::assertSame($v['digests'][$i], hash('xxh64', $domain));
            }
            self::assertSame($v['start'], $generator::reduce(self::bytes($v['digests'][0]), $v['bits']));
            self::assertSame($v['step'], $generator::step(self::bytes($v['digests'][1]), $v['bits']));
            self::assertSame($v['positions'], $generator->indexes($frame, $v['bits'], $v['hashes']));
        }
    }

    public function test_floyd_reference(): void
    {
        /** @var array{profile:string,policy:string,sizing:list<array{int,float,int,int,float}>,vectors:list<array{string,int,int,list<int>,list<string>}>} $data */
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/floyd-v1.json') ?: '', true, flags: JSON_THROW_ON_ERROR);
        $generator = new IndexedHashGenerator;
        self::assertSame($data['profile'], $generator::PROFILE);
        self::assertSame($data['policy'], FilterDimensions::POLICY);
        foreach ($data['sizing'] as [$n,$p,$m,$k,$rate]) {
            $d = FilterSizer::calculate(new FilterOptions(['capacity' => $n, 'error_rate' => $p]));
            self::assertSame([$m, $k], [$d->bitCount, $d->hashCount]);
            self::assertEqualsWithDelta($rate, $d->estimatedErrorRate, $rate * 1e-12);
            self::assertSame($generator->sample('x', $m, $k), $generator->indexes('x', $d));
        }
        foreach ($data['vectors'] as [$hex,$m,$k,$positions,$digests]) {
            $frame = self::bytes($hex);
            self::assertSame($positions, $generator->sample($frame, $m, $k));
            self::assertCount($k, $digests);
            foreach ($digests as $ordinal => $digest) {
                self::assertSame($digest, hash('xxh64', "\x03".pack('N', $ordinal).$frame));
            }
        }
    }
}
