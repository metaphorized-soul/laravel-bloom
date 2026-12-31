# Scalable Bloom filters

Start with an expected first-layer capacity. Growth adds larger layers with tighter error budgets. Reads consult earlier layers too. Default growth_factor is 2, tightening_ratio 0.5, max_layers 32 and both max_bytes and max_layer_bytes 8388608. The backing store can impose a tighter cap. Persistent implementations reserve a bounded plan at creation. Monitor remaining layers and plan a rebuild before exhaustion.

Use [createScalable](standalone-php.md) on a portable store. See [reservation and rollover](reference/storage-formats.md#portable-scalable-persistence). Native expansion uses a separate server algorithm.
