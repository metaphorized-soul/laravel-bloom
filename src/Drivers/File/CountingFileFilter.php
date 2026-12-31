<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File;

use SunnyNath\Bloom\Core\Contracts\CountingSnapshot;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\Storage\CountingLayout;
use SunnyNath\Bloom\Core\Storage\CountingOperations;

final readonly class CountingFileFilter extends FileFilter implements CountingSnapshot
{
    use CountingOperations;

    public function add(mixed $value): Insertion
    {
        $this->applyCounting($value, null, false, issue: true);

        return Insertion::Changed;
    }

    public function removeKnownPresent(mixed $value): void
    {
        $this->applyCounting($value, null, true, issue: true);
    }

    /** @return array{CountingLayout,string,string} */
    private function snapshot(): array
    {
        return $this->applyCounting(null, null, false, true);
    }

    /** @return ($inspect is true ? array{CountingLayout,string,string} : Insertion|Membership) */
    private function applyCounting(mixed $value, ?string $token, bool $remove, bool $inspect = false, bool $issue = false): array|Insertion|Membership
    {
        $write = $issue || $token !== null;
        try {
            return $this->disk->locked($write, function () use (&$token, $remove, $value, $inspect, $write, $issue) {
                $head = $this->head();
                $layout = $head->dimensions;
                if (! $layout instanceof CountingLayout) {
                    throw new CorruptFilter;
                }

                return Pages::run($this->disk, $head, $write, static function (Pages $pages) use ($layout, $head, &$token, $remove, $value, $inspect, $issue) {
                    $header = $pages->read([0])[0];
                    $generation = bin2hex($head->generation);
                    if ($issue) {
                        $token = $generation.'-'.$layout->sequence($header).'-'.bin2hex(random_bytes(16));
                    }

                    return $inspect ? [$layout, $header, $generation] : $layout->operate($header, $generation, $value, $token, $remove, $pages->read(...), $pages->replace(...));
                });
            });
        } catch (StorageFailure $e) {
            if ($issue && $token !== null && ! $e instanceof CorruptFilter) {
                throw new IndeterminateMutation($token, $e);
            }

            throw $e;
        }
    }
}
