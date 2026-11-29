# sqlite-vec runtime

`agent-graph` ships the pinned `sqlite-vec` loadable SQLite extension used by graph/search consumers on the Linux platforms we actually support:

- `linux-gnu-x86_64`
- `linux-gnu-arm64`

The binary is a SQLite extension, not a PHP extension. One platform binary therefore serves all supported PHP versions. `voku\AgentGraph\Sqlite\SqliteVecBinary::resolve()` resolves the current platform, verifies the bundled SHA-256 from [`resources/sqlite-vec/manifest.json`](../resources/sqlite-vec/manifest.json), and returns the path, or `null` on unsupported platforms. `SqliteVecBinary::version()` returns the bundled version.

An explicit locally supplied binary can be selected with `AGENT_GRAPH_SQLITE_VEC`.

The bundled binaries are derived from `asg017/sqlite-vec`; see [third-party notices](reference/third-party-notices.md) for attribution and licensing.
