-- One-time cleanup of entries stored before plugin 2.4. Applies the rules in src/trim.js to what is already here.
-- Deploy the Worker first, so nothing untrimmed arrives afterwards. Safe to run again. It can't be undone.
UPDATE entries SET from_ad = 1 WHERE
  source_url LIKE '%gclid=_%' OR source_url LIKE '%gbraid=_%' OR source_url LIKE '%wbraid=_%' OR source_url LIKE '%msclkid=_%'
  OR EXISTS (SELECT 1 FROM json_each(entries.fields_json) f
    WHERE lower(trim(json_extract(f.value, '$.label'))) IN ('gclid','gbraid','wbraid','msclkid') AND trim(json_extract(f.value, '$.value')) != '');
UPDATE entries SET
  user_agent = NULL,
  source_url = CASE WHEN instr(source_url, '?') > 0 THEN substr(source_url, 1, instr(source_url, '?') - 1) ELSE source_url END,
  fields_json = (SELECT json_group_array(json(f.value)) FROM json_each(entries.fields_json) f
    WHERE json_extract(f.value, '$.type') NOT IN ('hidden','fileupload','post_image','signature')
      AND lower(trim(json_extract(f.value, '$.label'))) NOT IN ('gclid','gbraid','wbraid','msclkid')),
  notes_json = (SELECT json_group_array(json(n.value)) FROM json_each(entries.notes_json) n
    WHERE json_extract(n.value, '$.type') != 'notification');
UPDATE entries SET source_url = substr(source_url, 1, instr(source_url, '#') - 1) WHERE instr(source_url, '#') > 0;
UPDATE entries SET fields_json = '[]', notes_json = '[]', source_url = NULL, ip = NULL, email_domain = NULL, verdict_reason = NULL
WHERE gf_status = 'deleted';
