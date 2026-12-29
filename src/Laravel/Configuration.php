<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Laravel;

use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

final readonly class Configuration
{
    public string $default;

    /** @var array<array-key,mixed> */
    private array $drivers;

    /** @var array<array-key,mixed> */
    private array $defaults;

    /** @var array<array-key,array<array-key,mixed>> */
    private array $filters;

    public function __construct(mixed $config)
    {
        if (! is_array($config) || array_diff_key($config, array_flip(['default', 'drivers', 'defaults', 'filters'])) !== [] ||
            ! is_array($config['defaults'] ?? null) || ! is_array($config['drivers'] ?? null) || ! is_array($config['filters'] ?? null)) {
            throw new InvalidConfiguration('Check bloom configuration keys and array sections.');
        }
        $this->drivers = $config['drivers'];
        foreach (array_keys($this->drivers) as $key) {
            self::identifier((string) $key);
        }
        $this->default = self::identifier($config['default'] ?? null);
        $this->driver($this->default);
        $this->defaults = $config['defaults'];
        new FilterOptions($this->defaults);
        $filters = [];
        foreach ($config['filters'] as $key => $settings) {
            new FilterName((string) $key);
            if (! is_array($settings)) {
                throw new InvalidConfiguration('Filter declarations must be arrays.');
            }
            $options = $settings;
            if (array_key_exists('driver', $options)) {
                $this->driver(self::identifier($options['driver']));
                unset($options['driver']);
            }
            new FilterOptions($options + $this->defaults);
            $filters[$key] = $settings;
        }
        $this->filters = $filters;
    }

    public static function identifier(mixed $name): string
    {
        if (! is_string($name) || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $name)) {
            throw new InvalidConfiguration('Use a valid case-sensitive Bloom store or implementation name.');
        }

        return $name;
    }

    /** @return array<array-key,mixed> */
    public function driver(string $name): array
    {
        $config = $this->drivers[$name] ?? null;
        if (! is_array($config)) {
            throw new InvalidConfiguration('Bloom store missing or invalid. Check bloom.drivers.');
        }
        self::identifier($config['driver'] ?? null);

        return $config;
    }

    public function route(FilterName $name): string
    {
        return self::identifier($this->filters[$name->value]['driver'] ?? $this->default);
    }

    /** @param array<array-key,mixed> $options */
    public function options(FilterName $name, array $options): FilterOptions
    {
        $settings = $this->filters[$name->value] ?? [];
        unset($settings['driver']);

        return new FilterOptions($options + $settings + $this->defaults);
    }
}
