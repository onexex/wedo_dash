-- ============================================================================
-- Migration: Door Control > Settings tab (door.php, includes/door-lib.php)
--
-- The biometric's address, port, Comm Key, unlock time and name can be changed
-- from WeDo instead of editing config.local.php on the server. That gets its
-- own access right, `doorset` — "Door device settings" (Access Rights >
-- Management), separate from `doorctl` (unlock the door, manage people).
--
-- NOBODY is granted it here: an admin switches it on per person. The person
-- also needs Door Control (`doorctl`), since the tab lives on that page.
--
-- The settings are NOT in the database (the Comm Key would end up in every
-- backup): they are saved on the server in uploads/door/settings.php. Until
-- someone saves them, the 'door' entry of config.local.php is still used.
--
-- Needs sql/2026-11-11-add-door-control.sql first. Run ONCE per environment
-- (local, staging, production), BEFORE deploying the code. The ALTER fails on
-- a second run. Until it runs the Settings tab stays hidden for everyone.
-- Convention: accessrights values -> 2 = ON (granted), 1 = OFF (blocked).
-- ============================================================================

ALTER TABLE accessrights
  ADD COLUMN doorset INT(11) NOT NULL DEFAULT 1;

-- Verify:
-- SELECT doorset, COUNT(*) FROM accessrights GROUP BY doorset;   -- all 1
--
-- Grant one person (or use Access Rights > Management):
-- UPDATE accessrights SET doorset = 2
--  WHERE EmpID = (SELECT EmpID FROM empdetails WHERE EmpUN = '<username>');
--
-- Who changed the settings:
-- SELECT EmpID, Detail, IP, CreatedAt FROM door_log WHERE Action = 'settings' ORDER BY id DESC;
