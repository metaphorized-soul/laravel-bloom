<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Core\Exceptions;

final class IndeterminateMutation extends StorageFailure
{
    public function __construct(public readonly string $operation, ?\Throwable $cause = null, public readonly string $reason = 'unknown')
    {
        parent::__construct('Outcome uncertain. Reconcile the original operation on the authoritative generation.', 0, $cause);
    }
}
