# Capacity planning

Rows use FilterSizer and CountingFilterOptions with an enlarged calculation budget. Counts are distinct values. Positions are logical standard bits or counting slots. All payload columns are bytes rounded up. The release check independently minimizes the occupancy bound over 1–64 hashes with decimal arithmetic.

Capacity | Target | Positions | Hashes | Standard | 4-bit | 8-bit | 16-bit
---:|---:|---:|---:|---:|---:|---:|---:
1000 | 0.01 | 9597 | 7 | 1200 | 4799 | 9597 | 19194
1000 | 0.001 | 14383 | 10 | 1798 | 7192 | 14383 | 28766
1000 | 0.0001 | 19180 | 13 | 2398 | 9590 | 19180 | 38360
10000 | 0.01 | 95934 | 7 | 11992 | 47967 | 95934 | 191868
10000 | 0.001 | 143782 | 10 | 17973 | 71891 | 143782 | 287564
10000 | 0.0001 | 191737 | 13 | 23968 | 95869 | 191737 | 383474
100000 | 0.01 | 959299 | 7 | 119913 | 479650 | 959299 | 1918598
100000 | 0.001 | 1437769 | 10 | 179722 | 718885 | 1437769 | 2875538
100000 | 0.0001 | 1917302 | 13 | 239663 | 958651 | 1917302 | 3834604
1000000 | 0.01 | 9592959 | 7 | 1199120 | 4796480 | 9592959 | 19185918
1000000 | 0.001 | 14377645 | 10 | 1797206 | 7188823 | 14377645 | 28755290
1000000 | 0.0001 | 19172962 | 13 | 2396621 | 9586481 | 19172962 | 38345924

A counting image adds 4,096 control bytes plus one 4,096-byte directory per 256 data pages, rounding up. For 100,000 at 0.001 and 8 bits, 352 data pages need two directories, so budget 1,450,057 image bytes. The file bank reserves two slots per page plus a generation marker, with the manifest and replacement generation extra. SQL indexes, row storage, Redis fields and PHP workspace also cost space. Scalable stores reserve multiple layers and control data. See [resource budgets](reference/storage-formats.md#memorystore-budgets).

At one million and 0.0001 the standard 2,396,621-byte bitmap alone exceeds the 2 MiB ordinary Redis limit. The 16-bit payload also exceeds the 32 MiB persistent file and database ceilings. Reduce capacity, relax the target if acceptable, partition using stable routing or choose an appropriate backend. Rebuild from authoritative records. Never rely on silent truncation. Test peak PHP memory during staging as well as normal access.
