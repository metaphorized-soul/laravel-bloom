<?php

declare(strict_types=1);

require __DIR__.'/../Counting/checks.php';

[, $table, $step] = $argv;
expectCount(getenv('BLOOM_AUDIT_DISPOSABLE') === 'yes' && preg_match('/^audit[0-9a-f]{16}$/D', $table) === 1);
$db = new PDO(getenv('BLOOM_TEST_DSN'), getenv('BLOOM_TEST_USER'), getenv('BLOOM_TEST_PASSWORD'));
if ($step === 'create') {
    $engine = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB' : '';
    $db->exec("CREATE TABLE $table (id INT PRIMARY KEY,v INT NOT NULL)$engine");
    $db->exec("INSERT INTO $table VALUES (1,0),(2,0)");

    return;
}
if ($step === 'check') {
    expectCount((int) $db->query("SELECT COUNT(*) FROM $table WHERE v=1")->fetchColumn() === 2);
    $db->exec("DROP TABLE $table");

    return;
}
$db->beginTransaction();
$update = $db->prepare("UPDATE $table SET v=v+1 WHERE id=?");
$update->execute([(int) $step]);
echo "locked\n";
flush();
expectCount(trim(fgets(STDIN)) === 'go');
try {
    $update->execute([3 - (int) $step]);
    $db->commit();
    echo "committed\n";
} catch (PDOException $e) {
    expectCount(in_array($e->getCode(), ['40001', '40P01'], true));
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    echo "deadlock\n";
}
expectCount((int) $db->query('SELECT 1')->fetchColumn() === 1);
