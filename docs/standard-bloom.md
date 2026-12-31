# Standard Bloom filters

Use `create` with a FilterName and optional FilterOptions. Each insertion sets an ordered set of positions. Shared positions make individual deletion unsafe. A duplicate or a collision can produce Unchanged. Neither outcome counts distinct records. The bitmap stays fixed past expected capacity, so plan a rebuild before false positives become expensive.

The [minimal example](../README.md#quick-start) uses named memory storage. See [standalone objects](reference/mathematics.md#standardbloomfilter) and [occupancy](reference/mathematics.md#occupancy-and-probability).
