# Changelog

Release notes of the `CommerceAgents` module. `README.md` describes how the module works; this file records what changed and when.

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
