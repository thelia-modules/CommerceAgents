SET FOREIGN_KEY_CHECKS = 0;

-- MySQL has no `ADD COLUMN IF NOT EXISTS`: each change is run only when information_schema says it is missing.
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_conversation' AND `COLUMN_NAME` = 'proactive_prompt_count'),
    'ALTER TABLE `agent_conversation` ADD COLUMN `proactive_prompt_count` INTEGER DEFAULT 0 NOT NULL AFTER `locale`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_conversation' AND `COLUMN_NAME` = 'proactive_last_prompted_at'),
    'ALTER TABLE `agent_conversation` ADD COLUMN `proactive_last_prompted_at` TIMESTAMP NULL AFTER `proactive_prompt_count`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_conversation' AND `COLUMN_NAME` = 'proactive_dismissed'),
    'ALTER TABLE `agent_conversation` ADD COLUMN `proactive_dismissed` TINYINT DEFAULT 0 NOT NULL AFTER `proactive_last_prompted_at`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_conversation' AND `COLUMN_NAME` = 'proactive_scenarios'),
    'ALTER TABLE `agent_conversation` ADD COLUMN `proactive_scenarios` LONGTEXT NULL AFTER `proactive_dismissed`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

SET FOREIGN_KEY_CHECKS = 1;
