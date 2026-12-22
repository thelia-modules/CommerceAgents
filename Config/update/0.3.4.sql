SET FOREIGN_KEY_CHECKS = 0;

-- MySQL has no `ADD COLUMN IF NOT EXISTS`: each change is run only when information_schema says it is missing.
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_definition' AND `COLUMN_NAME` = 'preset_code'),
    'ALTER TABLE `agent_definition` ADD COLUMN `preset_code` VARCHAR(60) NULL AFTER `consecutive_failures`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

CREATE TABLE IF NOT EXISTS `agent_memory`
(
    `id` INTEGER NOT NULL AUTO_INCREMENT,
    `agent_definition_id` INTEGER NOT NULL,
    `content` LONGTEXT NOT NULL,
    `source` VARCHAR(20) DEFAULT 'manual' NOT NULL,
    `enabled` TINYINT DEFAULT 1 NOT NULL,
    `created_at` TIMESTAMP NULL,
    `updated_at` TIMESTAMP NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_agent_memory_definition` (`agent_definition_id`),
    CONSTRAINT `fk_agent_memory_definition`
        FOREIGN KEY (`agent_definition_id`)
        REFERENCES `agent_definition` (`id`)
        ON DELETE CASCADE
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;
