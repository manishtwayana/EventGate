#!/usr/bin/env bash
# Run the k6 ingest load test in Docker (no k6 install needed).
#
# Usage: bash loadtest/run.sh <source-id> [requests-per-second] [hold-duration]
#   e.g. bash loadtest/run.sh 1b2c3d4e-... 200 60s
#
# Environment: SECRET (default loadtest-secret-123), BASE_URL (default http://localhost:8081)
set -euo pipefail
cd "$(dirname "$0")/.."

SOURCE_ID="${1:?Usage: bash loadtest/run.sh <source-id> [requests-per-second] [hold-duration]}"
RATE="${2:-200}"
DURATION="${3:-60s}"

mkdir -p loadtest/results

# --network host lets the container reach http://localhost:8081 (Linux)
docker run --rm -i --network host \
  --user "$(id -u):$(id -g)" \
  -v "$PWD/loadtest:/loadtest" \
  -e BASE_URL="${BASE_URL:-http://localhost:8081}" \
  -e SOURCE_ID="$SOURCE_ID" \
  -e SECRET="${SECRET-loadtest-secret-123}" \
  -e RATE="$RATE" \
  -e DURATION="$DURATION" \
  grafana/k6:latest run \
  --summary-export="/loadtest/results/ingest-${RATE}rps.json" \
  /loadtest/ingest.js
