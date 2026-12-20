-- Clears from a copy of the live database whatever could sign someone in, or have a site
-- run on the copy write to a real person. `task db:pull` runs it on the host, on a snapshot,
-- before anything is downloaded, in one transaction with foreign keys off. What people
-- wrote is kept: readings, notes, spreads and messages.
--
-- A migration that adds such a column adds it here too. BlankLiveCopyTest runs this file on
-- a migrated database and fails over a column it misses.

-- Sign-in sessions, the emailed activation and reset links, and passkeys.
DELETE FROM sessions;
DELETE FROM user_tokens;
DELETE FROM user_passkeys;

-- The plugin's account tokens and draw keys, with the codes they are exchanged for.
DELETE FROM plugin_tokens;
DELETE FROM plugin_auth_codes;
DELETE FROM plugin_draw_keys;

-- '' is how an account without a password is stored. The site emails accounts, so each
-- address becomes one that can't receive mail.
UPDATE users
SET password_hash = '',
    google_id     = NULL,
    email         = 'user-' || user_id || '@example.invalid';

-- A reading with a password still asks for one, and no password opens it.
UPDATE readings SET password_hash = '!' WHERE password_hash IS NOT NULL;

UPDATE contacts SET email = 'contact-' || contact_id || '@example.invalid';
