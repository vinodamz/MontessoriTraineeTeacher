-- ============================================================================
-- migrate_082_postiz_module.sql
--
-- Adds the `postiz` module flag: Postiz, the self-hosted social media
-- scheduler (runs on the school's Mac mini). Shown as "Social media" under
-- Operations for admins and anyone granted the module on /admin.php.
-- Its address lives in app_settings.postiz_url (set on /admin.php).
--
-- Idempotent — information_schema guard + INSERT IGNORE.
-- ============================================================================

SET NAMES utf8mb4;
SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS pr_lg_postiz_module;
DELIMITER //
CREATE PROCEDURE pr_lg_postiz_module()
BEGIN
    -- MODIFY replaces the SET definition, so every existing value is re-listed.
    IF (
        SELECT LOCATE('''postiz''', COLUMN_TYPE) = 0
        FROM information_schema.columns
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'modules'
    ) THEN
        ALTER TABLE users MODIFY COLUMN modules
            SET('tasks','montessori','students','crm','recruitment','staff',
                'expenses','fees','logbook','inventory','materials','wacrm','n8n',
                'postiz','daycare','plans','transport')
            NOT NULL DEFAULT '';
    END IF;

    INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('postiz_url', '');
END //
DELIMITER ;
CALL pr_lg_postiz_module();
DROP PROCEDURE pr_lg_postiz_module;
