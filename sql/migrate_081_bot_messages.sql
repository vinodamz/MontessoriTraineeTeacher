-- ============================================================================
-- migrate_081_bot_messages.sql
--
-- WhatsApp bot transcript + staff control, for crm/bot_chats.php.
--
--   crm_bot_messages   every message in a bot conversation, both directions
--                      (parent → school and bot → parent), posted by the n8n
--                      LGBot workflow to crm/bot_message.php. Bot messages that
--                      look like a promise (a day, a time, "confirmed",
--                      "booked", a discount…) are flagged for staff review.
--
--   inquiry_families.bot_paused_at / bot_paused_by
--                      staff switched the bot off for this parent; n8n stops
--                      replying automatically and staff answer themselves.
--
-- Idempotent — guarded on information_schema.
-- ============================================================================

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS pr_lg_bot_messages;
DELIMITER //
CREATE PROCEDURE pr_lg_bot_messages()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.tables
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='crm_bot_messages') THEN
        CREATE TABLE crm_bot_messages (
            id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
            family_id      INT UNSIGNED NULL,
            phone          VARCHAR(20)  NOT NULL,
            phone_last10   CHAR(10)     NOT NULL,
            contact_name   VARCHAR(160) NULL,
            direction      ENUM('in','out') NOT NULL,
            kind           VARCHAR(30)  NOT NULL DEFAULT 'text',
            source_node    VARCHAR(80)  NULL,
            body           TEXT         NOT NULL,
            wa_message_id  VARCHAR(120) NULL,
            flag_reason    VARCHAR(200) NULL,
            reviewed_at    DATETIME     NULL,
            reviewed_by    INT UNSIGNED NULL,
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_bm_wa_msg (wa_message_id),
            KEY idx_bm_phone_when (phone_last10, created_at),
            KEY idx_bm_family (family_id),
            KEY idx_bm_flag (flag_reason(20), reviewed_at),
            KEY idx_bm_when (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inquiry_families'
          AND COLUMN_NAME='bot_paused_at') THEN
        ALTER TABLE inquiry_families
            ADD COLUMN bot_paused_at DATETIME NULL,
            ADD COLUMN bot_paused_by INT UNSIGNED NULL;
    END IF;
END //
DELIMITER ;
CALL pr_lg_bot_messages();
DROP PROCEDURE pr_lg_bot_messages;
