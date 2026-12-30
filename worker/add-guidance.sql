-- One-time change for databases made before the Guidance page (December 2026).
-- Run once, before deploying: npx wrangler d1 execute cleanpass --remote --file add-guidance.sql
CREATE TABLE IF NOT EXISTS guidance (
  id    INTEGER PRIMARY KEY CHECK (id = 1),
  text  TEXT NOT NULL,
  by    TEXT,
  at    TEXT
);
