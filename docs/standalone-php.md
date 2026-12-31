# Standalone PHP

After [installation](installation.md), run the following once in a new private CLI project. The example creates its own directory beside the script. Do not serve that directory over HTTP. On subsequent runs open the existing filter instead of creating it.

```php
<?php
require __DIR__.'/vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Core\ValueObjects\ScalableFilterOptions;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

$path = __DIR__.'/private-index';
mkdir($path, 0700);
$options = new FileStoreOptions($path);
$store = new FileStore($options);
$name = new FilterName('books');
$store->create($name)->addMany([17, 42]);
$books = (new FileStore($options))->open($name);
$settings = $books->info()->options;
$store->verify($name);
$store->clear($name);
$store->rebuild($name, [17, 42, 65]);
$possible = $store->open($name)->mightContain(65);

$events = $store->createScalable(new FilterName('events'),
    new ScalableFilterOptions(['capacity' => 1000, 'max_layers' => 3]));
$events->add('evt-1');
```

Use [counting](counting-bloom.md) for authorized removal. For SQL use a separate idle PDO connection. This disposable SQLite example requires pdo_sqlite. Install the schema only once per database and prefix.

```php
<?php
require __DIR__.'/vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\Database\DatabaseSchema;
use SunnyNath\Bloom\Drivers\Database\DatabaseStore;

$pdo = new PDO('sqlite::memory:');
DatabaseSchema::install($pdo);
$store = new DatabaseStore($pdo);
$name = new FilterName('imports');
$store->create($name)->add('batch-42');
$store->verify($name);
$possible = $store->open($name)->mightContain('batch-42');
```

Use [file-backed SQLite or a transactional server](reference/database.md#transactional-database-storage) to survive process exit.
