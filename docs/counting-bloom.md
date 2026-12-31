# Counting Bloom filters

One acknowledged add represents one occurrence. Counters default to 8 bits. A 4, 8 or 16-bit counter can hold 15, 255 or 65535 respectively. Collisions also consume that budget. An overflow or underflow rejects the item. A plausible counter value cannot prove an occurrence exists. Removing an unowned value can create false negatives for other values.

This single-process example keeps independent evidence of two completed insertions. Run in a fresh project. In production use a durable ledger and an exclusive claim on one outstanding occurrence, scoped to the generation, before dispatch.

```php
<?php
require __DIR__.'/vendor/autoload.php';

use SunnyNath\Bloom\Core\ValueObjects\CountingFilterOptions;
use SunnyNath\Bloom\Core\ValueObjects\FilterName;
use SunnyNath\Bloom\Drivers\File\FileStore;
use SunnyNath\Bloom\Drivers\File\FileStoreOptions;

$path = __DIR__.'/private-counts';
mkdir($path, 0700);
$store = new FileStore(new FileStoreOptions($path));
$name = new FilterName('tags');
$tags = $store->createCounting($name, new CountingFilterOptions(['capacity' => 1000]));
$outstanding = [];
foreach (['row-a', 'row-b'] as $row) {
    $tags->add('php');
    $outstanding[$row] = 'php';
}
if (isset($outstanding['row-a'])) {
    $token = $tags->operationId();
    $tags->removeKnownPresentOnce($outstanding['row-a'], $token);
    $tags->removeKnownPresentOnce($outstanding['row-a'], $token);
    unset($outstanding['row-a']);
}
$store->verify($name);
$remaining = $tags->countingStatistics()->occurrences;
```

The second call demonstrates replay. One occurrence remains. `removeKnownPresent()` requires the same external authorization. For retries persist the complete operationId, direction, typed value and generation before calling `addOnce` or `removeKnownPresentOnce`. Never authorize from mightContain. Coordinate consumers so only one can claim a row and release it only after reconciliation.

A retained matching receipt replays without advancing revision. A conflicting payload fails. A new token describes a new operation. The 32nd later commit evicts a receipt. A missing token beyond the issuance window is rejected. Future sequences, stale generations and ambiguous failures require reconciliation. See [recovery](recovery.md) and the [durable outbox](reference/storage-formats.md#persistent-counting-filters).
