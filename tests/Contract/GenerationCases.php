<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Tests\Contract;

use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\FilterStore;
use SunnyNath\Bloom\Core\Contracts\RebuildFilter;
use SunnyNath\Bloom\Core\Exceptions\StaleFilterHandle;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;

final class GenerationCases
{
    public static function run(FilterStore $store, FilterStore $foreign): void
    {
        if (! $store instanceof ConditionalLifecycle || ! $store instanceof RebuildFilter || ! $foreign instanceof ConditionalLifecycle) {
            throw new \LogicException;
        }
        $name = new FilterName('generationCases');
        $other = $store->create(new FilterName('isolated'));
        $other->add('untouched');
        $store->create($name);
        foreach ([true, false] as $clear) {
            foreach (['clear', 'recreate', 'rebuild'] as $winner) {
                $loser = $store->open($name);
                $first = $store->open($name);
                $loser->info();
                // The winner runs exactly in the old command's validation-to-mutation gap.
                $first->add('same generation');
                if ($winner === 'clear') {
                    $store->clearIfCurrent($first);
                    if ($store->open($name)->mightContain('same generation')) {
                        throw new \LogicException;
                    }
                } elseif ($winner === 'recreate') {
                    $store->deleteIfCurrent($first);
                    self::stale($store, $loser, $clear);
                    $store->create($name);
                } else {
                    $store->rebuild($name, []);
                }
                $live = $store->open($name);
                $live->add('retained');
                $info = $live->info();
                self::stale($store, $loser, $clear);
                self::stale($store, $loser, $clear);
                self::stale($foreign, $live, $clear);
                if ($live->info() != $info || ! $live->mightContain('retained') || ! $other->mightContain('untouched')) {
                    throw new \LogicException('Replacement or unrelated filter changed');
                }
            }
        }
        $store->deleteIfCurrent($store->open($name));
        $store->deleteIfCurrent($other);
    }

    private static function stale(ConditionalLifecycle $store, Filter $filter, bool $clear): void
    {
        try {
            if ($clear) {
                $store->clearIfCurrent($filter);
            } else {
                $store->deleteIfCurrent($filter);
            }
        } catch (StaleFilterHandle) {
            return;
        }
        throw new \LogicException('Stale or foreign operation succeeded');
    }
}
