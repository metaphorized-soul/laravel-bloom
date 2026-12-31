# Measuring performance

Benchmark on the intended filesystem and backend. Record PHP and server versions, hardware, storage type, durability settings, capacity, error rate, counter width, worker count and input distribution. Separate warm hits, misses, writes, replay, cold opening and rebuild. Warm up, alternate versions and report sample count, median, p95, p99, maximum and failures.

File writes may flush data and a manifest, even for operations that leave membership unchanged. Lock waiting and slow storage can dominate PHP computation. Do not disable synchronization to obtain lower numbers. SQL queries also pay transaction costs. Redis requires bounded script execution and memory headroom. Compare total application cost including false-positive lookups. See [deployment](production.md).
