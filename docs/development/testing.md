# Verification

Use composer validate --strict, composer test (or composer test:unit), composer analyse and composer format:check. composer check runs the read-only suite. composer format applies Pint. Check installed PHP extensions with composer check-platform-reqs. CI resolves dependencies on Linux PHP 8.2–8.5 and Windows 8.4. Run GitHub Actions separately from local checks.

composer check also runs php -n tests/standalone.php with a source-only autoloader. It exercises sizing, encoding and indexing without Composer dependencies. PHPUnit reads [frozen vectors](../architecture/test-vectors.md) directly, including in CI. Python is optional for independent review.

Run php -n tests/Diagnostics/study.php baseline, study or bench separately for R1 comparisons. The full study runs 400 trials with 20,000 probes each and may take several minutes. Keep these diagnostics outside CI. See [fixture verification](../architecture/test-vectors.md) for independent checks.

## Future contract suite

Run the same lifecycle and ordered batch cases against every driver, gating optional operations on advertised flags. After acknowledged inserts probe all inserted values on the same healthy generation, including after restart for persistent drivers. Estimate false positives with deterministic disjoint samples at specified loads and a precomputed binomial tolerance. Never require all unseen probes to be absent.

Race creators with matching and incompatible settings and synchronize multiple writers on shared chunks. Kill processes before and after publication, corrupt headers and truncate payloads. Force eviction, client disconnects and backend outages. Require explicit failure or unknown and verify recovery from the last committed data. During rebuilds keep writing and verify cutover retains acknowledged changes without exposing partial state. Exercise tenant isolation, prior format fixtures, incompatible migrations and rollback. Test native clients separately.
