<?php

declare(strict_types=1);
use SunnyNath\Bloom\Core\Exceptions\InvalidConfiguration;
use SunnyNath\Bloom\Core\Exceptions\MemoryLimitExceeded;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\FilterOptions;

require __DIR__.'/bootstrap.php';
$s = redisStore();
$n = new FilterName('large');
$f = $s->create($n, new FilterOptions(['capacity' => 1000000]));
$f->add('live');
ensure($f->mightContain('live'));
rejects(MemoryLimitExceeded::class, fn () => $f->statistics());
rejects(InvalidConfiguration::class, fn () => $s->create(new FilterName('tooLarge'), new FilterOptions(['capacity' => 2000000])));
ensure($s->open($n)->mightContain('live'));
$s->delete($n);
echo "Large selective lookup, payload cap and scan headroom OK\n";
