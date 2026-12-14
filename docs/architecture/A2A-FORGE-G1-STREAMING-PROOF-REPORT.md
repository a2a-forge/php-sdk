# A2A Forge G1 — Streaming Proof Report

**Spike:** genuinely incremental SSE through the real Mezzio/Swoole stack
**Scope:** time-boxed proof only — not a production streaming implementation
**Date:** 2026-12-14
**Verdict (Section 14): GO WITH CONDITIONS** — to build production streaming
on Option A (persisted cursor-tail). The `streaming` capability must remain
unadvertised until a production implementation exists and is tested.

Evidence labels used throughout: **Verified** (observed in this spike's
client-side measurements), **Implemented-not-verified**, **Blocked**,
**Not executed**, **Pre-existing**.

---

## 1. Objective and scope

G1 answers one question: can the current Forge persisted-event model deliver
A2A stream frames **incrementally over a real socket** — first frame long
before task completion — using the **stock** Mezzio Swoole emitter
(`mezzio-swoole`'s `SwooleEmitter`), with a non-Swoole fallback SAPI as the
contrast? The spike deliberately introduces no production API: no
`SubscribeToTask`, no general streaming handler in the Forge packages, no
task-store schema change, no new packages. All spike code lives under
`integration/a2a-forge/g1-spike/` in the Mona root repo (relocated there
from the Forge worktree after the spike ran — see relocation note in
Section 14) and is experimental.

Acceptance criteria (from the G1 task definition):

| # | Criterion | Result |
|---|-----------|--------|
| G1.1 | First frame arrives before task completion (Swoole) | **Verified** |
| G1.2 | Incremental flush through the stock `SwooleEmitter`, client-observed | **Verified** |
| G1.3 | Disconnect does not wedge the server; persisted replay works | **Verified** (coroutine mode) |
| G1.4 | ≥2 concurrent subscribers on one task (Swoole) | **Verified** (coroutine mode) |
| G1.5 | One non-Swoole fallback SAPI streams incrementally | **Verified** for `php -S` (single-stream) |
| G1.6 | Framing valid for both bindings (REST + JSON-RPC SSE) | **Verified** |
| G1.7 | Measurement-supported Option A/B/C recommendation | Section 13 |

## 2. Baseline

Git state at report time (nothing staged or committed by G1 — Section 14):

| Repo | HEAD | Note |
|------|------|------|
| Forge (`a2a-forge`) | `b08d3d31a7db75565257769ef2aaf7b41b078b95` | S0 G0/G3 commit; G1 spike lives in Mona root (Section 14), this report is the only Forge-worktree addition |
| Mona root | `65451ad241b3ba06ebf5dacb60fa96a168c23b9b` | unchanged by G1 |
| Mona agent | `66f6e11374bfd8592e54689236d77407919ffb17` | unchanged by G1 |

Runtime / libraries (**Verified** by execution):

- PHP `8.5.13 (cli)`, Swoole `6.3.0`
- `mezzio/mezzio 3.29.0`, `mezzio/mezzio-swoole 4.14.0`,
  `laminas/laminas-diactoros 3.10.1`,
  `laminas/laminas-httphandlerrunner 2.15.0`,
  `mezzio/mezzio-router 4.3.0`, `mezzio/mezzio-laminasrouter 3.13.0`
  (from `agent/composer.lock`; the spike autoloads the host's installed
  dependency set, exactly like the Mona agent application — no Composer
  changes were made)

## 3. Design under test (Option A: persisted cursor-tail)

A separate worker process executes the task (`TaskWorker` +
`TaskExecutionService` + `SlowExecutor`, emitting paced events). The HTTP
stream handler tails the **persisted** history through the S0 cursor reader:

- `TaskEventCursorReaderInterface::snapshotWithCursor()` for a consistent
  task+cursor point, then repeated `eventsAfter($taskId, $cursor, 50)`.
- The cursor advances by the returned **database** cursor
  (`TaskEventPage::$databaseCursor`), never by
  `ExecutionEvent::$sequence` (execution sequence may differ from database
  sequence and is not a store position).
- Poll interval 100 ms; the stream stops after the task snapshot is terminal
  **and** the page examined no new rows (drained).
- Frames are rendered by the existing `StreamFrameTranslator` /
  `A2aObjectFactory` (spec-shaped `statusUpdate` / `artifactUpdate`, stream
  opens with the Task object), so framing reuses production code paths.

This is the design the Track P assessment and S0 were built to enable:
correctness (ordering, replay, multi-subscriber) comes from the durable
store, not from in-process fan-out.

## 4. Spike implementation

All files under `integration/a2a-forge/g1-spike/` in the Mona root repo
(untracked, experimental; relocated from the Forge worktree — Section 14):

| File | Role |
|------|------|
| `bootstrap.php` | Host autoload + tiny `G1Spike\` autoloader (no Composer changes) |
| `SlowExecutor.php` | Deterministic executor: Working, paced `tick N` messages (default 5 × 700 ms), done message, Completed |
| `LazySseStream.php` | Lazy non-seekable PSR-7 stream over the cursor-tail generator (Section 5) |
| `SpikeHandler.php` | `GET /spike/health`, `POST /spike/tasks` (submit-only), `GET /spike/stream?taskId=&binding=&after=` |
| `worker.php` | Separate worker process owning execution (shared SQLite file) |
| `swoole-server.php` | Real Mezzio `Application` + stock `SwooleRequestHandlerRunner`/`SwooleEmitter`, minimal container mirroring the Mona bins (~80 lines: Diactoros, LaminasRouter, mezzio-router, mezzio, httphandlerrunner, mezzio-swoole providers) |
| `builtin-router.php` | Fallback: same handler under `php -S`, stock `SapiStreamEmitter` |
| `client.php` | Raw-socket SSE timing client (Section 6) |
| `run-spike.php` | Orchestrator: worker+server lifecycle, basic/concurrent/disconnect scenarios, JSON results under `run-data/` (gitignored) |

Bootstrap findings worth recording (**Verified** the hard way): the minimal
container needs the LaminasRouter provider for `RouterInterface`, and
mezzio-swoole's stock listeners require `<application_root>/public` to exist
even when no static files are served (the spike creates it at startup; it is
gitignored). `HttpServerFactory`'s `enable_coroutine` config key only toggles
Swoole *runtime hooks*; the Swoole *server* option of the same name is a
separate switch — the spike sets both (Section 8).

## 5. Stream and emitter findings

`SwooleEmitter::emitBody()` has two paths: seekable / known-size ≤ 2 MiB →
single `end(getContents())`; otherwise a `while (!eof) write(read(2 MiB))`
loop. The spike body is deliberately non-seekable with `getSize() === null`,
so the stock emitter **must** take the incremental loop. Two stream-design
facts turned out to be load-bearing (**Verified** by unit sanity check and
live runs):

1. **A stream must not greedily fill to satisfy `read(2 MiB)`.** The first
   lazy-stream draft filled until 2 MiB buffered or EOF — i.e. it blocked
   until the terminal frame and handed the emitter one giant chunk,
   re-buffering the whole stream *inside the stream object*. `read()` now
   pulls **at most one generator chunk** (returning fewer bytes than
   requested is PSR-7-legal).
2. **The generator must not be advanced past a chunk before that chunk is
   returned.** Advancing runs the generator's poll/sleep code; advancing
   eagerly would block *before* the emitter writes the current frame.
   `LazySseStream` advances only when a later read finds the buffer empty —
   after the previous chunk already reached the socket.

Observable consequence (**Verified**): at stream end the emitter calls
`write('')` once per stream — `Swoole\Http\Response::write(): the data sent
must not be empty` (`SwooleEmitter.php:94`), exactly 5 occurrences per
5-stream run. Harmless to the wire protocol (client sees a clean close), but
a production implementation should avoid the noisy warning (e.g. stream
exhaustion known before the final read, or an emitter-side guard decision).

## 6. Method

`client.php` is a raw `stream_socket_client` HTTP client — no HTTP library
between socket and timestamps. It records, relative to just-before-connect:

- header arrival (`t=…ms headers: HTTP/1.1 200 OK`),
- every raw socket read (`rawChunks[]`),
- every reassembled SSE event (`events[]`: time, kind, state/text, spike
  `: cursor=N` comment).

It handles both chunked transfer-encoding (Swoole `write()`) and
close-delimited bodies (`php -S`). `run-spike.php` drives three scenarios
per configuration: **basic** (submit → stream to terminal), **concurrent**
(two simultaneous streams on one task, `worker_num=1` pinned so both land on
the same worker process), **disconnect** (client closes after 3 events →
second stream replays from cursor 0 and tails live to terminal). A final
health check proves the server survived. Executor pacing: 5 ticks × 700 ms
(basic/concurrent), 8 ticks (disconnect) — so ≈3.5 s / ≈5.6 s tasks.

## 7. Results — Swoole, coroutines enabled (primary proof)

**Verified.** Both bindings. `worker_num=1`, server `enable_coroutine=true`,
runtime hooks on.

### Basic stream (REST) — client-observed event times

| Event | t (ms) |
|-------|--------|
| Headers | 1 |
| Task (initial) | 1 |
| statusUpdate WORKING | 2 |
| artifactUpdate `tick 1` | 717 |
| artifactUpdate `tick 2` | 1430 |
| artifactUpdate `tick 3` | 2149 |
| artifactUpdate `tick 4` | 2868 |
| artifactUpdate `tick 5` | 3585 |
| artifactUpdate `done after 5 ticks` | 3585 |
| statusUpdate COMPLETED (final) | 3585 |

Gaps track the executor's 700 ms pacing (713–719 ms) and the first frame
arrives at **1–2 ms against a 3.6 s task** — genuinely incremental at the
socket, through the stock emitter. JSON-RPC binding is identical in timing
(first event 5 ms; gaps 707–713 ms). 9 events per stream; 8 raw socket reads
(loopback coalescing of header/first frames and of the final three frames is
expected and does not affect event-reassembly times).

### Concurrent subscribers

Both clients receive all 9 events live-interleaved on the single worker:
headers at 1 ms for both, last event at 3498 ms / 3500 ms (REST). JSON-RPC:
3468 ms / 3467 ms. **Verified** — two subscribers share one task without
serialising (coroutine mode, Section 8 for the contrast).

### Disconnect + persisted replay

First client disconnects after 3 events (t=613 ms). A new stream connects
immediately (headers 1 ms), replays the persisted prefix from cursor 0
(Working + `tick 1` at 1 ms), then tails live (`tick 2` at 611 ms …
`tick 8` at 4793 ms, COMPLETED final). 12 events, no loss, no wedge;
health check afterwards `ok`. **Verified.**

## 8. Results — Swoole, coroutines disabled (contrast)

**Verified.** Same stack with server `enable_coroutine=false` (request
callbacks run outside a coroutine; the handler's poll pause falls back to
`usleep`):

- **Basic still incremental** (first event 1 ms; 622–736 ms gaps) — one
  stream on a blocking worker works fine.
- **Concurrent serialises**: client A streams normally (last event
  3543 ms); client B's headers arrive at **3546 ms** — queued behind A for
  the full task duration — then all 9 events arrive in one burst at 3546 ms.
- **Disconnect pins the worker**: after the first client disconnects
  (631 ms), the replay client's headers are not served until **4775 ms** —
  the orphaned stream handler keeps polling/writing until the task reaches
  terminal and drains. The server survives (`healthAfter=ok`) but the single
  worker is occupied by a dead stream.

Conclusion: incremental delivery does **not** come from the emitter alone.
It requires the coroutine configuration (server `enable_coroutine` and/or
runtime hooks + coroutine-aware sleeps) so one streaming request does not
block the worker for everyone else. (An earlier cor0 attempt that only
flipped the runtime-hooks config still behaved as coroutine mode — the two
`enable_coroutine` switches are distinct; see Section 4.)

## 9. Results — fallback SAPI (`php -S` + `SapiStreamEmitter`)

**Verified** for single-stream incremental delivery; concurrency is
SAPI-limited. Same handler/worker/store, `php -S` with
`-d implicit_flush=1 -d output_buffering=off`, stock `SapiStreamEmitter`
(read-loop, 8192-byte reads — note stock `SapiEmitter` would `echo
(string)$body` and re-buffer everything via `getContents()`):

- **Basic incremental**: headers 1 ms, first event 2 ms, tick gaps
  627–737 ms, COMPLETED at 3574 ms (REST). Body is close-delimited (no
  chunked encoding) — clients must handle EOF-terminated SSE, which the
  timing client does.
- **Concurrent serialises** (expected): the second client's headers wait
  3557 ms (full first stream), then a burst replay. `php -S` is
  single-process/single-threaded per process; this says nothing about
  PHP-FPM worker pools.
- **Disconnect recovers promptly**: replay headers at 1331 ms with the
  persisted prefix burst, then live tail to COMPLETED (4783 ms). The dead
  stream's next echo fails against the closed socket and the request ends
  instead of pinning the process. **Verified.**
- JSON-RPC binding on the fallback behaves identically (first event 2 ms,
  gaps 630–737 ms; concurrent client queued at 3561 ms).

Not a PHP-FPM proof (**Not executed**): FPM + proxy buffering behaviour
remains to be tested separately before any non-Swoole production claim.

## 10. Framing validation

**Verified.** Every `data:` payload in both bindings parses as JSON and
matches the buffered handlers' frame shapes exactly (same
`StreamFrameTranslator` output):

- REST: `data: {"artifactUpdate":{…,"lastChunk":true}}`
- JSON-RPC: `data: {"jsonrpc":"2.0","id":1,"result":{"artifactUpdate":{…}}}`
  — one JSON-RPC response per frame, `result` = the single StreamResponse
  (unlike the current buffered handler, which returns all frames in one
  `result.stream` array because it has no hijack).

Stream opens with the Task object; terminal `statusUpdate` carries
`"final":true`; events are in persisted order with no duplicates observed
across 5 runs × 4 scenarios. The spike-only `: cursor=N` SSE comment carries
the *page* database cursor (frames decoded from one page share it) — a
diagnostic for resume testing, **not** a protocol element and not a
per-event cursor promise.

## 11. Disconnect and concurrency safety (summary)

| Scenario | Swoole cor=1 | Swoole cor=0 | `php -S` |
|----------|--------------|--------------|----------|
| 1 stream | incremental ✓ | incremental ✓ | incremental ✓ |
| 2 streams, 1 worker | parallel live ✓ | B queued 3.5 s, burst | B queued 3.6 s, burst |
| Disconnect → replay | immediate, live tail ✓ | worker pinned to terminal (4.8 s) | prompt (1.3 s), live tail ✓ |
| Health after all runs | ok | ok | ok |

No server process died, wedged, or lost persisted events in any run
(**Verified**). Two residual behaviours are **Implemented-not-verified**
concerns for production, observed but not fixed in the spike: (a) in
coroutine mode a disconnected client's handler keeps polling the store until
terminal (no write-failure/cancellation check) — wasted reads, not
correctness; (b) the per-stream `write('')` warning (Section 5).

## 12. Limitations — what G1 does not prove

- **Not executed:** PHP-FPM (or any proxy/nginx buffering path);
  `worker_num > 1` (sticky/load-balance behaviour is untested — the spike
  pinned 1 worker deliberately); slow/stuck client backpressure; very long
  tasks / heartbeats (the 120 s spike timeout and 100 ms poll are spike
  constants); `SubscribeToTask` join semantics (snapshot-then-tail vs
  replay-from-0 — the spike replays from 0 by default and supports `after=`
  only as a spike diagnostic); the A2A "task not found" stream error
  (`-32004`) mapping; ordering guarantees **across** concurrent subscribers'
  joins at different cursors.
- **Pre-existing:** production Agent Cards still advertise `streaming=false`
  (correctly, until a production implementation ships); Forge's
  `AgentCardData` default remains `streaming=true`, so stock Forge servers
  can over-advertise unless the host overrides. Psalm remains blocked
  (`psalm.xml.dist` references a missing `packages/` path) — untouched.
- **Scale economics (measured, not extrapolated):** each subscriber polls
  SQLite ~10×/s (100 ms) plus a snapshot read per idle page in this spike
  handler. That is fine for a proof and for modest subscriber counts; a
  production design should cost the poll rate against subscriber counts and
  consider reducing idle snapshot reads (the snapshot is only needed to
  test terminal+drained).
- The cursor comment exposes a database-sequence position. Production must
  not leak store cursors as protocol surface; resume semantics need a spec
  decision (A2A streaming has no `Last-Event-ID` replay contract).

## 13. Options assessment

- **Option A — persisted cursor-tail (tested):** correctness from the store;
  replay, multi-subscriber, and process-death survival come for free;
  latency bounded by poll interval (+100 ms here). **Recommended** — it is
  the only option this spike actually exercised, and it passed every
  criterion in the configuration that matters (Section 14 conditions).
- **Option B — in-memory/live fan-out from the execution sink:** lower
  latency, but subscribers joining late, second server processes, and
  restarts all lose events unless reconciled against the persisted history —
  at which point it converges to Option A with extra machinery. Not needed;
  **Not executed**, no evidence it outperforms A for this store model.
- **Option C — keep buffering (status quo):** proven inadequate for
  long-running tasks (no frame before completion). Rejected by the G1.1
  criterion itself.

## 14. Verdict

### GO WITH CONDITIONS

Proceed to a production streaming implementation on **Option A**, subject to:

1. **Coroutine configuration is a hard requirement on Swoole**: server
   `enable_coroutine=true` (and/or runtime hooks) with coroutine-aware
   sleeps in the tail loop. Without it, per-worker concurrency collapses
   (Section 8: second subscriber queued 3.5 s; disconnect pins a worker).
2. **Stream contract:** the SSE body stream must return available frames
   promptly (≤1 chunk per `read()`, no greedy fill, no eager generator
   advance) — otherwise the stock emitter's 2 MiB reads re-buffer the
   stream (Section 5). Decide how to eliminate the per-stream `write('')`
   warning.
3. **Join/resume semantics** must be designed before advertising: snapshot
   cursor join point, replay bounds for long tasks, and no leakage of
   database cursors into the protocol.
4. **Disconnect hygiene:** detect dead subscribers (write failure /
   connection-closed checks) and stop polling; cor=0 showed a dead stream
   can otherwise occupy a worker until terminal.
5. **Poll cost** must be budgeted (subscribers × poll rate against SQLite);
   reduce idle snapshot reads.
6. **Fallback claim scope:** `php -S` incremental delivery is proven for a
   single stream only. Any PHP-FPM/proxy production claim needs its own
   proof (**Not executed** here).
7. **`streaming=true` stays unadvertised** until the production
   implementation (handlers for `SendStreamingMessage`/`SubscribeToTask`
   over this tail) exists with tests. This spike is not that implementation.

### Evidence index

- Orchestrator results: `integration/a2a-forge/g1-spike/run-data/result-<mode>-<binding>-cor<N>.json`
  (5 runs: swoole-rest-cor1, swoole-jsonrpc-cor1, swoole-rest-cor0,
  builtin-rest-cor1, builtin-jsonrpc-cor1; all `healthAfter=ok`, all
  scenarios completed)
- Per-client raw measurements: `run-data/<tag>-{basic,concurrent-a,concurrent-b,disconnect,replay}.json`
- Server logs (incl. the 5× `write('')` warnings per Swoole run):
  `run-data/<tag>-server.log`
- Reproduce (from Mona root): `php integration/a2a-forge/g1-spike/run-spike.php --mode=swoole --binding=rest`
  (add `--coroutine=0`, `--binding=jsonrpc`, or `--mode=builtin`)
- Git policy honoured: G1 performed no staging/commit/push in any repo;
  Forge HEAD remains `b08d3d3` (only this report is untracked there), and
  `run-data/` + `public/` are gitignored. No Mona runtime code, network
  endpoints, or `agent/data/*.db` files were touched (spike DBs live only
  under `integration/a2a-forge/g1-spike/run-data/`).

### Relocation note (post-report move)

After the runs above, the spike was moved from
`a2a-forge/integration/g1-spike/` (Forge worktree) to
`integration/a2a-forge/g1-spike/` (Mona root), because it loads Mona's
`agent/vendor/autoload.php` and is therefore a host-dependent integration
experiment, not a self-contained Forge test. Details:

- **Moved mechanically** (`mv`, no content edits except those listed):
  all 9 PHP sources, `.gitignore`, `public/`, and the complete `run-data/`
  evidence (70 files: 5 result JSONs, per-client JSONs/logs, server/worker
  logs, SQLite DBs). Historical evidence files still contain the old
  absolute paths — preserved untouched, deliberately not rewritten.
- **Evidence preservation:** before re-running verification at the new
  location, `run-data/` was copied to `run-data-pre-relocation/` (identical,
  gitignored) so the original measurements survive the re-runs that
  overwrite same-tag files.
- **Path changes (only two):** `bootstrap.php`'s Mona autoloader require
  `__DIR__ . '/../../../agent/vendor/autoload.php'` is byte-identical —
  from `mona/integration/a2a-forge/g1-spike/`, three levels up is again the
  Mona root, so the explicit Mona-environment dependency
  (`<mona-root>/agent/vendor/autoload.php`: Mezzio, mezzio-swoole, Forge
  path packages) is unchanged in substance and now documented as such in
  the file header. `worker.php`'s doc-comment default DB path was
  reworded to `<spike-dir>/run-data/spike.db`. Every other path in the
  spike was already `__DIR__`-relative (`run-data/`, `public/`,
  `application_root`), so no logic changed. The experiment architecture
  is unchanged.
- **Verification from the new location** (Mona root, 2026-12-14):
  `php integration/a2a-forge/g1-spike/run-spike.php --mode=swoole --binding=rest --port=8091 --coroutine=1` → exit 0,
  health ok, all scenarios pass (basic: 9 events, first 1 ms, last 3469 ms);
  `--mode=swoole --binding=jsonrpc --port=8092` → exit 0;
  `--mode=builtin --binding=rest --port=8094` → exit 0.
  New server log confirms DB at
  `…/mona/integration/a2a-forge/g1-spike/run-data/spike-swoole-rest-cor1.db`.
- **Old location:** `a2a-forge/integration/g1-spike/` no longer exists;
  `a2a-forge/integration/two-agent/` (the pre-existing harness) untouched.
- **Remaining Mona-environment dependencies (explicit, by design):**
  `agent/vendor/autoload.php` (Mezzio/mezzio-swoole/Forge path packages),
  PHP 8.5 + Swoole 6.3.0 extensions of the host PHP. No Forge production
  code, Composer manifests, or Mona application code were modified.
- **Final worktree state (verified after relocation):** Forge —
  `?? docs/architecture/A2A-FORGE-G1-STREAMING-PROOF-REPORT.md` only,
  HEAD `b08d3d3`, nothing staged. Mona root — the relocated spike sources
  are tracked (`git ls-files integration/` lists all 10 source files; an
  external `init` commit during the session swept them in — G1 itself
  staged/committed nothing in any repo), `run-data/` and
  `run-data-pre-relocation/` remain gitignored evidence. Agent repo
  clean. No processes left listening on ports 8091–8095.
