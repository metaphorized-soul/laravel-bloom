<?php

declare(strict_types=1);

namespace SunnyNath\Bloom\Drivers\File {
    function fwrite($stream, string $bytes): int|false
    {
        global $writes;
        if (isset($writes)) {
            \point('before');
            $result = \fwrite($stream, $bytes);
            \point('write'.(++$writes));

            return $result;
        }

        return \fwrite($stream, $bytes);
    }
    function fsync($stream): bool
    {
        $ok = \fsync($stream);
        \point('flush');

        return $ok;
    }
    function rename(string $from, string $to): bool
    {
        \point('pending');
        $ok = \rename($from, $to);
        \point('published');

        return $ok;
    }
    function unlink(string $path): bool
    {
        if (in_array(basename($path), ['0', '1'], true)) {
            \point('retired');
        }

        return \unlink($path);
    }
}

namespace SunnyNath\Bloom\Drivers\Redis {
    function array_shift(array &$reply): mixed
    {
        global $between,$calls;
        $status = \array_shift($reply);
        if (isset($between)) {
            $hook = $between;
            $between = null;
            $hook(++$calls);
            $between = $hook;
        }

        return $status;
    }
}

namespace {
    use SunnyNath\Bloom\Core\Exceptions\StorageFailure;

    function point(string $label): void
    {
        global $stop,$root,$kill;
        if ($stop !== $label) {
            return;
        }
        $stop = null;
        if ($kill) {
            touch("$root/paused");
            sleep(60);
        }
        throw new StorageFailure('Injected '.$label);
    }
    final class MultiPDO extends PDO
    {
        public function commit(): bool
        {
            $ok = parent::commit();
            point('commit');

            return $ok;
        }

        public function rollBack(): bool
        {
            $ok = parent::rollBack();
            point('rollback');

            return $ok;
        }
    }
    final class MultiStatement extends PDOStatement
    {
        protected function __construct() {}

        public function execute(?array $params = null): bool
        {
            global $groups,$stop,$driver;
            $meta = str_contains($this->queryString, 'filters SET');
            if ($meta) {
                point('descriptor');
            }
            $result = parent::execute($params);
            if (str_contains($this->queryString, 'pages SET')) {
                $groups++;
                if ($stop === 'rollback') {
                    throw new StorageFailure('Force rollback');
                }
                if ($stop === 'retry') {
                    $stop = null;
                    $e = new PDOException('Transient');
                    $e->errorInfo = ['HY000', $driver === 'sqlite' ? 5 : 1213];
                    if ($driver === 'postgres') {
                        (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '40001');
                    }
                    throw $e;
                }
                point('group'.$groups);
            }
            if ($meta) {
                point('updated');
            }

            return $result;
        }
    }
}
