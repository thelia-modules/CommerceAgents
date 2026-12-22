SET FOREIGN_KEY_CHECKS = 0;

-- MySQL has no `ADD COLUMN IF NOT EXISTS`: each change is run only when information_schema says it is missing.
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_staged_change' AND `COLUMN_NAME` = 'agent_definition_id'),
    'ALTER TABLE `agent_staged_change` ADD COLUMN `agent_definition_id` INTEGER NULL AFTER `conversation_id`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_staged_change' AND `INDEX_NAME` = 'idx_agent_staged_change_definition'),
    'ALTER TABLE `agent_staged_change` ADD INDEX `idx_agent_staged_change_definition` (`agent_definition_id`)',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_staged_change' AND `CONSTRAINT_NAME` = 'fk_agent_staged_change_definition'),
    'ALTER TABLE `agent_staged_change` ADD CONSTRAINT `fk_agent_staged_change_definition` FOREIGN KEY (`agent_definition_id`) REFERENCES `agent_definition` (`id`) ON DELETE SET NULL',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

SET FOREIGN_KEY_CHECKS = 1;
