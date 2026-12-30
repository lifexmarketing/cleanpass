-- CleanPass: D1 schema (v2: every entry, per-site keys)

-- Every Gravity Forms entry from every site, spam or not.
CREATE TABLE IF NOT EXISTS entries (
  id              INTEGER PRIMARY KEY AUTOINCREMENT,
  site            TEXT    NOT NULL,                 -- normalized host, e.g. example.com
  entry_id        INTEGER NOT NULL,                 -- Gravity Forms entry ID on that site
  form_id         INTEGER NOT NULL,
  form_title      TEXT,
  submitted_at    TEXT,                             -- GF date_created (UTC, ISO 8601)
  received_at     TEXT    NOT NULL,                 -- when the Worker first stored it (UTC)
  updated_at      TEXT    NOT NULL,                 -- last ingest or status change (UTC)
  source_url      TEXT,                             -- without its query string
  from_ad         INTEGER NOT NULL DEFAULT 0,       -- 1 when an ad click brought them; the click ID isn't kept
  ip              TEXT,
  user_agent      TEXT,                             -- no longer collected
  email_domain    TEXT,                             -- domain of the first email field, for grouping
  fields_json     TEXT    NOT NULL DEFAULT '[]',    -- [{label, type, value, place?}]
  notes_json      TEXT    NOT NULL DEFAULT '[]',    -- GF entry notes (shows which tool flagged it)
  spam_tools      TEXT,                             -- JSON list of anti-spam tools active on the site at submission
  caught_by       TEXT,                             -- JSON list of filters whose notes say they flagged it; outlives the notes
  admin_url       TEXT,                             -- deep link to the entry in wp-admin
  initial_status  TEXT    NOT NULL,                 -- what the filters decided at submission: active | spam
  gf_status       TEXT    NOT NULL,                 -- live status on the site: active | spam | trash | deleted (contents erased)
  rescued_at      TEXT,                             -- set when someone clicks Not Spam on the site
  notified_at     TEXT,                             -- when CleanPass plugin sent the form's notifications after a rescue
  -- Claude's verdict. Written once by the review job, then only read.
  verdict         TEXT    NOT NULL DEFAULT 'pending', -- pending | junk | lead | unsure
  verdict_reason  TEXT,
  verdict_by      TEXT,                             -- rule name or model that decided it
  verdict_at      TEXT,
  review_attempts INTEGER NOT NULL DEFAULT 0,       -- replies from Claude that held no usable verdict
  -- A person looked at where Claude and the site disagree and left the entry where it was. It holds only while
  -- the entry still has this status, so a later change on the site can raise the question again.
  settled_status  TEXT,                             -- active | spam
  settled_by      TEXT,
  settled_at      TEXT,
  UNIQUE (site, entry_id)
);

CREATE INDEX IF NOT EXISTS idx_entries_verdict    ON entries (verdict, received_at);
CREATE INDEX IF NOT EXISTS idx_entries_verdict_at ON entries (verdict_at);
CREATE INDEX IF NOT EXISTS idx_entries_site       ON entries (site, submitted_at);
CREATE INDEX IF NOT EXISTS idx_entries_submitted  ON entries (submitted_at);
CREATE INDEX IF NOT EXISTS idx_entries_received   ON entries (received_at);
CREATE INDEX IF NOT EXISTS idx_entries_status     ON entries (gf_status, submitted_at);
CREATE INDEX IF NOT EXISTS idx_entries_initial    ON entries (initial_status, submitted_at);
CREATE INDEX IF NOT EXISTS idx_entries_ip         ON entries (ip);
CREATE INDEX IF NOT EXISTS idx_entries_email_dom  ON entries (email_domain);

-- One row per site. A site can send nothing until it has an active key.
CREATE TABLE IF NOT EXISTS sites (
  site               TEXT PRIMARY KEY,
  key_enc            TEXT,     -- the site's key, AES-GCM encrypted with the KEY_WRAP secret
  key_created_at     TEXT,
  revoked_at         TEXT,     -- set to shut the site off; cleared when a new key is issued
  first_seen_at      TEXT,
  last_seen_at       TEXT,
  last_heartbeat_at  TEXT,
  plugin_version     TEXT,
  gf_version         TEXT,
  spam_tools         TEXT,     -- JSON list of active anti-spam integrations
  entries_last_24h   INTEGER,  -- count reported by the site on its heartbeat
  spam_last_24h      INTEGER,
  unsent          INTEGER,  -- entries the site still could not deliver
  login_url          TEXT      -- the login page, only if a security plugin moved it
);

-- One row: when Claude's review last ran, and what stopped it, if anything.
CREATE TABLE IF NOT EXISTS review_state (
  id          INTEGER PRIMARY KEY CHECK (id = 1),
  last_run_at TEXT,
  last_error  TEXT
);

-- Suggestions on the Insights page that somebody dismissed.
CREATE TABLE IF NOT EXISTS dismissed (
  key   TEXT PRIMARY KEY,  -- kind|site|detail
  site  TEXT    NOT NULL,
  n     INTEGER NOT NULL,  -- how many entries were behind it; it returns at twice that
  by    TEXT,
  at    TEXT
);

-- One row: what the team wants Claude to know when it judges entries, on every site.
CREATE TABLE IF NOT EXISTS guidance (
  id    INTEGER PRIMARY KEY CHECK (id = 1),
  text  TEXT NOT NULL,
  by    TEXT,
  at    TEXT
);
