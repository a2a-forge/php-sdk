#!/usr/bin/env bash
# Start the A2A Forge PHP server (researcher agent) for Part 3 tests.
#
# Usage: ./scripts/start-forge-server.sh [port] [db]
#
# The server listens on http://127.0.0.1:<port> and serves:
#   GET  /.well-known/agent-card.json   (Agent Card discovery)
#   POST /a2a                          (JSON-RPC endpoint)
#
# output_buffering=0 is required: the PHP built-in server otherwise buffers
# the entire response and delivers SSE frames only after the task completes,
# which breaks incremental streaming delivery (Part 6).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../../.." && pwd)"

PORT="${1:-8098}"
DB="${2:-/tmp/a2a-forge-researcher-${PORT}.sqlite}"

export A2A_HARNESS_AGENT=researcher
export A2A_HARNESS_DB="$DB"

LOG="/tmp/a2a-forge-server-${PORT}.log"

echo "Starting A2A Forge server (researcher) on port ${PORT}..."
echo "  DB: ${DB}"
echo "  Log: ${LOG}"

nohup php -d output_buffering=0 -S "127.0.0.1:${PORT}" "${REPO_ROOT}/integration/two-agent/server/router.php" >"$LOG" 2>&1 &
disown "${!}" 2>/dev/null || true

SERVER_PID=$!
echo "${SERVER_PID}" > "/tmp/a2a-forge-server-${PORT}.pid"

# Wait for the server to become ready
for i in $(seq 1 50); do
  if curl -sf "http://127.0.0.1:${PORT}/.well-known/agent-card.json" >/dev/null 2>&1; then
    echo "A2A Forge server ready on port ${PORT} (PID ${SERVER_PID})"
    exit 0
  fi
  sleep 0.1
done

echo "ERROR: A2A Forge server did not become ready. Logs:" >&2
cat "$LOG" >&2
exit 1
