<?php

declare(strict_types=1);

function dataset(int $start, int $count, int $seed): array
{
    $values = [];
    for ($i = $start; $i < $start + $count; $i++) {
        $j = $seed * 100000000 + $i;
        $values[] = match ($i % 3) {
            0 => $j,1 => "user-$j",2 => "\0\xff".pack('N', $j)
        };
    }

    return $values;
}
