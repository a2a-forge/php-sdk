#!/usr/bin/env bash
# Start the official A2A Python SDK server for Part 4 tests.
#
# Usage: ./scripts/start-python-server.sh [port]
#
# The server listens on http://127.0.0.1:<port> and serves:
#   GET  /.well-known/agent-card.json   (Agent Card discovery)
#   POST /a2a                          (JSON-RPC endpoint)
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"

PORT="${1:-8099}"

LOG="/tmp/a2a-python-sdk-server-${PORT}.log"
PIDFILE="/tmp/a2a-python-sdk-server-${PORT}.pid"

echo "Starting A2A Python SDK server on port ${PORT}..."
echo "  Log: ${LOG}"

cd "${REPO_ROOT}/integration/python-sdk/python/server"

# Ensure the SDK is importable
export PYTHONPATH="${REPO_ROOT}/integration/python-sdk/python:${PYTHONPATH:-}"

python3 -m uvicorn app:create_app --factory --host 127.0.0.1 --port "${PORT}" >"$LOG" 2>&1 &

SERVER_PID=$!
echo "${SERVER_PID}" > "${PIDFILE}"

# Wait for the server to become ready
for i in $(seq 1 50); do
  if curl -sf "http://127.0.0.1:${PORT}/.well-known/agent-card.json" >/dev/null 2>&1; then
    echo "A2A Python SDK server ready on port ${PORT} (PID ${SERVER_PID})"
    exit 0
  fi
  sleep 0.1
done

echo "ERROR: A2A Python SDK server did not become ready. Logs:" >&2
cat "$LOG" >&2
exit 1
