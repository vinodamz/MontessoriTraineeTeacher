-- ============================================================================
-- migrate_083_staff_holidays_absence_leave.sql
--
-- Absence on a working day with no leave applied is taken as leave.
--
--   staff_holidays          — the school's holidays for staff, one row per
--                             date. Together with the weekly off days
--                             (app setting staff_weekly_off, weekday numbers
--                             0 = Sunday … 6 = Saturday) this is the staff
--                             calendar: every other day is a working day.
--
--   leave_type 'absent'     — "Absent, no leave applied". Written by the app,
--                             already approved, for a working day marked
--                             Absent (and, if staff_absence_count_unmarked is
--                             1, a working day with no attendance at all)
--                             that no leave request covers. It draws on the
--                             balance like any paid leave; beyond the balance
--                             it is loss of pay on the payslip.
--
--   staff_absence_leave_start — first day the rule applies, so absences on
--                             payslips already issued are not reworked.
--
--   staff_payslips.absent_leave_days — how many of the month's leave days
--                             were absences with no leave applied, so an
--                             issued slip can still say so.
--
-- Idempotent.
-- ============================================================================

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS pr_lg_staff_holidays;
DELIMITER //
CREATE PROCEDURE pr_lg_staff_holidays()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.tables
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_holidays') THEN
        CREATE TABLE staff_holidays (
            holiday_date DATE         NOT NULL,
            name         VARCHAR(120) NOT NULL,
            created_by   INT UNSIGNED NULL,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (holiday_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_leave_requests'
                     AND COLUMN_NAME = 'leave_type'
                     AND COLUMN_TYPE LIKE '%''absent''%') THEN
        ALTER TABLE staff_leave_requests
            MODIFY COLUMN leave_type ENUM('casual','sick','earned','unpaid','other','absent')
                NOT NULL DEFAULT 'casual';
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_payslips')
       AND NOT EXISTS (SELECT 1 FROM information_schema.columns
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_payslips'
                         AND COLUMN_NAME = 'absent_leave_days') THEN
        ALTER TABLE staff_payslips ADD COLUMN absent_leave_days DECIMAL(6,2) NULL;
    END IF;

    INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES
        ('staff_weekly_off', '0'),
        ('staff_absence_count_unmarked', '0'),
        ('staff_absence_leave_start', DATE_FORMAT(CURDATE(), '%Y-%m-01'));
END //
DELIMITER ;
CALL pr_lg_staff_holidays();
DROP PROCEDURE pr_lg_staff_holidays;
