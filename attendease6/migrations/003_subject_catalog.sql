-- Adds a first-class subject catalog while retaining existing class records.
-- Run after 002_workflows.sql. Existing class titles and attendance remain intact.
CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(64) NOT NULL PRIMARY KEY,
  applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS subjects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject_code VARCHAR(24) NOT NULL UNIQUE,
  subject_name VARCHAR(140) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_subject_name (subject_name)
) ENGINE=InnoDB;

DELIMITER //
DROP PROCEDURE IF EXISTS migrate_attendease_subjects_003//
CREATE PROCEDURE migrate_attendease_subjects_003()
BEGIN
  IF NOT EXISTS (SELECT 1 FROM schema_migrations WHERE version='003_subject_catalog') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='classes' AND column_name='subject_id') THEN
      ALTER TABLE classes ADD COLUMN subject_id INT UNSIGNED NULL AFTER class_code;
    END IF;

    INSERT IGNORE INTO subjects (subject_code,subject_name)
      SELECT class_code,subject_name FROM classes ORDER BY id;
    UPDATE classes c JOIN subjects s ON s.subject_code=c.class_code SET c.subject_id=s.id WHERE c.subject_id IS NULL;

    IF NOT EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema=DATABASE() AND table_name='classes' AND constraint_name='fk_classes_subject') THEN
      ALTER TABLE classes ADD CONSTRAINT fk_classes_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE RESTRICT;
    END IF;
    ALTER TABLE classes MODIFY subject_id INT UNSIGNED NOT NULL;

    INSERT INTO schema_migrations(version) VALUES ('003_subject_catalog');
  END IF;
END//
CALL migrate_attendease_subjects_003()//
DROP PROCEDURE migrate_attendease_subjects_003//
DELIMITER ;
