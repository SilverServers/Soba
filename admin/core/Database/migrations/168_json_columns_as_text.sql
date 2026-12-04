-- Migration 168: a JSON column holds its text as it was written, on MySQL as
-- on MariaDB.
--
-- MariaDB's JSON is text: LONGTEXT in utf8mb4_bin with a JSON_VALID check, so
-- what is written is what comes back. MySQL's JSON is a type of its own, kept
-- in a binary form and given back rebuilt: an object's keys sorted by length,
-- its spacing changed. A select field's choices, written Small, Medium, large,
-- came back Small, large, Medium, and a submission's answers lost the order
-- of its form.
--
-- So on MySQL each column the migrations before this one made as JSON becomes
-- the column MariaDB makes for it: LONGTEXT in utf8mb4_bin, NULL or NOT NULL
-- as it was, with the same JSON_VALID check. The statements find the columns
-- by their type, so on MariaDB, where none reports the type json, each one
-- changes nothing. A JSON column added after this file is written as text in
-- the first place.

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE content_types ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_types' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE documents ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE field_group_fields ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'field_group_fields' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE field_groups ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'field_groups' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE form_submissions ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'form_submissions' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE forms ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'forms' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE galleries ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'galleries' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE menu_items ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'menu_items' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE menu_locations ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'menu_locations' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE product_variations ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_variations' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE rental_lines ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rental_lines' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;

SET @to_text = (SELECT IF(COUNT(*) = 0, 'DO 0', CONCAT('ALTER TABLE taxonomies ', GROUP_CONCAT('MODIFY `', COLUMN_NAME, '` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin ', IF(IS_NULLABLE = 'YES', 'NULL DEFAULT NULL', 'NOT NULL'), ' CHECK (JSON_VALID(`', COLUMN_NAME, '`))' ORDER BY ORDINAL_POSITION SEPARATOR ', ')))
    FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'taxonomies' AND DATA_TYPE = 'json');
PREPARE to_text FROM @to_text;
EXECUTE to_text;
DEALLOCATE PREPARE to_text;
