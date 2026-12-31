# ADR 4 — Optional Laravel adapter

Declare Laravel as an optional Composer suggestion and publish discovery metadata. Standalone installations can coexist with other Illuminate versions. Limit integration claims to the tested framework and PHP combinations.

Use one scoped manager to own configured stores and a non-caching facade to avoid retaining a previous scope. Application-level extension definitions survive resets. A separate adapter translates string names and checks optional contracts. Concrete drivers continue to own membership and lifecycle.

Test real framework consumers through Composer path repositories and the console kernel. This exercises actual manifests and Artisan bootstraps without requiring Testbench, root Laravel dependencies or a common PHPUnit version across majors. Separate PHPStan runs load framework types only in the optional environment.
