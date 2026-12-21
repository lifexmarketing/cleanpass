-- Adds notified_at to a database created from the original v2 schema.
-- Run once: npm run db:migrate   (or db:migrate:local)
ALTER TABLE entries ADD COLUMN notified_at TEXT;
