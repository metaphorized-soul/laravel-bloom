# Project guidance

Keep sunnynath/laravel-bloom under SunnyNath\Bloom and support PHP 8.2 minimum on Windows and Linux. Keep Core independent of frameworks. Laravel and Redis must remain optional. Require no Node.js.

Never silently fall back to another driver or treat unavailable filters as empty. Version persistent formats and avoid unsafe unserialisation. Follow docs/architecture/correctness.md.

Keep each phase focused. Refactor as needed within explicit user instructions. Preserve public API compatibility after release and document any breaking changes. Update docs with behaviour. Run relevant tests and static analysis. Never weaken tests to hide defects or fabricate results or benchmarks.

Produce review reports and an archive under .build/reviews for each requested phase. Exclude secrets, vendor directories and generated clutter. Never publish or push remotely without authorization.
