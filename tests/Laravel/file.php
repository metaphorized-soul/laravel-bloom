<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use SunnyNath\Bloom\Laravel\Facades\Bloom;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$phase = $argv[1];
function ensure(bool $ok): void
{
    if (! $ok) {
        throw new RuntimeException('File persistence check failed');
    }
}
ensure($app->configurationIsCached());
ensure(config('bloom.default') === 'file' && config('bloom.drivers.file.lock_timeout_ms') === 5000);
$values = ['john@example.com', 42, '42', "\0raw"];
$memory = Bloom::driver('memory');
$memory->create('users')->add(1);
if ($phase === 'A') {
    ensure(! Bloom::exists('users'));
    Bloom::create('users')->addMany($values);
    ensure(! Bloom::driver('isolated')->exists('users'));
    ensure(Bloom::driver('shared')->exists('users'));
} else {
    ensure(Bloom::filter('users')->mightContain($values[0]));
    ensure(Bloom::driver('file')->filter('users')->mightContain($values[0]));
    ensure(Bloom::getOrCreate('users')->mightContain($values[0]));
    ensure(Bloom::driver('file')->filter('users')->mightContainMany($values) === [true, true, true, true]);
    if ($phase === 'B') {
        Bloom::getOrCreate('users')->add('second');
    } else {
        ensure(Bloom::filter('users')->mightContain('second'));
        Bloom::rebuild('users', ['replaced']);
    }
}
$app->forgetScopedInstances();
ensure(! Bloom::driver('memory')->exists('users'));
ensure(Bloom::open('users')->mightContain($phase === 'C' ? 'replaced' : 42));
if ($phase === 'C') {
    ensure(Bloom::names() === ['users']);
    Bloom::clear('users');
    ensure(! Bloom::open('users')->mightContain('replaced'));
    Bloom::delete('users');
    ensure(! Bloom::exists('users'));
}
echo "File process $phase OK\n";
