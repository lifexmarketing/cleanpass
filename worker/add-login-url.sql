-- One-time change for databases made before plugin 2.7.2 (December 2026): where a site's login page is, if it was moved.
-- Run once: npx wrangler d1 execute cleanpass --remote --file add-login-url.sql
ALTER TABLE sites ADD COLUMN login_url TEXT;
