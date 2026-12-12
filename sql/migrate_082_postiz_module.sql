-- ============================================================================
-- migrate_082_postiz_module.sql
--
-- Adds the `postiz` module flag: Postiz, the self-hosted social media
-- scheduler (runs on the school's Mac mini). Shown as "Social media" under
-- Operations for admins and anyone granted the module on /admin.php.
-- Its address and Public API key live in app_settings.postiz_url and
-- postiz_api_key (set on /admin.php). /postiz/index.php is a native page
-- that talks to Postiz's API, so staff never sign in to Postiz.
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

    INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('postiz_url', ''), ('postiz_api_key', '');
    -- The school's Postiz on Railway (caring-heart). Only fills a blank value,
    -- so an address an admin set on /admin.php is never overwritten.
    UPDATE app_settings SET setting_value = 'https://postiz-production-c257f849.up.railway.app'
     WHERE setting_key = 'postiz_url' AND (setting_value IS NULL OR setting_value = '');
END //
DELIMITER ;
CALL pr_lg_postiz_module();
DROP PROCEDURE pr_lg_postiz_module;
