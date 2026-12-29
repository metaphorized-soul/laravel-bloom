<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Encoding\TypedValueEncoder;

final class EncodingTest extends TestCase
{
    public function test_distinct_frames(): void
    {
        $encoder = new TypedValueEncoder;
        $values = [1, '1', '01', 0, '0', '', -1, '-1', ' A ', 'a', PHP_INT_MAX, PHP_INT_MIN, "\x00\xff"];
        $frames = array_map($encoder->encode(...), $values);
        self::assertSame($frames, array_unique($frames));
        self::assertSame($frames, array_map($encoder->encode(...), $values));
    }

    public function test_unsupported_types(): void
    {
        $encoder = new TypedValueEncoder;
        foreach ([null, true, false, 1.0, [], new \stdClass, STDIN, new class implements \Stringable
        {
            public function __toString(): string
            {
                return 'private';
            }
        }] as $value) {
            try {
                $encoder->encode($value);
                self::fail('Unexpected coercion');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('typed-v1 accepts only strings and integers.', $error->getMessage());
            }
        }
    }
}
