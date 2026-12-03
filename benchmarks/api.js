// Target only the isolated benchmark app, with the scheduler stopped.
// BASE_URL=http://127.0.0.1:8000 RPS=10 DURATION=30s k6 run benchmarks/api.js
// Then run with RPS=50, 100, 200 and 500 separately (default duration 1m).
import http from 'k6/http';
import { check } from 'k6';

if (!__ENV.BASE_URL) throw new Error('Set BASE_URL to the benchmark app');
const url = __ENV.BASE_URL.replace(/\/$/, '') + '/api/alerts';
const rate = Number(__ENV.RPS || 50);
const headers = { Accept: 'application/json', 'Content-Type': 'application/json' };

export const options = {
    scenarios: {
        alerts: {
            executor: 'constant-arrival-rate',
            // Each iteration makes three requests, so rate is HTTP requests/second.
            rate, timeUnit: '3s', duration: __ENV.DURATION || '1m',
            preAllocatedVUs: 20, maxVUs: 100,
        },
    },
    summaryTrendStats: ['med', 'p(95)', 'p(99)'],
    thresholds: {
        checks: ['rate==1'],
        http_req_failed: ['rate==0'],
        dropped_iterations: ['count==0'],
        'http_req_duration{method:POST}': [],
        'http_req_duration{method:GET}': [],
        'http_req_duration{method:DELETE}': [],
    },
};

export default function () {
    const created = http.post(url, JSON.stringify({ target_price: 25_100_000 }), { headers });
    const id = created.status === 201 ? created.json('data.id') : null;
    if (!check(id, { 'created with ID': value => Number.isSafeInteger(value) && value > 0 })) return;

    const list = http.get(url, { headers });
    check(list, { 'listed alerts': res => res.status === 200 });

    // Delete only the alert created by this iteration.
    const deleted = http.del(`${url}/${id}`, null, { headers, tags: { name: 'DELETE /api/alerts/:id' } });
    check(deleted, { 'deleted own alert': res => res.status === 204 });
}
