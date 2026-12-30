<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\CountingOperations;

final readonly class CountingFileFilter extends FileFilter implements PersistentCountingFilter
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
        return $this->disk->locked($token !== null, function () use ($token, $remove, $value, $inspect) {
            $head = $this->head();
            $layout = $head->dimensions;
            if (! $layout instanceof CountingLayout) {
                throw new CorruptFilter;
            }

            return Pages::run($this->disk, $head, $token !== null, static function (Pages $pages) use ($layout, $head, $token, $remove, $value, $inspect) {
                $header = $pages->read([0])[0];
                $generation = bin2hex($head->generation);

                return $inspect ? [$layout, $header, $generation] : $layout->operate($header, $generation, $value, $token, $remove, $pages->read(...), $pages->replace(...));
            });
        });
    }
}
