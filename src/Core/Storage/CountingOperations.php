<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Storage;

use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\CorruptFilter;
use SunnyNath\Bloom\Core\Exceptions\IndeterminateMutation;
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\StorageFailure;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterStatistics;

/** @internal */
trait CountingOperations
{
    public function persistence(): array
    {
        return $this->countingSnapshot()[0];
    }

    /** @return array{array<string,int|string>,CountingFilterStatistics} */
    public function countingSnapshot(): array
    {
        [$layout,$h,$generation] = $this->snapshot();
        $stats = $layout->stats($h);
        $revision = $layout->sequence($h);

        return [['format' => CountingLayout::PROFILE, 'generation' => $generation, 'revision' => $revision, 'oldest_eligible_issue' => max(0, $revision - CountingLayout::WINDOW + 1), 'pages' => intdiv($layout->byteCount + 4095, 4096), 'image_bytes' => $layout->byteCount, 'receipt_window' => CountingLayout::WINDOW, 'integrity' => 'control checked'], $stats];
    }

    public function countingStatistics(): CountingFilterStatistics
    {
        [$layout,$h] = $this->snapshot();

        return $layout->stats($h);
    }

    public function operationId(?string $id = null): string
    {
        $id ??= bin2hex(random_bytes(16));
        if (! preg_match('/\A[0-9a-f]{32}\z/', $id)) {
            throw new InvalidConfiguration('Supply 32 lowercase hexadecimal digits.');
        }
        $meta = $this->persistence();

        return $meta['generation'].'-'.$meta['revision'].'-'.$id;
    }

    public function addOnce(mixed $value, string $operation): Insertion
    {
        $this->mutate($value, $operation, false);

        return Insertion::Changed;
    }

    public function removeKnownPresentOnce(mixed $value, string $operation): void
    {
        $this->mutate($value, $operation, true);
    }

    /** Requires independently confirmed outstanding multiplicity in this generation. */
    public function removeKnownPresent(mixed $value): void
    {
        $this->removeKnownPresentOnce($value, $this->operationId());
    }

    private function mutate(mixed $value, string $operation, bool $remove): void
    {
        try {
            $this->applyCounting($value, $operation, $remove);
        } catch (IndeterminateMutation|CorruptFilter $e) {
            throw $e;
        } catch (StorageFailure $e) {
            throw new IndeterminateMutation($operation, $e);
        }
    }

    public function add(mixed $value): Insertion
    {
        return $this->addOnce($value, $this->operationId());
    }

    public function check(mixed $value): Membership
    {
        $result = $this->applyCounting($value, null, false);
        if (! $result instanceof Membership) {
            throw new \LogicException;
        }

        return $result;
    }

    public function addMany(iterable $values): array
    {
        $this->info();
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->add($value);
        }
        $this->info();

        return $results;
    }

    public function checkMany(iterable $values): array
    {
        $this->info();
        $results = [];
        foreach ($values as $value) {
            $results[] = $this->check($value);
        }
        $this->info();

        return $results;
    }

    public function mightContainMany(iterable $values): array
    {
        return array_map(static fn (Membership $m) => $m->mightContain(), $this->checkMany($values));
    }
}
