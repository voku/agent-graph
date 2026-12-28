# Development

```bash
composer install
composer ci   # composer validate --strict, PHPUnit, PHPStan
```

CI runs this on PHP 8.2 to 8.5 and additionally checks benchmark parity against a released tag.

## Releases

Releases are marker-driven. After the release commit with the `## X.Y.Z` changelog section is on `main`, add `.release/X.Y.Z.json`:

```json
{
  "version": "X.Y.Z",
  "target_sha": "<40-character commit SHA of the release commit>"
}
```

`version` must match the filename. `target_sha` must be that release commit, and it must match current `main` outside `.release/*.json`; if later commits land on `main` before the marker is merged, point the marker at the new tip. Merging the marker to `main` runs [`.github/workflows/release-tag.yml`](../.github/workflows/release-tag.yml), which creates an immutable annotated tag only when the marker, `origin/main` ancestry, and changelog checks pass. Existing tags are never moved.

## Performance measurements

[`scripts/benchmark.php`](../scripts/benchmark.php) builds a deterministic synthetic graph (default 200k relations with high fan-in hubs) and reports median timings plus result checksums. [`scripts/compare-benchmark.sh`](../scripts/compare-benchmark.sh) `[base-ref]` runs it against a git ref and the working tree and fails if the checksums differ, so speed-ups cannot silently change query results. Options: `--relations`, `--nodes`, `--runs`, `--rebuild`, `--json`. Compare several runs; shared machines are noisy. Extra indexes and PRAGMA tuning were measured and are intentionally not applied.

## Where to work in this repository

| Concern | Source of truth |
| --- | --- |
| Relation model and graph queries | [`src/Graph/`](../src/Graph/) |
| SQLite persistence and runtime integration | [`src/Sqlite/`](../src/Sqlite/) |
| Bundled SQLite vector assets | [`resources/`](../resources/) and [third-party notices](reference/third-party-notices.md) |
| Asset/build maintenance | [`scripts/`](../scripts/) and [`composer.json`](../composer.json) |
| Contracts and regressions | [`tests/`](../tests/) |
