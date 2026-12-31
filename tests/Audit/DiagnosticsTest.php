<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SunnyNath\Bloom\Core\Contracts\CountingSnapshot;
use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;
use SunnyNath\Bloom\Laravel\Console\BloomCommand;

final class DiagnosticsTest extends TestCase
{
    public function test_optional_snapshot_and_external_fallback(): void
    {
        require dirname(__DIR__, 2).'/.build/consumer-12/vendor/autoload.php';
        $db = new PDO('sqlite::memory:');
        DatabaseSchema::install($db);
        $handle = (new DatabaseStore($db))->createCounting(new FilterName('report'), new CountingFilterOptions(['capacity' => 1000]));
        $details = new ReflectionMethod(BloomCommand::class, 'details');
        foreach ([PersistentCountingFilter::class, CountingSnapshot::class] as $contract) {
            $filter = $this->createMock($contract);
            $filter->method('info')->willReturn($handle->info());
            if ($filter instanceof CountingSnapshot) {
                $filter->expects(self::once())->method('countingSnapshot')->willReturn($handle->countingSnapshot());
                $filter->expects(self::never())->method('persistence');
                $filter->expects(self::never())->method('countingStatistics');
            } else {
                $filter->expects(self::once())->method('persistence')->willReturn($handle->persistence());
                $filter->expects(self::once())->method('countingStatistics')->willReturn($handle->countingStatistics());
            }
            $result = $details->invoke(null, $filter, false);
            self::assertSame(0, $result['revision']);
            self::assertSame(0, $result['occurrences']);
            self::assertSame($contract === PersistentCountingFilter::class, ($result['snapshot'] ?? null) === 'separate reads');
        }
    }
}
