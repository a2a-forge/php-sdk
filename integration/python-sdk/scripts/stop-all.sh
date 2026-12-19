#!/usr/bin/env bash
# Stop all A2A interop test servers.
set -euo pipefail

for pidfile in /tmp/a2a-forge-server-*.pid /tmp/a2a-python-sdk-server-*.pid; do
  [ -f "$pidfile" ] || continue
  pid=$(cat "$pidfile")
  if kill -0 "$pid" 2>/dev/null; then
    echo "Stopping PID ${pid}..."
    kill "$pid" 2>/dev/null || true
    # Wait up to 3 seconds
    for i in $(seq 1 30); do
      if ! kill -0 "$pid" 2>/dev/null; then
        break
      fi
      sleep 0.1
    done
    if kill -0 "$pid" 2>/dev/null; then
      kill -9 "$pid" 2>/dev/null || true
    fi
  fi
  rm -f "$pidfile"
done

# Also kill any remaining uvicorn/php processes on our ports
pkill -f "uvicorn app:create_app" 2>/dev/null || true
pkill -f "router.php" 2>/dev/null || true

echo "All interop servers stopped."
