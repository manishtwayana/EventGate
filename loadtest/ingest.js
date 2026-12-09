// k6 load test for the webhook ingest endpoint.
//
//   bash loadtest/run.sh <source-id> [requests-per-second] [hold-duration]
//
// It offers a fixed arrival rate (an open model), which shows how latency behaves as load
// rises. If the gateway cannot keep up, k6 reports "dropped_iterations" instead of silently
// slowing down, so the highest rate with zero dropped iterations is the sustainable throughput.

import http from 'k6/http';
import crypto from 'k6/crypto';
import { check } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://localhost:8081';
const SOURCE_ID = __ENV.SOURCE_ID;
const SECRET = __ENV.SECRET || '';
const RATE = Number(__ENV.RATE || 200);
const HOLD = __ENV.DURATION || '60s';

if (!SOURCE_ID) {
    throw new Error('SOURCE_ID is required');
}

export const options = {
    scenarios: {
        ingest: {
            executor: 'ramping-arrival-rate',
            startRate: 10,
            timeUnit: '1s',
            preAllocatedVUs: 50,
            maxVUs: 400,
            stages: [
                { target: RATE, duration: '20s' }, // ramp up
                { target: RATE, duration: HOLD }, // hold
                { target: 0, duration: '5s' }, // ramp down
            ],
        },
    },
    thresholds: {
        http_req_failed: ['rate<0.01'],
        http_req_duration: ['p(95)<250', 'p(99)<500'],
        checks: ['rate>0.99'],
        dropped_iterations: ['count==0'],
    },
};

export default function () {
    // unique per request: the idempotency key must never collide
    const id = `${__VU}-${__ITER}-${Date.now()}`;

    const body = JSON.stringify({
        type: 'load.test',
        id,
        amount: Math.floor(Math.random() * 10000),
        customer: { id: `cus_${__VU}`, plan: 'pro' },
    });

    const headers = {
        'Content-Type': 'application/json',
        'Idempotency-Key': `lt-${id}`,
    };

    if (SECRET) {
        headers['X-Hub-Signature-256'] =
            'sha256=' + crypto.hmac('sha256', SECRET, body, 'hex');
    }

    const response = http.post(`${BASE_URL}/api/v1/ingest/${SOURCE_ID}`, body, {
        headers,
        tags: { name: 'ingest' },
    });

    check(response, { 'accepted (202)': (r) => r.status === 202 });
}
