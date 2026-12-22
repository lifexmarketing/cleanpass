-- One-time change for databases made before the Insights page (December 2026): keep which filters caught an entry.
-- Run once: npx wrangler d1 execute cleanpass --remote --file add-caught-by.sql
ALTER TABLE entries ADD COLUMN caught_by TEXT;
UPDATE entries SET caught_by = (
  SELECT json_group_array(name) FROM (
    SELECT DISTINCT CASE lower(replace(json_extract(n.value, '$.by'), ' Spam Filter', ''))
        WHEN 'cleantalk' THEN 'CleanTalk' WHEN 'breakwater' THEN 'Breakwater' WHEN 'akismet' THEN 'Akismet'
        WHEN 'honeypot' THEN 'Gravity Forms honeypot' END AS name
    FROM json_each(entries.notes_json) n
    WHERE json_extract(n.value, '$.text') LIKE '%flagged as spam%' OR json_extract(n.value, '$.text') LIKE '%marked as spam%'
    ORDER BY name) WHERE name IS NOT NULL)
WHERE notes_json LIKE '%ed as spam%';
UPDATE entries SET caught_by = NULL WHERE caught_by = '[]';
