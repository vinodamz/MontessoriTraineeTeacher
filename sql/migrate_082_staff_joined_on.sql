-- ============================================================================
-- migrate_082_staff_joined_on.sql
--
-- Leave is earned from the month a person joined, including that month:
-- join in January and you have 1 day in January, 2 in February, and so on.
--
-- Until now the only "joining date" was the day the login was created
-- (users.created_at), which for most staff is when the app was set up, not
-- when they started work. staff_profiles.joined_on is the real date, set by
-- an admin on the Leave balances page. When it is empty the login date is
-- still used.
--
-- staff_leave_recalc_backup keeps what a "recalculate from joining dates"
-- run replaced (the opening balances it removed and the monthly credits it
-- added), so the run can be undone from the same page.
--
-- Idempotent.
-- ============================================================================

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS pr_lg_staff_joined_on;
DELIMITER //
CREATE PROCEDURE pr_lg_staff_joined_on()
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_profiles') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_profiles'
                         AND COLUMN_NAME = 'joined_on') THEN
            ALTER TABLE staff_profiles ADD COLUMN joined_on DATE NULL AFTER user_id;
        END IF;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_leave_recalc_backup') THEN
        CREATE TABLE staff_leave_recalc_backup (
            id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
            run_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            run_by     INT UNSIGNED NULL,
            payload    MEDIUMTEXT   NOT NULL,
            undone_at  DATETIME     NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    END IF;
END //
DELIMITER ;
CALL pr_lg_staff_joined_on();
DROP PROCEDURE pr_lg_staff_joined_on;
