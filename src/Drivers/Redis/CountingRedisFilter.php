<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Redis;

use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\LifecycleConflict;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\CountingOperations;

final readonly class CountingRedisFilter extends RedisFilter implements PersistentCountingFilter
{
    use CountingOperations;

    /** @return array{CountingLayout,string,string} */
    private function snapshot(): array
    {
        return $this->applyCounting(null, null, false, true);
    }

    /** @return ($inspect is true ? array{CountingLayout,string,string} : Insertion|Membership) */
    private function applyCounting(mixed $value, ?string $token, bool $remove, bool $inspect = false): array|Insertion|Membership
    {
        $head = $this->original;
        $layout = $head->dimensions;
        if (! $layout instanceof CountingLayout) {
            throw new CorruptFilter;
        }
        for ($attempt = 0; ; $attempt++) {
            [$header,$rev] = $this->connection->run($this->options, 'snapshot', $head->name->value, $head->body);
            if (CountingLayout::revision($header) !== $rev) {
                throw new CorruptFilter('Counting revision mismatch.');
            }
            if ($inspect) {
                return [$layout, $header, $head->generation];
            }
            try {
                return $layout->operate($header, $head->generation, $value, $token, $remove, function (array $ids) use ($head, $rev) {
                    $pages = $this->connection->run($this->options, 'readPages', $head->name->value, $head->body, $rev, implode(',', $ids));
                    if (count($pages) !== count($ids)) {
                        throw new CorruptFilter;
                    }

                    return array_combine($ids, $pages);
                }, function (array $dirty) use ($head, $rev) {
                    $this->connection->run($this->options, 'writePages', $head->name->value, $head->body, $rev, implode(',', array_keys($dirty)), CountingLayout::revision($dirty[0]), implode('', $dirty));
                });
            } catch (LifecycleConflict $e) {
                if ($attempt >= 31 || $e->getMessage() !== '') {
                    throw $e;
                }
                usleep(random_int(100, 2000) * ($attempt + 1));
            }
        }
    }
}
