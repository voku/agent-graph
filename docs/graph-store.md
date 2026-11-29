# GraphStore and the SQLite relation store

This page is the API reference for writing and reading a graph. For a runnable example, see the [Quickstart](../README.md#quickstart).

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
