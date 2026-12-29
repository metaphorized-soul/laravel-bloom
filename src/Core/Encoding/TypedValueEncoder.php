<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Encoding;

use InvalidArgumentException;
use SunnyNath\Bloom\Core\Contracts\ValueEncoder;

final class TypedValueEncoder implements ValueEncoder
{
    public function id(): string
    {
        return 'typed-v1';
    }

    public function encode(mixed $value): string
    {
        if (is_int($value)) {
            $tag = 'i';
            $value = (string) $value;
        } elseif (is_string($value)) {
            $tag = 's';
        } else {
            throw new InvalidArgumentException('typed-v1 accepts only strings and integers.');
        }
        $length = strlen($value);
        if ($length > min(0xFFFFFFFF, PHP_INT_MAX - 5)) {
            throw new InvalidArgumentException('Payload exceeds the typed-v1 frame limit.');
        }

        return $tag.pack('N', $length).$value;
    }
}
