<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\Kernel;
use Illuminate\Foundation\Exceptions\Handler;

$app = new Application(dirname(__DIR__));
$app->singleton(Illuminate\Contracts\Console\Kernel::class, Kernel::class);
$app->singleton(ExceptionHandler::class, Handler::class);

return $app;
