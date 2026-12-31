<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Contracts;

use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions\MembershipUnknown;
use SunnyNath\Bloom\Core\ValueObjects\FilterInfo;

/** @see docs/reference/extensions.md#membership-guarantees for ordered, non-atomic batch guarantees. */
interface Filter
{
    public function add(mixed $value): Insertion;

    public function check(mixed $value): Membership;

    /** @throws MembershipUnknown if check would return Unknown */
    public function mightContain(mixed $value): bool;

    /** @param iterable<mixed> $values
     * @return list<Insertion>
     */
    public function addMany(iterable $values): array;

    /** @param iterable<mixed> $values
     * @return list<Membership>
     */
    public function checkMany(iterable $values): array;

    /** @param iterable<mixed> $values
     * @return list<bool>
     *
     * @throws MembershipUnknown if any result is unknown
     */
    public function mightContainMany(iterable $values): array;

    public function info(): FilterInfo;
}
