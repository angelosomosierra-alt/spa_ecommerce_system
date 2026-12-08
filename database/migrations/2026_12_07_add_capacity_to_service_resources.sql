-- A room holds 2 people at once (Room 1-4; "Couples Room" is one of these by
-- another name) -- even across two separate bookings/customers, not just 2
-- people sharing one appointment. Chairs and head spa stations hold 1.
-- Self-heals via ensure_service_resources_capacity_column() in config.php,
-- so this migration is only needed to backfill the capacity=2 rows on an
-- existing database (a fresh column defaults every row to 1).
ALTER TABLE service_resources ADD COLUMN IF NOT EXISTS capacity INT NOT NULL DEFAULT 1;
UPDATE service_resources SET capacity = 2 WHERE type = 'room';
