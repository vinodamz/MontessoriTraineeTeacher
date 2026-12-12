-- migrate_082_teacher_application_tag.sql
-- Adds the "Teacher application" CRM tag. Families carrying it are job
-- applicants rather than parents, so the Admissions board leaves them out.
-- Idempotent: INSERT IGNORE on the unique tag name.
INSERT IGNORE INTO crm_tags (name, color, display_order) VALUES ('Teacher application', '#7c3aed', 900);
