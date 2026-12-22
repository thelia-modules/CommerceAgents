-- 0.5.2: the agents already installed from the "Welcome new customers" preset get the conditions a new one has:
-- the run waits 30 minutes, then starts only for a customer on the newsletter list.
-- Only an agent that still says it comes from the preset and can write to customers is changed (without that
-- capability it only tells the merchant). What the trigger already holds is kept. Replayable: a trigger that has
-- the condition is left alone.
UPDATE `agent_trigger`
INNER JOIN `agent_definition` ON `agent_definition`.`id` = `agent_trigger`.`agent_definition_id`
INNER JOIN `agent_capability` ON `agent_capability`.`agent_definition_id` = `agent_definition`.`id`
    AND `agent_capability`.`capability` = 'customer.profile.read'
SET `agent_trigger`.`conditions` = IF(
    `agent_trigger`.`conditions` LIKE '{"%',
    CONCAT('{"requires_newsletter":true,"delay_minutes":30,', SUBSTRING(`agent_trigger`.`conditions`, 2)),
    '{"requires_newsletter":true,"delay_minutes":30}'
)
WHERE `agent_definition`.`preset_code` = 'welcome_new_customer'
  AND `agent_trigger`.`type` = 'event'
  AND `agent_trigger`.`event_name` = 'action.createCustomer'
  AND (`agent_trigger`.`conditions` IS NULL OR `agent_trigger`.`conditions` NOT LIKE '%"requires_newsletter"%');
