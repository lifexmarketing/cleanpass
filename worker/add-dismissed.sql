-- One-time change for databases made before site suggestions (December 2026): the ones somebody dismissed.
-- Run once, before deploying: npx wrangler d1 execute cleanpass --remote --file add-dismissed.sql
CREATE TABLE IF NOT EXISTS dismissed (
  key   TEXT PRIMARY KEY,  -- kind|site|detail
  site  TEXT    NOT NULL,
  n     INTEGER NOT NULL,  -- how many entries were behind it; it returns at twice that
  by    TEXT,
  at    TEXT
);
