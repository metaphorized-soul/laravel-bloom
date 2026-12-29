<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Enums\Capability;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\BloomException;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\InvalidFilterName;
use SunnyNath\Bloom\Core\Exceptions\MembershipUnknown;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final class FoundationTest extends TestCase
{
    public function test_standalone_autoload(): void
    {

        self::assertTrue(interface_exists(Filter::class));
        self::assertTrue(interface_exists(FilterStore::class));
    }

    public function test_options(): void
    {
        $defaults = new FilterOptions;
        self::assertSame(100000, $defaults->capacity);
        self::assertSame(0.001, $defaults->errorRate);
        $options = new FilterOptions(['capacity' => 1, 'error_rate' => 0.99]);
        self::assertSame(1, $options->capacity);
        self::assertSame(0.99, $options->errorRate);
    }

    /** @return iterable<array{array<array-key,mixed>}> */
    public static function invalidOptions(): iterable
    {
        foreach ([0, -1, 1.0, '1', true, null, [], PHP_INT_MAX + 1] as $v) {
            yield [['capacity' => $v]];
        }
        foreach ([0.0, -0.1, 1.0, 1.1, NAN, INF, -INF, '0.1', false, null, [], 1] as $v) {
            yield [['error_rate' => $v]];
        }
        yield [['errorRate' => 0.2]];
        yield [[1]];
    }

    /** @param array<array-key,mixed> $options */
    #[DataProvider('invalidOptions')]
    public function test_invalid_options(array $options): void
    {
        $this->expectException(InvalidConfiguration::class);
        new FilterOptions($options);
    }

    /** @return iterable<array{mixed}> */
    public static function unsafeNames(): iterable
    {
        foreach (['', str_repeat('x', 65), '.', '..', '../x', 'a\\b', 'a/b', 'C:x', "a\0b", "a\n", ' a', 'a ', '_a', '-a', 'é', 1, true, null, []] as $v) {
            yield [$v];
        }
    }

    #[DataProvider('unsafeNames')]
    public function test_invalid_names(mixed $value): void
    {
        $this->expectException(InvalidFilterName::class);
        new FilterName($value);
    }

    public function test_metadata(): void
    {
        $value = 'A_1-'.str_repeat('a', 60);
        $name = new FilterName($value);
        self::assertSame($value, $name->value);
        self::assertSame('0', (new FilterName('0'))->value);
        $options = new FilterOptions;
        $info = new FilterInfo($name, $options, Capability::Clear);
        self::assertSame($name, $info->name);
        self::assertSame($options, $info->options);
        self::assertTrue($info->supports(Capability::Clear));
        self::assertFalse($info->supports(Capability::Remove));
        foreach ([$name, $options, $info] as $object) {
            self::assertTrue((new \ReflectionClass($object))->isReadOnly());
        }
    }

    public function test_capability_lists(): void
    {
        $name = new FilterName('demo');
        $options = new FilterOptions;
        self::assertSame([], (new FilterInfo($name, $options))->capabilities);
        $info = new FilterInfo($name, $options, Capability::Delete, Capability::Clear, Capability::Delete);
        self::assertSame([Capability::Delete, Capability::Clear], $info->capabilities);
    }

    public function test_membership(): void
    {
        self::assertFalse(Membership::DefinitelyAbsent->mightContain());
        self::assertTrue(Membership::PossiblyPresent->mightContain());
        $this->expectException(MembershipUnknown::class);
        Membership::Unknown->mightContain();
    }

    public function test_storage_failure_preserves_cause(): void
    {
        $cause = new \RuntimeException('sensitive');
        try {
            throw new StorageFailure('Read failed', previous: $cause);
        } catch (BloomException $failure) {
            self::assertSame($cause, $failure->getPrevious());
            self::assertSame('Read failed', $failure->getMessage());
        }
    }
}
