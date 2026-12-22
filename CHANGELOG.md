# Changelog

Release notes of the `CommerceAgents` module. `README.md` describes how the module works; this file records what changed and when.

## 0.5.3 — no demo data on a shop in production by mistake

### Fixed

- `commerce-agents:demo-seed` writes made-up data (reviews, orders, coupons, prices, a newsletter subscription) and ran on any shop. In the `prod` environment it now stops before writing, says what it would write and exits with a failure code. `--force` runs it anyway.

## 0.5.2 — one reminder per abandoned cart, consent for the e-mails of the agents, quality gates

### Added

- An e-mail proposed by a scheduled or triggered agent carries an unsubscribe link, in the text and the HTML parts and in the `List-Unsubscribe` headers, in the language of the recipient. The link needs no sign-in: it opens a confirmation page (`/agent/unsubscribe/...`) whose button, or the one-click unsubscription of the mail program, takes the address off the newsletter list.

### Fixed

- A queued run is executed once. The cron, started every minute, and the back-office fallback could drain the queue at the same time: the model was paid twice, the same e-mail was proposed twice and the daily cap could be exceeded. One pass runs at a time now (`symfony/lock`), and each run is taken by a single executor in the database.
- The update of the module no longer fails on MySQL: the scripts 0.3.2, 0.3.3, 0.3.4 and 0.3.8 used `ADD COLUMN IF NOT EXISTS`, which only MariaDB knows (error 1064).
- Saving an agent keeps the triggers it already had. They were deleted and created again, which lost the link of the past runs to their trigger, restarted the daily cap, sent the stock alerts of the day a second time and could skip a scheduled run that was due.
- When the unsubscribe link cannot be built because the application has no secret, the error says so instead of blaming the address of the shop.
- The daily cap of an agent whose runs need the newsletter consent is applied when a run starts, and counts only the runs that reached the model. Accounts created without a subscription no longer keep a subscriber from being written to; a run over the cap ends as "Skipped: daily limit reached", without a call to a model.
- Saving an agent from its screen keeps the daily cap and the minimum cart amount of its triggers, which the screen does not show. A trigger unchecked then checked again starts from the defaults.
- The "Abandoned cart relaunch" agent proposes one e-mail per abandoned cart. It proposed a new one every day for as long as the cart stayed abandoned. Only the last reminder of a customer counts: the customer is reminded again when the cart no longer holds what that reminder was about (quantities and bundle components included), or when an order was placed since. A run that failed or was stopped by the budget before proposing anything is tried again the next day. Only the last cart a customer created is reminded, never the older ones left behind, and the carts the shop creates for the installments of a subscription do not count. A cart left untouched for more than 30 days past the delay of the agent is no longer reminded. After the update, a cart already chased by an earlier version can be proposed one last time, as can a cart that holds a bundle.
- A run whose process was stopped (deployment, memory) no longer stays "Running" for ever, its cart counted as chased. A pass closes as failed the running runs that have not moved for 6 hours, and an error right after a run is taken closes it at once. A run that ends after having been closed stays closed.
- Two shops of the same server no longer wait for each other: the name of the lock of a pass is specific to the installation.
- Deleting an agent while its runs are being executed no longer stops the pass: the next runs are executed.
- An agent with several triggers on the same event or schedule type keeps the conditions of each of them when it is saved from its screen.
- "Reset to preset" is offered only when the preset of the agent still exists. It emptied the mission of an agent made from no preset or from one since removed.
- The same agent is told when the cart was last changed. Its mission names a delay of 24 hours that it had no way to check, so it could end its run without proposing any e-mail.
- The chat of the storefront is on the page only when the configuration page of the module says the assistant is ready: it was shown without a connection, a model or a monthly budget, and could only reply that it was not available. A budget spent during the month still lets it show. With the shared page cache, the change shows once the cached pages expire.
- The answers of the chat when the AI refuses or fails, and the errors of the coupon and newsletter cards, are written in the language of the reader.

### Removed

- The "Stuck orders" and "Product sheet audit" presets, from the agent wizard and from the skills library. The agents have no tool that lists the orders, nor one that reads the descriptions of the products, so neither could do what it announced. An agent already created from one of them stays in place and can be edited, disabled or deleted.

### Changed

- An e-mail to a customer needs their newsletter subscription, unless an administrator asks for it in a chat of the back office or an MCP client does: every e-mail of a scheduled or triggered agent, service e-mails included, and a call of unknown origin. The e-mail tool refuses to propose, and an approval fails when the customer left the list since the proposal. This also applies to the proposals still waiting when the module is updated.
- The abandoned cart trigger queues no run for a customer who did not subscribe. An agent that only tells the merchant about abandoned carts no longer sees the carts of these customers.
- The "Welcome new customers" agent waits 30 minutes after the account is created, then runs only for a customer who subscribed: otherwise the run ends as "Skipped: no consent", without a call to a model. The update puts these conditions on the agents already created from the preset that can write to customers.
- The unsubscribe link is built on the configured address of the shop only (`url_site`, or the domain of the language): without it, the approval of a commercial e-mail fails.
- `composer.json` requires `thelia/core` `^3.3`, the version `Config/module.xml` already asked for: Composer refuses the module on an older Thelia instead of letting the activation fail.
- The review of the proactive messages (`docs/ai-act-article-5-review.md`) covers the e-mails proposed by the agents, their consent and unsubscription, and the messages that follow each other.
- The CI of the module checks the coding style (`.php-cs-fixer.dist.php`) and runs PHPStan at level 6 (`phpstan.neon.dist`), in addition to the shared module CI.
- The warning of `README.md` about visitors who drop their cookie applies to Thelia 3.3.0 only: from 3.3.1 the core counts their IP address as well.

## 0.5.1 — the configuration page says what each assistant is missing

### Changed

- The "Active / Inactive" table of the configuration page is a checklist: for each of the three assistants, what it does, "Ready" or the first thing that stops it in plain words (AI turned off for the shop, assistant switched off, no connection, no model for its range, connection that failed its last test, no monthly budget for the one that talks to visitors) and a **Fix** button. A line at the top of the card says how many assistants cannot work yet; an assistant the merchant switched off is listed ("You switched this assistant off.") but not counted.
- The **Fix** button opens the "Getting started" page of the AI settings on the line of the assistant when the back-office theme has it; with an older theme it opens the connections, ranges or usage page that holds the missing setting.
- The two generic alerts "The shopping assistant is inactive: it needs a connection, a model... and a monthly budget" and "The merchant assistant is inactive..." are gone: the card says it once, assistant by assistant. The other alerts (settings of the former AI layer to migrate, front chat disabled) stay.

### Fixed

- A fresh install creates the table `agent_notification_ack`: it was only in the update script `0.4.5.sql`, so on a new shop the notification center of the back office answered 500. `Config/TheliaMain.sql` now creates every table of `schema.xml` (a test checks it).

### Added

- `Service/AiReadiness`, `Service/AiSetupLinks`: read-only service that gives the first blocking reason of an assistant, in the order of the setup page of the AI settings, and the link to fix it. Template variable `readiness` of the configuration page; `usages` and `alerts` are unchanged.
- Translations of the checklist in English, French, Spanish and Italian.

## 0.5.0 — built on the AI layer of Thelia

### Changed

- Model calls go through the AI gateway of Thelia under three usages: `commerceagents.shopping_assistant`, `commerceagents.merchant_assistant` and `commerceagents.agent_run`. The module's own LLM layer is removed (clients, model catalogue, cost accounting, budget, key vault, connection test, provider screens).
- Read tools (11 administrator tools, 6 public tools) are declared to the tool registry of Thelia with `#[AsAiTool]`, named `commerceagents_*`. The offer depends on the audience of the usage and the rights of the actor, checked on every call; the capabilities of an agent only narrow it. The visitor tools (cart, profile, orders) stay in the module, outside the registry and outside MCP.
- Writes (price, stock, restock, coupon on an order, review reply, e-mail to a customer, message on a channel) are approved write tools of the registry (`AiWriteToolInterface`). A tool only proposes; the approval of the core applies, comparing the current state to the one of the proposal (on a mismatch the approval fails and nothing is written). A second decision on the same request is refused. The native right of the tool is checked again at approval.
- The module no longer has an approval screen. "Le Brief" is a read-only summary of the pending proposals plus the skills library; the agent page, the run detail, the notification center and the acceptance rate of skills read the approvals table of the core.
- An agent acts for an administrator (`agent_definition.acting_admin_id`, set to the logged-in administrator who last changes what the agent does or where its output goes: saving it, its memory, enabling or disabling it or its skill, the settings of a channel it sends to). The tool offer is the rights of that administrator intersected with the capabilities of the agent, and each tool keeps its own rules. Without an administrator the actor is `system`, with no tool.
- `send_to_channel`: one message per approval, to the channels enabled on the agent; if the channels changed, the approval fails. The tool exists only inside an agent run.
- `RotateSecretsCommand` only handles channel settings.

### Added

- `php bin/console commerceagents:migrate-ai-settings` moves each provider key to a connection of the core, carries the monthly budget over to the usage of the shopping assistant and the sum of the agent budgets to the usage of the runs, then deletes the old `module_config` rows. Idempotent, with `--dry-run`. A banner on the configuration page flags settings not migrated yet.
- The "you are talking to an AI" notice (AI Act, article 50(1)) is shown by the module on every surface: dock, cart bubble, collapsed card, open panel (first message, error and offline states included), every proactive bubble, the merchant chat page, an agent's chat and the merchant window of the home page. E-mails written by an agent end with a line saying so, added by the code outside the agent's control.
- `docs/ai-act-article-5-review.md`: review of the proactive messages against article 5 of the AI Act and the directive on unfair commercial practices.

### Security

- The merchant chat (page and two POST routes) requires the update right on the module.
- The run detail shows the arguments and the error of an agent action only to an administrator who holds the right of its tool; the others see the action without its content.
- A proposal (summary, before and after) is shown on "Le Brief", the run detail, the agent page and the notification center only to an administrator who holds the right of the tool that made it.
- The Mistral moderation of the public chat is declared in annotate mode, so a shop without a Mistral connection keeps a working chat; the merchant can switch it to block in the usages of the AI settings.
- A failure of the AI layer reaches a visitor as a generic sentence and a reason code; an administrator gets the sentence of the core. A tool that crashes or an iteration limit no longer returns internal detail to the model.
- The public routes bound what they read: `context` of a proactive check (20 keys, 3 levels, 2 KB), coupon `code` (64 characters), e-mail (254), message (2000).
- Slack and Mattermost webhooks go through the SSRF-protected HTTP client of the core.
- The `subscribe_to_newsletter` tool is out of the public chat: a visitor is subscribed only by clicking the card.
- The Twig filter `relative_time` is defined (the agent list and detail pages failed without it).
- Final audit: `docs/security-audit-commerceagents.md`.

### Removed

- The module's own MCP server (`Mcp/`, `commerceagents:mcp:serve`, its documentation page): the MCP server is the one of the core.
- The "apply without review" option: column `agent_definition.auto_apply`. Proposals still pending in `agent_staged_change` are closed (`rejected`, error `migrated`); the table stays as a read-only history. `agent_review_reply.approval_id` points at the original approval.
- The capability `marketing.write` and the stored grants of it.
- Dropped without equivalent: per-agent model, daily message limit, budget warning threshold and pause, per-agent monthly cap, the columns `tokens_in`, `tokens_out`, `model` and `cost` of `agent_message` (their history before 0.5.0 is deleted, not copied to the journal of the core), the table `agent_model`, the columns `provider` and `model` of `agent_definition` (`Config/update/0.5.0.sql`).

### Migrations

`Config/update/0.5.0.sql`, replayable. Requires Thelia 3.3.0 or later.

## 0.4.x

- 0.4.6: on the cart page the chat dock collapses into a 56 px bubble at the bottom left, away from the checkout button.
- 0.4.5: agent notification center in the back-office top bar (table `agent_notification_ack`, read state per administrator, JSON endpoints).
- 0.4.0 to 0.4.4: `commerce-agents:rotate-secrets` (re-encrypts channel settings when `kernel.secret` changes); migrations made replayable; the module container compiles when the `Comment` module is inactive; any exception raised by a tool during a run is recovered instead of failing the run; multi-provider agent wizard; i18n fallback to English on uncovered locales checked on the real screens.

## 0.3.x

- Central **Channels** panel (mail, Mattermost, Slack connectors, each tested before saving).
- Six agent presets, including stock watch with restock proposal and customer review replies.
- Run history screens and a page per agent.
- Per-preset result panes and the `agent_outbound_message` table that traces every outgoing message; tool `send_email_to_customer`.
- Guardrails: system rule that an agent never guesses the value of a failed tool call, a single source of truth between the wizard triggers and `agent_trigger`.

## 0.2.x

First release: shopping assistant (front), merchant assistant (back office), configurable agents with capabilities and triggers (`event`, `cron`, `abandoned_cart`, `low_stock`), deferred execution through a queue drained by `commerce-agents:run-due` (with a back-office fallback when no cron runs), mail and webhook channels, seven proactive scenarios guarded by `ProactiveGuard`, and the table of proposed changes.
