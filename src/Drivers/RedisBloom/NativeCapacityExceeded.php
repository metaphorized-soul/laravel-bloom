<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\RedisBloom;

use SunnyNath\Bloom\Core\Exceptions\StorageFailure;

final class NativeCapacityExceeded extends StorageFailure {}
