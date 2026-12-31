# ADR 5 — Shadow pages with one atomic manifest

Use a stable scope lock and local same-volume atomic rename on Windows and Linux. Every design needs writer coordination and validated identity. Acknowledging a partial mask could create false negatives.

| Strategy | Crash and integrity | I/O, memory and deployment |
| --- | --- | --- |
| Replace entire image | Simple old or new with digest, easy rebuild | Linear reads and writes under lock per add, one file plus staging, bounded streaming possible. Too expensive at scale. |
| In-place bits | Lock prevents lost updates but a crash can tear data or its digest | Few bytes and short locks, one file, cheap RAM, cannot safely distinguish damage |
| Independent chunk files | Digests isolate damage but separate renames can split a mask | Low I/O and RAM, many inodes and open calls, needs a commit root |
| Bounded redo log | Needs torn-tail detection, replay ordering and compaction alongside checksums | Small appends, more files, reader recovery and long compaction locks, complex on shared hosting |
| Selected hybrid | Digest table and shadow slots publish a whole mask together. Ignore unselected slots after interruption. | Two payload copies in one file plus manifest. Read touched pages and table, write changed pages and table. No compactor. |

Use one shared/exclusive lock per trusted scope to bound lock files and simplify discovery. Independent scopes can run concurrently. Rebuild uses one bounded private packed image outside the lock and checks a random revision before publication. Even duplicate writes advance it. A scope with busy writers can starve rebuild. Creation and replacement do linear work under exclusive lock. Windows requires closed data and manifest streams before rename. Require reliable local flock and replacement on both platforms. See the [filesystem guarantees](../../reference/filesystem.md#publication-and-recovery).
