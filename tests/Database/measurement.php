<?php

declare(strict_types=1);

final class MeasuredStatement extends PDOStatement
{
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        global $io;
        $io['sql']++;

        return parent::execute($params);
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        global $io;
        if ($type === PDO::PARAM_LOB) {
            $io['writes']++;
            $io['out'] += strlen($value);
        }

        return parent::bindValue($param, $value, $type);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        global $io;
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if (isset($row['data_bytes'])) {
            $io['reads']++;
            $io['in'] += is_resource($row['data_bytes']) ? fstat($row['data_bytes'])['size'] : strlen($row['data_bytes']);
        }

        return $row;
    }
}
final class MeasuredPDO extends PDO
{
    public function __construct(string $dsn)
    {
        parent::__construct($dsn, getenv('BLOOM_TEST_USER') ?: null, getenv('BLOOM_TEST_PASSWORD') ?: null);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MeasuredStatement::class]);
    }

    public function exec(string $statement): int|false
    {
        global $io;
        $io['sql']++;

        return parent::exec($statement);
    }

    public function beginTransaction(): bool
    {
        global $io;
        $io['tx']++;

        return parent::beginTransaction();
    }

    public function rollBack(): bool
    {
        global $io;
        $io['rollback']++;

        return parent::rollBack();
    }
}
function bench(string $key, callable $op): mixed
{
    global $rows,$io;
    $io = array_fill_keys(['sql', 'tx', 'reads', 'writes', 'in', 'out', 'rollback'], 0);
    memory_reset_peak_usage();
    $mem = memory_get_usage();
    $start = hrtime(true);
    $result = $op();
    $ms = (hrtime(true) - $start) / 1e6;
    if ($result === false) {
        throw new RuntimeException('Benchmark value missing');
    }
    $rows[$key][] = [$ms, ...array_values($io), memory_get_peak_usage(), memory_get_peak_usage() - $mem];

    return $result;
}
