<?php

declare(strict_types=1);
use Illuminate\Support\ServiceProvider;

return ['name' => 'Bloom tests', 'env' => 'testing', 'debug' => true, 'providers' => ServiceProvider::defaultProviders()->toArray()];
