#!/usr/bin/env bash
# Send a signed test webhook to EventGate.
#
# Usage: bash scripts/send-webhook.sh <source-uuid> [secret] [idempotency-key] [base-url]
#   secret           defaults to "topsecret"
#   idempotency-key  defaults to a unique value, so each run creates a new event;
#                    pass the same key twice to test duplicate detection
#   base-url         defaults to http://localhost:8081
set -euo pipefail

SOURCE_ID="${1:?Usage: bash $0 <source-uuid> [secret] [idempotency-key] [base-url]}"
SECRET="${2:-topsecret}"
KEY="${3:-evt_$(date +%s)}"
BASE_URL="${4:-http://localhost:8081}"

BODY="{\"type\":\"invoice.paid\",\"id\":\"$KEY\"}"
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | sed 's/^.* //')

curl -sS -i -X POST "$BASE_URL/api/v1/ingest/$SOURCE_ID" \
  -H "Content-Type: application/json" \
  -H "X-Hub-Signature-256: sha256=$SIG" \
  -H "Idempotency-Key: $KEY" \
  -d "$BODY"
echo