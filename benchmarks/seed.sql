-- Run only in a migrated, dedicated pricealert_benchmark database.
-- psql -d pricealert_benchmark -v ON_ERROR_STOP=1 -f benchmarks/seed.sql
DO $$
BEGIN
    IF current_database() <> 'pricealert_benchmark' THEN
        RAISE EXCEPTION 'Use the dedicated pricealert_benchmark database';
    END IF;

    TRUNCATE alerts, alert_outbox RESTART IDENTITY;

    INSERT INTO users (id, name, email, password)
    SELECT n, 'Benchmark user ' || n,
           CASE WHEN n = 1 THEN 'test@example.com' ELSE 'benchmark-' || n || '@example.com' END,
           'disabled'
    FROM generate_series(1, 100000) AS users(n)
    ON CONFLICT (id) DO NOTHING;

    -- 100,000 users x 20 alerts. Five active alerts per Toman in either direction.
    INSERT INTO alerts (user_id, direction, target_price, expires_at, created_at, updated_at)
    SELECT (n - 1) % 100000 + 1,
           CASE WHEN side = 1 THEN 'up' ELSE 'down' END,
           25000000 + side * ((n + 4) / 5),
           CASE WHEN n > 950000 THEN TIMESTAMP '2020-01-01' END,
           CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
    FROM generate_series(1, 1000000) AS series(n)
    CROSS JOIN (VALUES (1), (-1)) AS directions(side);
END $$;

ANALYZE alerts;
ANALYZE alert_outbox;
