<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomInfo;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomStoreOptions;

final class RedisBloomTest extends TestCase
{
    public function test_limits(): void
    {
        foreach ([['scaling' => 1], ['expansion' => 0], ['expansion' => 9], ['scaling' => false, 'expansion' => 1], ['maxCapacity' => 10000001], ['batchSize' => 513], ['maxFilters' => 129], ['prefix' => '{bad}']] as $args) {
            try {
                new RedisBloomStoreOptions(...$args);
                self::fail('Unsafe options accepted');
            } catch (InvalidConfiguration $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $o = new RedisBloomStoreOptions(scaling: false);
        self::assertSame(0, $o->growth);
        $this->expectException(InvalidConfiguration::class);
        $o->validate(new FilterOptions(['error_rate' => 1e-10]));
    }

    public function test_native_counters_and_binary64_round_trip(): void
    {
        $n = new FilterName('users');
        $cfg = new FilterOptions(['error_rate' => 0.001000000000000001]);
        $id = str_repeat('b', 32);
        $descriptor = RedisBloomInfo::descriptor($n, $cfg, 2, $id);
        $reply = [$descriptor, $id, '300000', '900000', '2', '110000'];
        $info = RedisBloomInfo::parse($n, $reply);
        self::assertEquals($cfg, $info->requested);
        self::assertSame(2, $info->subfilters);
        self::assertSame(110000, $info->items);
        $this->expectException(CorruptFilter::class);
        RedisBloomInfo::parse(new FilterName('other'), $reply);
    }
}
