<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel\Console;

use Illuminate\Console\Command;
use SunnyNath\Bloom\Core\Contracts\ConditionalLifecycle;
use SunnyNath\Bloom\Core\Contracts\CountingFilter;
use SunnyNath\Bloom\Core\Contracts\CountingSnapshot;
use SunnyNath\Bloom\Core\Contracts\Filter;
use SunnyNath\Bloom\Core\Contracts\PersistentCountingFilter;
use SunnyNath\Bloom\Core\Enums\Insertion;
use SunnyNath\Bloom\Core\Enums\Membership;
use SunnyNath\Bloom\Core\Exceptions as Errors;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseFilter;
use SunnyNath\Bloom\Drivers\File\FileFilter;
use SunnyNath\Bloom\Drivers\Memory\MemoryFilter;
use SunnyNath\Bloom\Drivers\Redis\RedisFilter;
use SunnyNath\Bloom\Drivers\RedisBloom\RedisBloomFilter;
use SunnyNath\Bloom\Laravel\BloomManager;
use SunnyNath\Bloom\Laravel\Configuration;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Throwable;

/** @internal */
final class BloomCommand extends Command
{
    public const ACTIONS = [
        'list' => 'List catalogued filter names',
        'create' => 'Create a new filter using configured defaults or explicit sizing',
        'info' => 'Read filter settings and supported statistics',
        'add' => 'Insert one value (Unchanged does not prove duplication)',
        'check' => 'Query membership (exit 3 for definitely absent)',
        'clear' => 'Replace one filter with an empty generation',
        'delete' => 'Delete one filter',
        'doctor' => 'Check a configured store without writing probes',
    ];

    public function __construct(private readonly string $action, string $description)
    {
        $named = ! in_array($action, ['list', 'doctor'], true);
        $this->signature = 'bloom:'.$action.($named ? ' {name? : Required filter name}' : '').
            ' {--driver= : Configured store name} {--json : Emit JSON without prompting}'.match ($action) {
                'add','check' => ' {value? : Literal value} {--type= : string (default) or int} {--stdin : Read up to 1 MiB verbatim instead of value}',
                'create' => ' {--capacity= : Positive integer} {--error-rate= : Probability between zero and one} {--counter-bits= : Create counting with 4, 8 or 16 bits} {--scalable} {--growth-factor=} {--tightening-ratio=} {--max-layers=} {--max-bytes=} {--max-layer-bytes=}',
                'info' => ' {--layers}',
                'clear','delete' => ' {--force : Skip confirmation}',
                default => '',
            };
        $this->description = $description;
        parent::__construct();
        $this->setHelp('Example: php artisan bloom:'.$action.($named ? ' users' : '').(in_array($action, ['add', 'check'], true) ? ' 42 --type=int' : '').' --driver=file');
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::run($input, $output);
        } catch (ExceptionInterface) {
            return $this->respond($output, $input->hasParameterOption('--json', true), 2, null, null, null, [], [], 'invalid_arguments', 'Check command arguments and options with --help.');
        }
    }

    public function handle(): int
    {
        $driver = $name = $implementation = $error = $message = null;
        $warnings = $data = [];
        $status = 0;
        $json = (bool) $this->option('json');
        try {
            /** @var BloomManager $manager */
            $manager = $this->laravel->make(BloomManager::class);
            $config = $manager->configuration();
            $target = $this->hasArgument('name') ? new FilterName($this->argument('name')) : null;
            $name = $target?->value;
            $driver = Configuration::identifier($this->parameter('driver') ?? ($target ? $config->route($target) : $config->default));
            $settings = $config->driver($driver);
            $implementation = Configuration::identifier($settings['driver'] ?? null);
            if ($implementation === 'memory') {
                $warnings[] = 'Process-local memory. Separate Artisan invocations do not share filters.';
            }
            if ($this->action === 'doctor') {
                $data = Doctor::inspect($manager, $driver, $implementation, $settings);
                if (in_array('FAIL', $data['checks'], true)) {
                    $status = 1;
                    $error = 'diagnostic_failed';
                    $message = 'Inspect failed checks.';
                }
            } else {
                $value = in_array($this->action, ['add', 'check'], true) ? $this->value() : null;
                $options = $this->action === 'create' ? $this->sizing() : [];
                if (isset($options['counter_bits']) && $implementation === 'redisbloom') {
                    throw new Errors\UnsupportedCapability;
                }
                $store = $manager->driver($driver);
                if ($this->action === 'list') {
                    $names = $store->names();
                    sort($names, SORT_STRING);
                    $data = ['names' => $names];
                } elseif ($this->action === 'create') {
                    if (isset($options['counter_bits'])) {
                        $store->createCounting($name, $options);
                    } elseif ($this->option('scalable')) {
                        $created = $store->createScalable($name, $options);
                        if (($created instanceof FileFilter || $created instanceof DatabaseFilter || $created instanceof RedisFilter) && $created->scalableStatistics()?->canExpand === false) {
                            $warnings[] = 'Only one layer fits. The active layer can still accept additions.';
                        }
                    } else {
                        $store->create($name, $options);
                    }
                    $data = ['created' => true];
                } else {
                    $filter = $store->open($name);
                    if ($this->action === 'info') {
                        $data = self::details($filter, (bool) $this->option('layers'));
                        if ($data['saturated'] ?? false) {
                            $warnings[] = 'Saturated layer. Every lookup is positive. Rebuild from authoritative values with safer settings.';
                        } elseif (($data['can_expand'] ?? null) === false) {
                            $warnings[] = $data['rollover_required'] ? 'Reservation exhausted. No new state-changing additions fit.' : 'No additional layer fits. The active layer still has capacity.';
                        }
                    } elseif ($this->action === 'check' || $this->action === 'add') {
                        $result = $this->action === 'check' ? $filter->check($value) : $filter->add($value);
                        if ($result === Membership::Unknown || $result === Insertion::Unknown) {
                            throw new Errors\StorageFailure;
                        }
                        $data = ['result' => $result->name];
                        $status = $result === Membership::DefinitelyAbsent ? 3 : 0;
                    } elseif (! $store->store() instanceof ConditionalLifecycle) {
                        throw new Errors\UnsupportedCapability;
                    } elseif (! $this->option('force') && ($json || ! $this->input->isInteractive() || ! (new QuestionHelper)->ask($this->input, $this->output, new ConfirmationQuestion("$this->action $driver/$name? [y/N] ", false, '/^y(es)?$/i')))) {
                        $status = 1;
                        $error = 'refused';
                        $message = 'Confirmation required. Use --force for automation.';
                    } else {
                        $lifecycle = $store->store();
                        if ($this->action === 'clear') {
                            $lifecycle->clearIfCurrent($filter);
                        } else {
                            $lifecycle->deleteIfCurrent($filter);
                        }
                        $data = ['completed' => true];
                    }
                }
            }
        } catch (Throwable $e) {
            [$status,$error,$message] = match (true) {
                $e instanceof Errors\InvalidFilterName => [2, 'invalid_name', 'Supply a valid filter name.'],
                $e instanceof Errors\InvalidConfiguration => [2, 'invalid_configuration', 'Check store configuration, type, value and sizing options.'],
                $e instanceof Errors\FilterNotFound => [1, 'missing', 'Filter not found.'],
                $e instanceof Errors\FilterAlreadyExists => [1, 'exists', 'Filter already exists.'],
                $e instanceof Errors\UnsupportedCapability => [1, 'unsupported', 'Unsupported store capability.'],
                $e instanceof Errors\LifecycleConflict => [1, 'conflict', 'The filter changed during publication.'],
                $e instanceof Errors\StaleFilterHandle => [1, 'stale', 'Filter generation changed.'],
                default => [1, 'operation_failed', 'Operation failed. Check storage, permissions and integrity.'],
            };
            if ($this->action === 'doctor') {
                $data = ['checks' => [$status === 2 ? 'configuration' : 'storage' => 'FAIL']];
            }
        }

        return $this->respond($this->output, $json, $status, $driver, $implementation, $name, $data, $warnings, $error, $message);
    }

    private function parameter(string $key): ?string
    {
        $value = $this->option($key);
        if ($value === null && ! $this->input->hasParameterOption('--'.$key, true)) {
            return null;
        }
        if (! is_string($value) || $value === '') {
            throw new Errors\InvalidConfiguration;
        }

        return $value;
    }

    private static function integer(string $value): int
    {
        if ((string) (int) $value !== $value) {
            throw new Errors\InvalidConfiguration;
        }

        return (int) $value;
    }

    /** @return array<string,int|float> */
    private function sizing(): array
    {
        $options = [];
        if (($capacity = $this->parameter('capacity')) !== null) {
            $options['capacity'] = self::integer($capacity);
        }
        if (($rate = $this->parameter('error-rate')) !== null) {
            if (! preg_match('/\A(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $rate)) {
                throw new Errors\InvalidConfiguration;
            }
            $options['error_rate'] = (float) $rate;
        }

        if (($width = $this->parameter('counter-bits')) !== null) {
            if ($this->option('scalable') || ! in_array($width, ['4', '8', '16'], true)) {
                throw new Errors\InvalidConfiguration;
            }
            $options['counter_bits'] = self::integer($width);
        }
        foreach (['growth-factor', 'tightening-ratio', 'max-layers', 'max-bytes', 'max-layer-bytes'] as $key) {
            $input = $this->parameter($key);
            if ($input === null) {
                continue;
            }
            if (! $this->option('scalable') && ! ($key === 'max-bytes' && isset($options['counter_bits']))) {
                throw new Errors\InvalidConfiguration;
            }
            if ($key === 'tightening-ratio') {
                if (! preg_match('/\A(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?\z/', $input)) {
                    throw new Errors\InvalidConfiguration;
                }
                $options['tightening_ratio'] = (float) $input;
            } else {
                $options[str_replace('-', '_', $key)] = self::integer($input);
            }
        }

        return $options;
    }

    private function value(): int|string
    {
        $value = $this->argument('value');
        if ($this->option('stdin')) {
            if ($value !== null || ! defined('STDIN') || ($value = stream_get_contents(STDIN, 1048577)) === false || strlen($value) > 1048576 || ! feof(STDIN)) {
                throw new Errors\InvalidConfiguration;
            }
        }
        if (! is_string($value)) {
            throw new Errors\InvalidConfiguration;
        }

        return match ($this->parameter('type') ?? 'string') {
            'int' => self::integer($value),
            'string' => $value,
            default => throw new Errors\InvalidConfiguration,
        };
    }

    /** @return array<string,mixed> */
    private static function details(Filter $filter, bool $layers): array
    {
        $info = $filter->info();
        $data = ['requested_capacity' => $info->options->capacity, 'requested_error_rate' => $info->options->errorRate, 'capabilities' => array_map(static fn ($c) => $c->name, $info->capabilities)];
        if (($filter instanceof MemoryFilter || $filter instanceof FileFilter || $filter instanceof DatabaseFilter || $filter instanceof RedisFilter) && ($stats = $filter->scalableStatistics()) !== null) {
            $o = $stats->options;
            if (($r = $stats->reservation) !== null) {
                $data += ['logical_remaining_bytes' => $stats->remainingBytes, 'reserved_bitmap_bytes' => $r->bitmapBytes, 'control_page_bytes' => $r::CONTROL_BYTES, 'reservation_bytes' => $r->imageBytes, 'reserved_layer_count' => $r->layerCount, 'reserved_capacity' => $r->capacity, 'remaining_reserved_layers' => $stats->remainingReservedLayers, 'can_expand' => $stats->canExpand, 'rollover_required' => $stats->rolloverRequired, 'next_layer_capacity' => $stats->nextLayer?->options->capacity, 'next_layer_bytes' => $stats->nextLayer?->byteCount, 'reservation_stop' => $r->stopReason];
            }
            if ($layers) {
                foreach ($stats->layers as $i => $layer) {
                    $d = $layer->dimensions;
                    $data['layers'][] = ['index' => $i, 'capacity' => $d->options->capacity, 'error_rate' => $d->options->errorRate, 'hashes' => $d->hashCount, 'bits' => $d->bitCount, 'bytes' => $d->byteCount, 'occupied_bits' => $layer->occupiedBitCount, 'changes' => $stats->changes[$i], 'estimated_current' => $layer->conditionalErrorRate, 'estimated_at_capacity' => $d->estimatedErrorRate];
                }
            }

            return $data + ['type' => 'scalable', 'capacity' => $stats->capacity, 'growth_factor' => $o->growthFactor, 'tightening_ratio' => $o->tighteningRatio, 'active_layer' => $stats->activeLayer, 'max_layers' => $o->maxLayers, 'max_bytes' => $o->maxBytes, 'max_layer_bytes' => $o->maxLayerBytes, 'remaining_bytes' => $stats->remainingBytes, 'saturated' => $stats->saturated, 'estimated_at_capacity' => $stats->estimatedAtCapacity, 'profile' => 'sbf-layer-v1', 'layer_count' => count($stats->layers), 'bitmap_bytes' => $stats->bytes, 'fill_ratio' => $stats->occupancy, 'estimated_current' => $stats->estimatedRate, 'allocated_rate' => $stats->allocatedRate, 'changes' => $stats->changes];
        }
        if ($filter instanceof CountingFilter) {
            if ($filter instanceof CountingSnapshot) {
                [$metadata, $stats] = $filter->countingSnapshot();
                $data += $metadata;
            } else {
                $stats = $filter->countingStatistics();
                if ($filter instanceof PersistentCountingFilter) {
                    $data += ['snapshot' => 'separate reads'] + $filter->persistence();
                }
            }
            $o = $stats->options;
            $data += ['type' => 'counting', 'counter_bits' => $o->counterBits, 'counter_bytes' => $o->byteCount, 'positions' => $o->dimensions->bitCount, 'hashes' => $o->dimensions->hashCount, 'max_bytes' => $o->maxBytes, 'maximum_counter' => $o->maximum, 'nonzero' => $stats->nonzero, 'zero' => $stats->zero, 'saturated_counters' => $stats->saturated, 'maximum_observed' => $stats->maximumObserved, 'occurrences' => $stats->occurrences, 'counter_sum' => $stats->sum, 'occupancy' => $stats->occupancy, 'conditional_error_rate' => $stats->conditionalErrorRate, 'design_error_rate' => $o->dimensions->estimatedErrorRate];
        } elseif ($filter instanceof RedisBloomFilter) {
            $native = $filter->nativeInfo();
            $data += ['type' => 'native', 'native_capacity' => $native->capacity, 'native_bytes' => $native->bytes, 'native_items' => $native->items, 'subfilters' => $native->subfilters, 'expansion' => $native->expansion];
        } elseif ($filter instanceof MemoryFilter || $filter instanceof FileFilter || $filter instanceof DatabaseFilter || $filter instanceof RedisFilter) {
            $stats = $filter->statistics();
            $d = $stats->dimensions;
            $data += ['type' => 'standard', 'bits' => $d->bitCount, 'hashes' => $d->hashCount, 'bitmap_bytes' => $d->byteCount, 'occupied_bits' => $stats->occupiedBitCount, 'fill_ratio' => $stats->occupancy, 'estimated_at_capacity' => $d->estimatedErrorRate, 'estimated_current' => $stats->conditionalErrorRate];
        }

        return $data;
    }

    /** @param array<string,mixed> $data
     * @param list<string> $warnings */
    private function respond(OutputInterface $output, bool $json, int $status, ?string $driver, ?string $implementation, ?string $name, array $data, array $warnings, ?string $error, ?string $message): int
    {
        $body = ['schema' => 1, 'command' => 'bloom:'.$this->action, 'success' => $error === null, 'driver' => $driver, 'implementation' => $implementation, 'name' => $name, 'data' => (object) $data, 'warnings' => $warnings, 'error' => $error === null ? null : ['code' => $error, 'message' => $message]];
        if ($json) {
            $output->writeln(json_encode($body, JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $lines = array_merge([trim("bloom:$this->action $driver ($implementation) $name")], $warnings);
            foreach ($data as $key => $item) {
                $lines[] = $key.'  '.(is_string($item) ? $item : json_encode($item, JSON_THROW_ON_ERROR));
            }
            if ($message !== null) {
                $lines[] = $message;
            }
            $output->writeln($lines, OutputInterface::OUTPUT_RAW);
        }

        return $status;
    }
}
