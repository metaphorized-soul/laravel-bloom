<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\Database;

use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\CountingOperations;

final readonly class CountingDatabaseFilter extends DatabaseFilter implements PersistentCountingFilter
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
        return $this->tx->run($token !== null, function () use ($token, $remove, $value, $inspect) {
            $head = $this->head();
            $layout = $head->dimensions;
            if (! $layout instanceof CountingLayout) {
                throw new CorruptFilter;
            }
            $pages = new DatabasePages($this->tx, $head);
            $header = $pages->read([0])[0];
            if ($inspect) {
                return [$layout, $header, $head->generation];
            }

            return $layout->operate($header, $head->generation, $value, $token, $remove, $pages->read(...), function (array $dirty) use ($head, $pages, $layout) {
                $pages->replace($dirty);
                (new DatabaseManifest($head->name, $layout, $head->generation, CountingLayout::revision($dirty[0])))->save($this->tx, false);
            });
        });
    }
}
