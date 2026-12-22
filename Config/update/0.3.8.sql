SET FOREIGN_KEY_CHECKS = 0;

-- automatic runs of cart_abandoned_relaunch / welcome_new_customer
-- never carry an admin_id (AgentRunQueue::enqueue() populates none for
-- trigger-fired runs), so stageCustomerEmail() must be able to persist a
-- staged change without one.
ALTER TABLE `agent_staged_change` MODIFY `admin_id` INTEGER NULL;

-- "Messages envoyés" panes need a content excerpt per message,
-- which agent_outbound_message did not carry until now.
-- MySQL has no `ADD COLUMN IF NOT EXISTS`: each change is run only when information_schema says it is missing.
SET @commerceagents_ddl = IF(
    NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'agent_outbound_message' AND `COLUMN_NAME` = 'body_excerpt'),
    'ALTER TABLE `agent_outbound_message` ADD COLUMN `body_excerpt` VARCHAR(500) NULL AFTER `business_reference`',
    'DO 0'
);
PREPARE `commerceagents_ddl_statement` FROM @commerceagents_ddl;
EXECUTE `commerceagents_ddl_statement`;
DEALLOCATE PREPARE `commerceagents_ddl_statement`;

SET FOREIGN_KEY_CHECKS = 1;
