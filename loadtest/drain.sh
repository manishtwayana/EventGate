#!/usr/bin/env bash
# After a load test against the "With delivery" source: wait until every load-test event has
# been delivered (or has failed), then print how long the whole pipeline took.
#
# Usage: bash loadtest/drain.sh
set -euo pipefail
cd "$(dirname "$0")/.."

sql() {
  docker compose exec -T postgres psql -U "${DB_USERNAME:-eventgate}" -d "${DB_DATABASE:-eventgate}" -At -F ' ' -c "$1"
}

echo "Waiting for the queue to drain (Ctrl+C to stop)..."

while true; do
  read -r waiting total < <(sql "select count(*) filter (where status in ('pending','retrying')), count(*) from events where payload->>'type' = 'load.test';")
  echo "$(date +%T)  waiting: $waiting of $total"
  [ "$waiting" -eq 0 ] && break
  sleep 2
done

echo
echo "Summary (all load-test events):"
docker compose exec -T postgres psql -U "${DB_USERNAME:-eventgate}" -d "${DB_DATABASE:-eventgate}" -c "
select
  count(distinct e.id)                                         as events,
  count(distinct e.id) filter (where e.status = 'delivered')   as delivered,
  count(distinct e.id) filter (where e.status = 'failed')      as failed,
  round(extract(epoch from (max(a.attempted_at) - min(e.received_at)))::numeric, 1) as seconds_first_in_to_last_delivered,
  round((count(distinct e.id) / nullif(extract(epoch from (max(a.attempted_at) - min(e.received_at))), 0))::numeric, 1) as end_to_end_events_per_second
from events e
left join delivery_attempts a on a.event_id = e.id
where e.payload->>'type' = 'load.test';"
