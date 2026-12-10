-- ============================================================================
-- Migration: Door Control > Restart device (door.php, includes/door-lib.php)
--
-- Restarting the office biometric from WeDo gets its own access right,
-- `doorrst` — "Restart door device" (Access Rights > Management), separate
-- from `doorctl` (unlock the door, manage enrolled people). While the device
-- restarts nobody can scan a fingerprint for about a minute, so not everyone
-- who may unlock the door should be able to do it.
--
-- NOBODY is granted it here: an admin switches it on per person. The person
-- also needs Door Control (`doorctl`), since the button lives on that page.
--
-- Needs sql/2026-11-11-add-door-control.sql first. Run ONCE per environment
-- (local, staging, production), BEFORE deploying the code. The ALTER fails on
-- a second run. Until it runs the Restart button stays hidden for everyone.
-- Convention: accessrights values -> 2 = ON (granted), 1 = OFF (blocked).
-- ============================================================================

ALTER TABLE accessrights
  ADD COLUMN doorrst INT(11) NOT NULL DEFAULT 1;

-- Verify:
-- SELECT doorrst, COUNT(*) FROM accessrights GROUP BY doorrst;   -- all 1
--
-- Grant one person (or use Access Rights > Management):
-- UPDATE accessrights SET doorrst = 2
--  WHERE EmpID = (SELECT EmpID FROM empdetails WHERE EmpUN = '<username>');
--
-- Who restarted the device:
-- SELECT EmpID, Result, Detail, IP, CreatedAt FROM door_log WHERE Action = 'restart' ORDER BY id DESC;
