# agent-graph

**A small, deterministic SQLite graph index for PHP coding-agent tools that need to store and query grouped relations without loading the whole graph into memory.**

- Owners write ordered `GraphRelation` values once; reads are indexed (incoming, outgoing, neighbours, bounded traversal).
- The derived database records source revision/fingerprint provenance, so a stale graph can be detected and rejected.
- Ships a checksum-verified `sqlite-vec` loadable extension for supported Linux platforms.

Part of the [Agent Loop](https://github.com/voku/agent-loop) toolchain: owns domain-neutral graph storage/query mechanics and the shared SQLite runtime assets; used by `agent-map` (code relations) and `agent-learning` (learning lineage).

## Contents

- [Install](#install)
- [Quickstart](#quickstart)
- [GraphStore](#graphstore)
- [Structural graph contract](#structural-graph-contract)
- [SQLite relation store](#sqlite-relation-store)
- [sqlite-vec runtime](#sqlite-vec-runtime)
- [Performance measurements](#performance-measurements)
- [Scope](#scope)
- [Where to work in this repository](#where-to-work-in-this-repository)
- [Documentation](#documentation)
- [Part of the Agent Loop toolchain](#part-of-the-agent-loop-toolchain)
- [Development](#development)

## Install

```bash
composer require voku/agent-graph
```

Requires PHP 8.2 or newer (`composer.json`: `php >=8.2`) and the `pdo` and `pdo_sqlite` extensions, which `composer.json` declares because the store opens SQLite through PDO.

## Quickstart

```php
use voku\AgentGraph\Graph\GraphRelation;
use voku\AgentGraph\Graph\TraversalDirection;
use voku\AgentGraph\Sqlite\GraphStore;

// Write: replace the complete derived graph in one transaction.
$store = new GraphStore(__DIR__ . '/graph.sqlite');
$store->replace(
    [
        new GraphRelation('r1', 'App\Controller', 'calls', ['App\Service']),
        new GraphRelation('r2', 'App\Service', 'calls', ['App\Repository', 'App\Logger']),
    ],
    sourceRevision: 'abc123',          // opaque owner identity of the canonical data
    sourceFingerprint: 'sha256:example',
);

// Read: open read-only and query.
$graph = GraphStore::openReadOnly(__DIR__ . '/graph.sqlite');

$graph->incoming('App\Service');   // [GraphRelation r1]
$graph->neighbours('App\Service'); // ['App\Controller', 'App\Logger', 'App\Repository']

$result = $graph->traverse('App\Controller', TraversalDirection::OUTGOING, maximumDepth: 2);
$result->nodeIds;                  // ['App\Service', 'App\Repository', 'App\Logger']
$result->depthOf('App\Logger');    // 2
$result->truncated;                // false

$graph->sourceRevision();          // 'abc123'
```

The values in the comments are the real results of running this snippet.

## GraphStore

`GraphStore` is the primary consumer boundary. Owners project only structural identity into ordered `GraphRelation` values:

| Field | Meaning |
| --- | --- |
| `id` | relation id |
| `sourceId` | source node id |
| `kind` | relation kind |
| `targetIds` | ordered target ids |

A relation may keep multiple targets. That grouping is part of the evidence and is not flattened into unrelated binary edges.

`GraphStore::replace()` accepts an `iterable<GraphRelation>` and replaces the complete derived graph transactionally without requiring callers to allocate a second graph array. The store records opaque source revision/fingerprint provenance so an owner can reject a stale derived database after its canonical data changes. `advanceProvenanceIfUnchanged()` advances that provenance without rewriting rows when a rebuild produced exactly the same ordered relations, and returns `false` when a full `replace()` is required.

| Read | Method |
| --- | --- |
| indexed incoming relations | `incoming($targetId, $kind = null)` |
| indexed outgoing relations | `outgoing($sourceId, $kind = null)` |
| unique deterministic neighbours | `neighbours($nodeId, $kind = null)` |
| streamed whole-graph relation iteration | `relations()` |
| bounded, cycle-safe traversal with explicit truncation | `traverse($startId, $direction, $maximumDepth, $maximumNodes, $kind, $maximumRelations)` |
| provenance and health | `sourceRevision()`, `sourceFingerprint()`, `relationCount()`, `integrityFailures()` |

SQLite rows are an internal normalization. The public relation model stays grouped and domain-neutral.

## Structural graph contract

`GraphProjection` remains the versioned logical projection used by callers that already have an in-memory relation list. `GraphProjectionValidator` rejects malformed projections before storage. Empty projections fail by default and must be explicitly allowed when an owner legitimately has no relations. Self-relations and unresolved/external target ids remain legal because domain owners decide what those ids mean.

`GraphAdjacency` remains available as a deterministic in-memory view, but persistent consumers should prefer `GraphStore` when the point is to avoid decoding or indexing a large relation set in PHP.

## SQLite relation store

`SqliteRelationStore` is the low-level storage implementation behind `GraphStore`. It preserves relation order and target order, supports optional kind filters, replaces the complete derived graph atomically, records schema/projection provenance, and exposes integrity checks.

Ordinary relation storage stays a single SQLite artifact by default. The package does not force WAL or synchronous tuning without measured evidence. The store is independent from `sqlite-vec`; relation indexing works without vector support.

### Upgrading from 0.2.x to 0.3.0

The derived relation database uses SQLite graph schema version 2. A v1 database from `agent-graph` 0.2.x cannot be opened using `GraphStore::openReadOnly()` in 0.3.0. Read-only access fails with a schema-version error and **never** changes the file.

Rebuild the derived graph using the owning tool (for example, rebuild the `agent-map` index), or open the existing graph **writable** once before reading it read-only; a writable open migrates v1 to v2 transactionally. Preserve the canonical source artifacts so the owner can regenerate derived data. Since this is a 0.x minor upgrade, downstream Composer constraints such as `^0.2.3` require an explicit bump to `^0.3.0`.

## sqlite-vec runtime

`agent-graph` ships the pinned `sqlite-vec` loadable SQLite extension used by graph/search consumers on the Linux platforms we actually support:

- `linux-gnu-x86_64`
- `linux-gnu-arm64`

The binary is a SQLite extension, not a PHP extension. One platform binary therefore serves all supported PHP versions. `voku\AgentGraph\Sqlite\SqliteVecBinary::resolve()` resolves the current platform, verifies the bundled SHA-256 from `resources/sqlite-vec/manifest.json`, and returns the path, or `null` on unsupported platforms. `SqliteVecBinary::version()` returns the bundled version.

An explicit locally supplied binary can be selected with `AGENT_GRAPH_SQLITE_VEC`.

The bundled binaries are derived from `asg017/sqlite-vec`; see [third-party notices](docs/reference/third-party-notices.md) for attribution and licensing.

## Performance measurements

`scripts/benchmark.php` builds a deterministic synthetic graph (default 200k relations with high fan-in hubs) and reports median timings plus result checksums. `scripts/compare-benchmark.sh [base-ref]` runs it against a git ref and the working tree and fails if the checksums differ, so speed-ups cannot silently change query results. Options: `--relations`, `--nodes`, `--runs`, `--rebuild`, `--json`. Compare several runs; shared machines are noisy. Extra indexes and PRAGMA tuning were measured and are intentionally not applied.

## Scope

This repository should remain boring. It is not an owner of PHP symbols, findings, LearningNotes, embeddings, ranking policy, workflow state, prompt generation, or an untyped metadata bag.

Domain semantics stay with their producers: `agent-map` owns repository/code relations, `agent-learning` owns learning lineage, and consumers use those owners rather than reading another package's graph database directly. This store does not decide what a graph edge proves.

## Where to work in this repository

| Concern | Source of truth |
| --- | --- |
| Relation model and graph queries | [`src/Graph/`](src/Graph/) |
| SQLite persistence and runtime integration | [`src/Sqlite/`](src/Sqlite/) |
| Bundled SQLite vector assets | [`resources/`](resources/) and [third-party notices](docs/reference/third-party-notices.md) |
| Asset/build maintenance | [`scripts/`](scripts/) and [`composer.json`](composer.json) |
| Contracts and regressions | [`tests/`](tests/) |

## Documentation

- [Changelog](CHANGELOG.md)
- [Third-party notices](docs/reference/third-party-notices.md)

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| [agent-loop](https://github.com/voku/agent-loop) | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
| **[agent-graph](https://github.com/voku/agent-graph)** | Deterministic SQLite graph index and runtime |
| [agent-recall-compiler](https://github.com/voku/agent-recall-compiler) | Bounded task context (Recall) and prompt recipes |
| [agent-learning](https://github.com/voku/agent-learning) | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |

## Development

```bash
composer install
composer ci   # composer validate --strict, PHPUnit, PHPStan
```

CI runs this on PHP 8.2 to 8.5 and additionally checks benchmark parity against a released tag.

## License

MIT, see [LICENSE](LICENSE). The bundled `sqlite-vec` binaries (upstream dual Apache-2.0/MIT) are redistributed under MIT terms; see [third-party notices](docs/reference/third-party-notices.md).
