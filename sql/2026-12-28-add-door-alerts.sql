-- ============================================================================
-- Migration: Door Control > Alerts tab (door.php, includes/door-alert-lib.php)
--
-- When the office biometric cannot be reached, or rejects WeDo's Comm Key, the
-- people chosen on the Alerts tab get a notification on their phone (WeDo app),
-- and another one when it works again.
--
--   door_alert_people   who is notified; nobody until someone is chosen there
--   door_alert_state    one row: how the device was at the last check
--
-- No new access right: the tab is for people with "Door device settings"
-- (`doorset`, sql/2026-12-28-add-door-settings.sql). The people notified need
-- no door right at all, only the WeDo app on their phone.
--
-- Safe to run more than once. Needed on local, staging and production, BEFORE
-- deploying the code. Until it runs the Alerts tab stays hidden and nothing is
-- checked or sent. Then add the cron job in tools/door-check.md.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `door_alert_people` (
  `EmpID`   VARCHAR(50) NOT NULL,                  -- who is notified
  `AddedBy` VARCHAR(50) NOT NULL,
  `AddedAt` DATETIME    NOT NULL,                  -- Manila time
  PRIMARY KEY (`EmpID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `door_alert_state` (
  `id`        TINYINT(4)  NOT NULL,                -- always 1
  `State`     VARCHAR(10) NOT NULL,                -- online | offline | auth (Comm Key rejected)
  `Since`     DATETIME    NOT NULL,                -- working / not working since (first check that saw it)
  `CheckedAt` DATETIME    NOT NULL,
  `AlertedAt` DATETIME    NULL,                    -- last alert about the current outage, NULL = none sent
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verify:
-- SHOW TABLES LIKE 'door_alert_%';
--
-- Alerts sent:
-- SELECT Detail, CreatedAt FROM door_log WHERE Action = 'alert' ORDER BY id DESC;
