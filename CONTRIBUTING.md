# Contributing

Start with the [roadmap](docs/development/roadmap.md). Explain the behavioural change, include a regression test and update the relevant architecture notes. Run composer format and composer check. Report runtimes tested and any checks skipped.

This library ignores composer.lock so CI resolves eligible versions afresh like consumers do. Keep the local lock for repeatable development and use composer update to refresh it. Never commit vendor or credentials.
