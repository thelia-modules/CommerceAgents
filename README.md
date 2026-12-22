# CommerceAgents

AI assistants for a Thelia 3 store, powered by LLM agents with tool calling:

- **Shopping assistant** (front office): a chat widget that searches the catalog, explains products, fills the cart, points to the checkout, tracks the customer's orders and answers policy questions.
- **Merchant assistant** (back office): a chat for administrators that reads sales analytics, listings, stock, prices and campaigns, and proposes price or stock changes that an administrator approves, in the approval console of Thelia, before anything is written.
- **MCP**: the administrator tools of the module are declared to the AI tool registry of Thelia, so the MCP server of the core offers them to Claude Desktop, Claude Code or any Model Context Protocol client, with the rights of the administrator who created the token. A write tool called this way only proposes the change: it waits for the approval of an administrator in the approval console of Thelia.

Models and keys: the module has no LLM client of its own. It reaches the models through the AI layer of Thelia (connections, ranges, budgets and the call journal are set in the AI settings of Thelia), under three usages: `commerceagents.shopping_assistant` (visitors), `commerceagents.merchant_assistant` (back office) and `commerceagents.agent_run` (scheduled and triggered agents). Prompts and UI in English, French, Spanish and Italian; the assistants answer in the session language.

Inspired by the [anthropics/commerce-agents](https://github.com/anthropics/commerce-agents) blueprint, ported natively to PHP so it runs wherever Thelia runs.

## Requirements

- Thelia 3.3 or later with the `default-twig` back-office theme (the merchant pages extend its layout and use its repositories)
- PHP 8.3 or later
- A connection to an AI provider in the AI settings of Thelia, with a model assigned to the "fast" and "standard" ranges
- The core **Comment** module, **activated before CommerceAgents** (see [Installation](#installation) below) — it is not part of the module set `bin/install` activates by default on a fresh Thelia install, so this is a manual step

## Installation

> **⚠️ Production warning.** Under Thelia 3.3.0, never expose `/agent/chat*` on the public internet without an upstream rate-limit: the limit of the AI layer is per actor, and the actor of a visitor is the session, so a bare `curl` loop that drops its cookie on every request gets a fresh window and burns LLM budget. From Thelia 3.3.1 the core counts the IP address as well; an upstream limit stays advisable. See [Production deployment prerequisites](#production-deployment-prerequisites) below before going live.

> **⚠️ Comment is a hard prerequisite.** `Hook\Admin\ReviewsTabHook` reads the core `Comment` module's back-office presenter to add the product "Reviews" tab. Activate `Comment` **before** `CommerceAgents` — on a fresh `bin/install`, `Comment` is not among the modules the core installer activates, so this is always a manual step. If Comment ends up inactive anyway, the container still compiles (the dependency is wired with `nullOnInvalid()`) and the tab simply doesn't render — but the "Customer reviews replies" configurable agent preset stays unavailable too (see `ModuleAvailability`).

```bash
# from the Thelia project root
php Thelia module:activate Comment

# put the module in local/modules/CommerceAgents (copy or clone it there)
php Thelia module:refresh
php Thelia module:activate CommerceAgents
php Thelia cache:clear
```

Activation creates the module's tables (see **Database** below). Upgrades run the SQL files in `Config/update/`.

Then set up an AI connection in the AI settings of Thelia (key, model for the "fast" and "standard" ranges) and give the shopping assistant a monthly budget: a public usage without a budget stays inactive. The front widget is not on the page and both assistants stay silent until they can work; **Modules › CommerceAgents › Configure** lists each one with what it still needs (see [Setting up the AI](#setting-up-the-ai)).

> **⚠️ `module:refresh` is not just an install step: run it on every release too.** `php Thelia module:refresh` is what makes Thelia re-read `Config/module.xml` and update the `module.version` row in the database. A deploy that updates the module's code **without** also running `module:refresh` leaves the back office reporting the *old* version indefinitely, and the files of `Config/update/` are not applied. Treat it as a mandatory step of **every** deploy that updates this module's code:
>
> ```bash
> php Thelia module:refresh   # mandatory on every release, not just first install
> php Thelia cache:clear
> ```

## Production deployment prerequisites

The module's own guardrails (the rate limit and the budgets of the AI layer of Thelia, server-side scope checks) assume the surrounding environment is sane. Three prerequisites below are **not implemented in the module's code on purpose** — they are operational, not application concerns — and were called out by the [security audit](docs/security-audit-commerceagents.md) (findings M1, B1, B6). Apply all three before pointing a real domain at a store running CommerceAgents (M1 is required under Thelia 3.3.0 and advisable above).

### M1 — Rate-limit `/agent/chat*` by IP

**Risk.** The AI layer limits the calls of a visitor per minute and per day, and the monthly budget of the public usage caps the spend. Under Thelia 3.3.0 an anonymous visitor is identified by the session: a client that drops its cookie on every request gets a fresh window (the limiter falls back to the IP only when there is no session), so the upstream limit is the only thing that stops it. From Thelia 3.3.1 the core counts a visitor twice, by session and by IP address, and dropping the cookie no longer opens a new window; an upstream limit is then a second line, which refuses a flood before PHP runs.

Behind a reverse proxy or a CDN, declare it as a trusted proxy of the application: otherwise every visitor has the address of the proxy, and they all share one window.

**Recommended value.** Something in the region of 10 requests/minute per IP with a small burst allowance — adjust to real traffic once you have some.

nginx (`limit_req`):

```nginx
# http { } block
limit_req_zone $binary_remote_addr zone=agentchat:10m rate=10r/m;

# server { } block, in front of the PHP upstream
location ~ ^/agent/chat {
    limit_req zone=agentchat burst=20 nodelay;
    limit_req_status 429;

    # ... existing fastcgi_pass / proxy_pass to the app
}
```

Equally valid: a Symfony `RateLimiter` wired at the kernel/firewall level, or a rule on whatever reverse proxy, CDN or WAF already sits in front of the store.

### B1 — Cap the request body size

**Risk.** `/agent/chat*` validates message length in PHP, after the body has already been read into memory. An oversized POST forces the server to buffer and parse it before that check ever runs.

**Recommended value.** Chat messages are short text — a few KB is enough headroom; 64 KB is a comfortable, still-tight ceiling.

nginx:

```nginx
location ~ ^/agent/chat {
    client_max_body_size 64k;
}
```

PHP (`php.ini`, applies store-wide, not just to this route):

```ini
post_max_size = 1M
upload_max_filesize = 1M
```

### B6 — Strong `kernel.secret` entropy + rotation procedure

**This is the most important of the three.** Every channel connector's settings (mail, Mattermost, Slack — stored centrally as module config values, see **Channels**) are encrypted at rest with sodium `secretbox` (`Service/Channel/ChannelSettingsEncryptor` — key derived from Symfony's `kernel.secret`). A default or low-entropy `kernel.secret` (e.g. a fresh Symfony skeleton's placeholder value, never regenerated) makes that encryption decorative: anyone who can read the codebase's default can derive the same key.

**Generate a strong value:**

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Set it as `APP_SECRET` in `.env.local` (never commit this file) and confirm `kernel.secret: '%env(APP_SECRET)%'` in the framework config actually reads from it — do this once, before the store ever has real provider keys or channel settings saved.

**Rotation procedure — and what it breaks.** `kernel.secret` rotation is a one-way operation for anything already encrypted with the old value:

1. Generate a new value with the command above.
2. **Before overwriting `APP_SECRET`**, run `bin/console commerce-agents:rotate-secrets --old-secret=<current value> --new-secret=<new value>` (add `--dry-run` first to preview). This re-encrypts every connector's Channels settings in place, in the database, using the old secret to decrypt and the new one to re-encrypt — both secrets are passed explicitly on the command line because the running container is only ever compiled against one of them. A row that fails to decrypt with `--old-secret` (already rotated, corrupted, or a pre-encryption legacy plaintext row) is reported and left untouched rather than silently dropped.
3. Only then update `APP_SECRET` in `.env.local` to the new value and clear the cache (`bin/console cache:clear`; also clear `var/propel/<env>` if Propel's cached DSN needs to pick up an unrelated database change at the same time). Doing this before step 2 would compile the kernel against the new secret while the rows are still encrypted with the old one, and the rotation command would then have neither secret available from `%kernel.secret%` to decrypt with.
4. Confirm the rotation worked: reload a connector's settings in **Configuration › Channels**. Provider keys are not the module's business: the AI layer of Thelia stores them. If a row was reported as skipped in step 2, it was not migrated and must be re-entered by hand (this is the fallback for anything the command can't decrypt).
5. Rotate on suspected compromise of the secret or the database at minimum; the module does not enforce or track a fixed rotation schedule.

Before going live, check that `APP_SECRET` is a random value (for example the output of the command above) and not a hand-typed placeholder: the encryption is only as strong as that secret.

## Configuration

The AI connection, the models and the budgets live in the AI settings of Thelia. The module configuration page (`/admin/module/configure?module_code=CommerceAgents`) shows a checklist of the three assistants (see [Setting up the AI](#setting-up-the-ai)), a banner when settings of the former AI layer are still to be moved (see [Upgrading](#upgrading-to-050)), and a **General settings** panel (gear icon) with two tabs:

| Tab | Settings |
|---|---|
| Shop assistant | Assistant name, front chat on/off, cart / checkout / orders capabilities, ids of the contents used as policies, proactive prompts per session, low stock threshold |
| Channels | Settings of each channel connector (mail, Mattermost, Slack), shared by every agent that uses it |

Settings are stored as module config values (`CommerceAgents::getConfigValue()`); channel secrets never reach the browser after being saved.

## Setting up the AI

The module has no AI key of its own: it uses the AI settings of Thelia (**Configuration › Artificial intelligence**). An assistant works when all of this is true, and the configuration page of the module shows the first thing that is missing for each of the three assistants, with a **Fix** button that leads to the right place:

| What the page says | What it means | Where to fix it |
|---|---|---|
| AI is turned off for the whole shop | The master switch of the AI settings is off | Getting started, or the connections tab |
| This assistant has been switched off | The merchant turned this assistant off in its own settings | Settings of the assistant (Usages tab) |
| No connection to an AI service is set up yet | No active connection (Mistral, Anthropic, OpenAI...) holds a key | Getting started, or the connections tab |
| No model is chosen yet for the "…" range | No model is assigned to the range of the assistant: "fast and economical" for the shopping assistant, "standard" for the merchant assistant and the scheduled agents | Getting started, or the ranges tab |
| The connection to the AI service failed its last test | The connection that serves the assistant was tested and refused (wrong or expired key, no credit) | Getting started, or the connections tab, then test it again |
| No monthly budget is set | Only the shopping assistant, which talks to visitors: it stays off until it has a budget above zero | Getting started, or the settings of the assistant (field "Monthly budget") |

An assistant you switched off yourself stays in the list with its **Fix** button but is not counted among the ones that cannot work yet. A connection that was never tested is not reported as failed. The checklist only reads the AI settings; it never changes them. The **Fix** button opens the "Getting started" page of the AI settings on the line of the assistant when the installed back-office theme has that page, and the tab that holds the missing setting otherwise.

## Upgrading to 0.5.0

Version 0.5.0 removes the module's own LLM layer (provider clients, model catalogue, cost tracking, monthly budget). What changes for the merchant:

1. Provider keys, models and budgets are set in the AI settings of Thelia, not in the module any more. Run once, after the update, to move what is already stored: `php bin/console commerceagents:migrate-ai-settings` (add `--dry-run` to preview). It creates one connection per provider key (the key goes through the key vault of Thelia and is never printed), carries the monthly budget over to the shopping assistant and the sum of the per-agent budgets to the scheduled agents, then deletes the old rows. Run again, it does nothing and says so. Its report also warns about the two budgets it cannot carry: the merchant assistant (`commerceagents.merchant_assistant`) gets no budget, so its spending is not capped until you set one; and a former monthly budget of 0, which meant unlimited, gives the shopping assistant no budget, so the public chat stays inactive until you set one.
2. After the command, give the "fast" and "standard" ranges a model in the AI settings of Thelia: the command moves keys, it does not choose models.
3. Dropped, with no replacement: the model chosen per agent (the range of the usage decides), the daily message limit per visitor (the AI layer of Thelia limits the rate), the budget warning threshold and the hard-pause switch, the per-agent monthly cap (the budget is per usage), and the cost, token and model columns of stored messages. The call journal of Thelia records only the calls made after the upgrade: the token, model and cost history of the messages written before 0.5.0 is deleted by the update and is not copied to it. Export the `tokens_in`, `tokens_out`, `model` and `cost` columns of `agent_message` before updating to keep them.
4. Every write now waits for the approval of the core: the "apply automatically" option (`agent_definition.auto_apply`) is dropped, the proposals still pending in `agent_staged_change` are closed (`rejected`, error `migrated`: ask the agents again) and the approval screen of the module is replaced by the approval console of Thelia. Each agent gets an acting administrator when it is next saved from the back office (see [Who an agent acts for](#who-an-agent-acts-for)). The module's own MCP server is removed: the MCP server is the one of the core (see [MCP](#mcp)).

## Shopping assistant (front office)

- Injected on every page through the Flexy theme hook `layout.body.bottom`; no template change needed. Alpine.js and the CSS ship with the module, without a build step.
- Endpoint `POST /agent/chat`, Server-Sent Events response. The widget keeps the conversation across pages in `sessionStorage` and shows a cart reminder with a checkout call to action.
- Works for guests. Order history and profile require a logged-in customer and never expose another customer's data.

Tools available to the model:

| Tool | Role |
|---|---|
| `search_products` | keyword search with category and price filters, taxed prices in the session currency |
| `get_product_details` | description, variants, availability, prices |
| `add_to_cart`, `get_cart` | current session cart only |
| `prepare_checkout` | cart summary and checkout link; never triggers a payment |
| `get_orders`, `get_my_profile` | logged-in customer only |
| `get_policies` | terms, shipping and return contents |
| `get_site_pages`, `open_page` | find store pages and navigate the visitor's browser to them |

### Lethal trifecta of the visitor chat

An assistant that reads private data, reads a text a third party can write, and can act outside the conversation can be turned against the shop. The core reports that combination for the tools of its registry (`lethalTrifecta`); the tools that act with the visitor's own session are local to the module and are reviewed here, one by one.

The untrusted input is the visitor's message, which is always present. Product, category, policy and page texts are written by the store team and are treated as trusted, which assumes nobody outside the team can edit them.

| Tool | Private data | Action | Decision |
|---|---|---|---|
| `search_products`, `get_product_details`, `get_categories`, `get_policies`, `get_site_pages` | no (public catalogue and pages) | no | kept |
| `open_page` | no | navigates the visitor's own browser, store URLs only (`SiteUrlValidatorInterface`) | kept |
| `get_cart` | the visitor's own session cart | no | kept |
| `get_my_profile` | the logged-in customer's name, e-mail and default address | no | kept, offered to a logged-in customer only; there is no outbound channel in the chat for it to leave through |
| `get_orders` | the logged-in customer's own orders | no | kept, logged-in customer only, scoped to that customer by the gateway |
| `suggest_applicable_coupons` | codes usable by this visitor for this cart | no | kept |
| `add_to_cart` | no | writes the visitor's own cart: reversible, free, no data leaves | kept, accepted risk: a hostile text can fill the cart but not check out |
| `prepare_checkout` | summary of the own cart | returns the checkout link; no payment, no order | kept: the visitor clicks the link |
| `subscribe_to_newsletter` | no | subscribes an address and sends a mail with a coupon to it: an effect on a third party | **removed from the chat**: a visitor action that has an effect outside the session happens only after the visitor's click, here on the opt-in card (`/agent/chat/proactive-subscribe-newsletter`, which revalidates the address and the consent server-side) |

No tool of the visitor chat sends a message, a mail or a request out of the shop, so the third leg is never complete. A new tool that does so must either be removed from the public chat or wait for a click of the visitor.

### Moderation

The visitor chat declares the Mistral moderation guardrail of the core in **annotate** mode: a message the moderation flags is logged by the AI layer of Thelia and the conversation goes on. A blocking mode by default would refuse every message of the public chat on a shop that has no Mistral connection. Once a Mistral connection is in place, the merchant can switch the guardrail of the usage to **block** in **Configuration > Artificial intelligence > Usages**: a flagged message then stops the turn and the visitor gets a neutral refusal.

### AI notice (AI Act, article 50(1))

Every place where a person reads the assistant says it is an AI: the dock, the closed bubble of the cart page, the collapsed card, the open panel (so the first message, an error and a lost connection all show it), every proactive bubble (floating or in the thread, and the `notice` field of the `proactive-check` answer), the merchant chat page, the chat of one agent and the merchant popup of the back office. The e-mails an agent writes end with a line saying an AI helped write them, in text and in HTML, added by the code after the agent's text.

The core lets the merchant turn the notice off for each AI use. This module does not follow that choice, on purpose: the notice is a legal duty of the shop towards the person who reads, and a setting that removes it would leave the shop in breach with no sign on the screen. The wording is the one of the core when it gives one, and the module's own translation otherwise (English, French, Spanish, Italian). No setting of the module removes it, and an agent cannot remove the e-mail line through what it writes. This is a technical measure, not legal advice: check the wording against the text of the regulation for your shop.

### Proactive assistant

Alongside the reactive chat, the widget's JS (`chat-widget.js`) watches visitor behaviour in `sessionStorage` and calls `POST /agent/chat/proactive-check` to surface an unprompted bubble for one of seven scenarios, each a `ProactiveScenarioResolverInterface` implementation registered under `commerce_agents.proactive_scenario_resolver`:

| Scenario | Signal | What it offers |
|---|---|---|
| Hesitation | repeated cart-drawer opens or idle time on a product | help finding what the visitor is looking for |
| Abandoned cart | cart idle in session | a nudge back to checkout |
| Cross-sell promo | a promoted product viewed | a related item on promotion |
| Stock rupture | a low/out-of-stock product viewed | in-stock alternatives |
| Eligible coupon | an item added to cart that matches an active coupon | the matching coupon |
| Coupon tier (palier) | same as above, ≥2 amount-tiered coupons configured | a progress bar to the next discount tier |
| Welcome coupon | first visit of a session, a coupon that looks like a welcome offer | that coupon |

`Service/ProactiveGuard` gates every bubble, in order: was it dismissed this session → minimum delay since the last one (90s) → not the same scenario repeated → monthly budget not exhausted. `POST /agent/chat/proactive-apply-coupon` and `POST /agent/chat/proactive-dismiss` handle the visitor's response. State lives on `agent_conversation` (`proactive_*` columns), never exposed to another visitor.

## Merchant assistant (back office)

Menu entry **Merchant Agent** (`/admin/merchant-agent`), plus a popup chat available on every admin screen. Restricted to administrators with the update permission on the `commerceagents` module, for the page and for both chat routes (a profile that can only view the module is refused). Each write tool also asks for the native right of what it changes (products, customers, orders), checked again when the change is approved.

| Tool | Role |
|---|---|
| `get_analytics` | revenue, order count, top sellers, status breakdown over a sliding period |
| `get_listings` | products with visibility, position, category and back-office URL |
| `get_inventory` | variants sorted by stock, optional low-stock threshold |
| `get_pricing` | prices and promo per variant |
| `get_campaigns` | coupons and catalog sales |
| `get_admin_pages`, `open_admin_page` | find back-office screens and navigate to them |
| `update_price`, `update_stock`, `propose_restock` | **create a pending proposal**, nothing is written |
| `apply_coupon_to_order`, `draft_review_reply` | **create a pending proposal** to attach an existing coupon to an order, or to store a reply to a review |
| `send_email_to_customer` | **create a pending proposal** to e-mail a customer, resolved by `customer_id` only — the model never supplies an address, so it can never reach a hallucinated or copied one |

### Proposed changes

Every write is a tool of the registry of the core that implements `AiWriteToolInterface` (`commerceagents_update_price`, `_update_stock`, `_propose_restock`, `_apply_coupon_to_order`, `_draft_review_reply`, `_send_email_to_customer`, `_send_to_channel`). A call only **proposes**: the core stores it in its approval table (`ai_tool_approval`) with the before and after state the tool wrote. Nothing changes in the shop until an administrator who holds the right of the tool approves it in the approval console of Thelia; the module has no approval screen of its own.

At approval the core calls the tool again (`apply()`), which compares the current state with the state the proposal saw and refuses with a stale-change error when they differ (price or promotion changed, stock moved, coupon already attached, customer address changed, channels reconfigured). A second decision on the same proposal is refused by the core, so a change is never applied twice. A failed application keeps its reason in the approval row.

**The Brief** (`/admin/merchant-agent/changes`, route `commerceagents_changes`) is a read-only digest of the proposals waiting, by urgency, with the skills library tab. The agent page and the run detail list the proposals of that agent or run, read from the approval table through `Service/Approval/ToolApprovals`.

Adding a new kind of write: one tool class with `#[AsAiTool]` and `AiWriteToolInterface`, plus its entry in `Agent/Tool/RegistryToolCapabilities`. It is discovered by the container.

## Configurable agents

Menu entry **AI agents** (`/admin/module/CommerceAgents/agents`) lets a merchant create standing agents that run outside any chat. Each agent (`agent_definition`) has a name, a free-text role prompt, a model (picked from any provider with a configured API key — defaults to the shop's active provider), a monthly budget in EUR, one or more capabilities, one or more triggers, and one or more channels (mail, Mattermost, Slack).

Creating one starts from either a blank form or one of six presets (`Service/AgentPresets`) that pre-fill the role prompt, model tier, trigger and channel — nothing is persisted until the merchant saves:

| Preset | Role | Default trigger | Channel |
|---|---|---|---|
| Abandoned cart relaunch | Gentle e-mail reminder 24h after a cart is abandoned | `cart_abandoned`, 24h | mail |
| Welcome new customers | Personalised welcome message on sign-up | `new_customer` | mail |
| Daily sales summary | End-of-day report on revenue, orders, best seller | `schedule`, 19:00 | webhook |
| Stock watch & restock | Flags stockouts and low stock, proposes a restock quantity for approval | `low_stock`, threshold 5 | mail |
| Customer reviews replies | Drafts a reply to product reviews for approval, never publishes automatically (requires the `Comment` module) | `schedule`, 10:00 | — |
| Start from scratch | Everything blank | — | — |

Each preset gets its own results view on the agent's page (`Service/SpecialtyPane/`): `DailySalesSummaryResultsPane`, `CartAbandonedResultsPane`, `WelcomeNewCustomerResultsPane`, `StockWatchRestockResultsPane`, `CustomerReviewsReplyResultsPane`, and a `GenericResultsPane` fallback for "start from scratch" agents or a preset the registry can't resolve unambiguously.

Capabilities (`agent_capability`, catalog in `Service/CapabilityCatalog`) are grouped **read** (catalog, content, customers, orders, analytics — no approval needed) and **write** (prices, stock, coupons, review replies, cart, checkout — every write waits for the approval of the core, same flow as the merchant chat). `channels.send` is its own capability, ungrouped.

The card list shows each agent's last run with a status badge: queued (hourglass), running (spinner), done (green check), failed or skipped for budget (red warning), or "never run yet". **Run now** executes an agent immediately, bypassing its triggers, from the same card.

Each agent also has its own page (`/admin/module/CommerceAgents/agents/{id}`) with a compact preview of its last runs and a link to the full execution history (see **Execution history** below).

### Triggers

Triggers (`agent_trigger`) decide when a configurable agent runs. No trigger ever executes an agent inline in an HTTP request: it only inserts a queued `agent_run`, deduplicated by `dedup_key`. A separate drain step, `commerce-agents:run-due`, turns queued runs into LLM calls.

| Trigger `type` | Fires on | `conditions` JSON |
|---|---|---|
| `event` | One of the whitelisted Thelia events (`event_name`): order paid, order status changed, new customer account | `target_statuses` (status ids, order status change only), `min_amount` |
| `cron` | Its own `cron_expression` (« Planification ») | — |
| `abandoned_cart` | `cron_expression`, then a query for carts with items and no order, older than `delay_hours` by 30 days at most — the last cart each customer created, not the older ones | `delay_hours` (default 24) |
| `low_stock` | `cron_expression`, then a query for visible sale elements at or under `threshold` | `threshold` (default 5) |

A cart left untouched for more than 30 days past the delay is not reminded: with a delay of 24 hours a cart is reminded between 1 and 31 days after its last change, with a delay of 45 days between 45 and 75 days. The carts the shop creates for the installments of a subscription are ignored.

An abandoned cart is reminded once: nothing more is queued for the customer while the last reminder of that agent is about what the cart holds (products, quantities, bundle components) and no order was placed since. A copy of the cart under a new id (sign-in) or a change of currency is the same content. A run that failed or was stopped by the budget before proposing anything does not count. Only the last reminder is compared: a cart that goes from one content to another that was never reminded (too recent at the time of a pass, under the minimum amount), then back, is not reminded again.

**Install a real cron** (recommended):

```cron
* * * * * php /path/to/thelia Thelia commerce-agents:run-due >> var/log/commerce-agents-run-due.log 2>&1
```

One pass runs at a time: a pass that starts while another one is still running leaves without doing anything, and a manual run it queued is taken by a later pass. The pass is held by a `symfony/lock` lock (`LOCK_DSN` of the shop: use a store shared by all the servers when several run the command), and each run is also taken by a single executor in the database. The name of the lock is specific to the installation (application secret and database), so two shops of one server do not wait for each other. A run whose process was killed (deployment, memory) stays "Running" until a pass finds that it has not moved for 6 hours: it is then closed as failed. A live run moves at each step of the model, however long it lasts.

Without one, a **pseudo-cron fallback** drains the queue from back-office traffic once the real cron has not ticked for 10 minutes, at most once every 5 minutes — enough to keep triggers moving on a store with no crontab access, never a substitute for one at any real volume.

### E-mails to customers: consent and unsubscription

An e-mail proposed with `commerceagents_send_email_to_customer` is a commercial e-mail and needs the consent of the customer: an active row for their address in the newsletter list of the shop, compared without regard to case. Every e-mail a run of an agent writes with this tool is concerned, a service e-mail too (a late order, a follow-up). Two origins are not, because the e-mail replies to one person: a chat of an administrator in the back office, and an MCP client. A call whose origin the module does not know needs the consent.

- The `abandoned_cart` trigger leaves out the carts of customers without it, before any run and any call to a model. This also applies to an agent that only tells the merchant about these carts.
- The tool refuses the proposal otherwise, and reads the consent again when the administrator amends or approves it: a customer who left the list in between gets nothing. An approval then ends as failed, an amendment is refused and leaves the proposal pending.
- The "Welcome new customers" agent waits 30 minutes after the account is created, the time for the customer to subscribe, then starts only for a customer on the list. Otherwise the run ends as "Skipped: no consent" without calling a model. The daily cap is applied when such a run starts, after the consent: only the runs that reached the model count, and a run over the cap ends as "Skipped: daily limit reached" without calling it. A waiting run or one without consent takes no place. These two conditions (`requires_newsletter`, `delay_minutes`) come from the preset and are put back each time the agent is saved. Without the capability `customer.profile.read` the agent cannot write to customers: it runs at once, for every new customer. An agent with a "new customer" trigger that was not created from the preset has no condition.
- The e-mail carries an unsubscribe link in the language of the recipient, in its text and HTML parts, and the `List-Unsubscribe` header, with `List-Unsubscribe-Post` for the one-click unsubscription of RFC 8058 when the link is in HTTPS (mail providers also expect the mail server of the shop to cover both headers with its DKIM signature). The server adds the link when it sends: the model can neither write it nor remove it.
- The link (`/agent/unsubscribe/{id}/{signature}/{locale}`) needs no sign-in, holds no e-mail address and is signed with `kernel.secret`. Opening it only shows a confirmation button, the button unsubscribes. It does not expire, but rotating `kernel.secret` breaks the links already sent. It is built on the address of the shop (`url_site`, or the domain of the language of the recipient), never on the host of the request: without either, or without a `kernel.secret`, the approval of a commercial e-mail fails and nothing is sent.

An e-mail asked for in a chat of the back office, or by an MCP client, carries no unsubscribe link either.

### Execution history

A dedicated screen (`/admin/module/CommerceAgents/agents/runs`) lists every `agent_run`, paginated and filterable by agent and status. Each run's detail page (`/admin/module/CommerceAgents/agents/runs/{id}`) shows its trigger, duration, the tool calls it made (`agent_action_log`) and the proposals it produced. Each agent's own page (`/admin/module/CommerceAgents/agents/{id}`) shows a compact preview of its last 5 runs with a link into this screen; the card list's "Last run" badge stays the quick-glance summary.

### Guardrails on automated runs

### Who an agent acts for

An agent definition carries an **acting administrator** (`agent_definition.acting_admin_id`): the connected administrator who last changed what the agent does or where its output goes. Saving the agent, writing, switching or deleting one of its memory entries, enabling or disabling it (or the skill it backs), and saving the settings of a channel it sends to (the channel applies to every agent that uses it) all make the administrator who does it the acting administrator. The rule never raises a right: an administrator with few rights who edits an agent of a super administrator narrows the agent to his own rights. A command or the demo seed, with nobody logged in, leaves the column as it is. A manual "Run now" acts for the administrator who clicks; a scheduled or event run acts for the acting administrator of the definition. The tools offered to a run are the rights of that administrator **intersected** with the capabilities granted to the agent, and each tool keeps its own rules: a super administrator does not give every tool, an agent without capability gets none, and a run is never offered the tools of the visitor (cart, checkout link, own account), whatever its capabilities. The agent page shows "Acts for <login>". An agent whose administrator was deleted (the column becomes `NULL`) or that was never saved from the back office acts as `system`: it gets no tool of the registry and the agent page warns about it. The column is `NULL` after the upgrade to 0.5.0, so open and save each existing agent once.

If a tool call is refused (missing capability, missing right) or fails mid-run, the agent is instructed to stop that part of its mission and report exactly which tool was refused and why — never to guess the value the tool would have returned and reuse it in a further write call. The proposals of a run are linked to it through the correlation id `commerceagents.run.<id>`.

## Channels

A configurable agent can push a message out through `send_to_channel`, the single channel tool exposed to the model (capability `channels.send`), or write an e-mail to a customer through `commerceagents_send_email_to_customer` (capability `customer.profile.read`). Every e-mail a run writes to a customer, a service e-mail included, needs the newsletter consent of that customer (see [consent and unsubscription](#e-mails-to-customers-consent-and-unsubscription)). Replies to product reviews use neither: `commerceagents_draft_review_reply` keeps them for internal review. The channel of `send_to_channel` — mail, Mattermost, Slack, or a third-party connector — is picked by the agent's `agent_channel` configuration, never by the model.

The `mail` connector adds the unsubscribe link of the `unsubscribe_url` metadata of a message (see [consent and unsubscription](#e-mails-to-customers-consent-and-unsubscription)): a connector registered in its place has to do it too.

`send_to_channel` is a write tool: it only proposes the message, and nothing leaves until an administrator approves it in the approval console. One approval is one message to every channel enabled on the agent; if the channels changed between the proposal and the approval, the approval fails instead of sending elsewhere. The tool exists only inside a scheduled or triggered run (it is not offered in the chat and not exposed to MCP clients). The former `agent_channel.mode` (`draft`/`direct`) is no longer read: a message always waits for approval, and the "Resend this report" action of the run history, a decision of the administrator who clicks, sends at once.

Built-in connectors, each its own class under `Channel/Connector/`: `MailChannelConnector` (Thelia's mailer), `MattermostChannelConnector` and `SlackChannelConnector` (dedicated incoming-webhook integrations, sharing a common `AbstractWebhookChannelConnector` base rather than one generic webhook POST).

Connector settings (mail from-address, Mattermost/Slack webhook URLs, tokens…) are configured **once for the whole store**, not per agent, in the module configuration's **Channels** tab (`Controller/Admin/ChannelsConfigController.php`, routes `commerceagents_channels_test` and `commerceagents_channels_save`): pick a connector, fill its settings form, test the connection, save. The agent wizard's Channels step only checks which connectors an agent is allowed to use; it links to this panel for the actual settings. Everything is encrypted with sodium `secretbox` before it reaches the database (`ChannelSettingsEncryptor`, key derived from `kernel.secret`); the gateways decrypt it transparently when a tool needs it. The mail connector requires an explicit sender address (`store_email`) — sending without one raises a `ChannelException` rather than falling back to a transport default, both when sending for real and when testing the connection from the Channels tab.

Registering a connector from any module: implement `Channel\ChannelConnectorInterface` under an autowired/autoconfigured service — the `commerce_agents.channel_connector` tag is applied automatically to every implementation, exactly like `ToolInterface`, so `ChannelConnectorRegistry` picks it up with no further wiring.

## MCP

The module no longer runs an MCP server. Its administrator tools are declared with `#[AsAiTool]` (names `commerceagents_*`), so the AI tool registry of Thelia lists them, and the MCP server of the core (`/api/mcp`, tokens created in the back office) serves them to external clients with the rights of the token's administrator.

- Read tools (catalogue, pages, analytics, customers, reviews, stock, prices) answer directly.
- Write tools (`commerceagents_update_price`, `commerceagents_update_stock`, `commerceagents_propose_restock`, `commerceagents_draft_review_reply`, `commerceagents_apply_coupon_to_order`, `commerceagents_send_email_to_customer`) keep the default `mcp: true`: an MCP client can call them, and each call only records a proposal that waits for the approval of an administrator in the approval console of Thelia. Nothing is written before that approval.
- `commerceagents_send_to_channel` and the two navigation tools (`commerceagents_open_page`, `commerceagents_open_admin_page`) are declared with `mcp: false`: no MCP client can call them.
- The tools of the visitor (cart, checkout link, own account and orders) are not in the registry of the core: no MCP client can reach them.

## Architecture

```
Agent/          AgentRuntime (tool loop on the AI gateway of Thelia, streaming events), History/, ToolRegistry (local tools), ToolContext, RegistryToolCapabilities, Proactive/ resolver interface + 2 resolvers
Tool/           Shopping/*, Admin/* and Channel/* tools; each depends on a gateway interface
Channel/        ChannelConnectorInterface, registry, Connector/ (mail, Mattermost, Slack)
Service/        Thelia gateways (Propel, DataAccessService, events), config, conversations, streaming,
                 configurable agents (AgentDefinitionManager, presets, capability/trigger catalogs, run queue),
                 Approval/ (read side of the approvals of the core), SpecialtyPane/ (per-preset results views + registry), channel connector config service,
                 proactive guard/session and the remaining scenario resolvers (Proactive/, plus two at the Service/ root)
Controller/     Front chat + proactive endpoints; admin chat, agents CRUD, run history, the Brief, channels config, configuration actions
Hook/           Back-office hooks (menu, popup chat, configuration page) and the front theme hook
Command/        commerceagents:migrate-ai-settings, commerce-agents:run-due
Config/         module.xml, Propel schema, SQL
templates/      Twig for the back office (default-twig) and the front widget assets
Tests/          PHPUnit unit tests with fake gateways
docs/           Operator guide, security audit, AI Act article 5 review
```

Key points:

- **Two tool sources.** The read tools (catalogue, pages, analytics, customers, reviews) are declared to the AI tool registry of Thelia with `#[AsAiTool]`: the registry offers a tool only when the audience of the usage and the rights of the actor (read at each call) allow it, validates the arguments against the JSON schema, and journals the call. `AgentRuntime` asks the registry for its offer and calls it; the capabilities of an agent definition only narrow that offer (`RegistryToolCapabilities`). The write tools are in the same registry: they implement the proposal interface of the core, so a call records a proposal that waits for the approval of an administrator, whatever the caller (chat, run or MCP client). The tools carried by the visitor (cart, checkout link, own profile and orders) stay in the module's own `ToolRegistry`, outside the registry of the core and outside MCP.
- **ToolContext** carries who is talking (admin id or customer id), the conversation, the locale and the currency. Tools never read the session themselves.
- **Gateways** isolate Thelia access behind interfaces (`Tool/*/Gateway/*Interface.php`), which keeps tools unit-testable with fakes.
- **Streaming**: `ChatStreamer` freezes a copy of the session before opening the SSE stream, so mid-stream readers (tax engine, security context) never restart the PHP session after headers are sent.
- **AI gateway**: every model call goes through `AiGatewayInterface` of Thelia under one of the three usages, which decides whether it runs (switch, budget, rate limit, guardrails) and journals its tokens and cost; `HistorySanitizer` keeps tool call / result pairs consistent in the stored history.

### Database

| Table | Content |
|---|---|
| `agent_conversation` | type (`shopping` / `merchant`), customer or admin id, session reference, locale, proactive bubble state |
| `agent_message` | role, content, tool calls |
| `agent_staged_change` | read-only history of the proposals of the former approval screen; the pending ones were closed (`rejected`, error `migrated`) by the upgrade to 0.5.0 |
| `agent_definition` | title, role prompt, acting administrator, enabled — a configurable agent |
| `agent_capability` | agent definition, capability code (read/write) |
| `agent_trigger` | agent definition, type (`event`/`cron`/`abandoned_cart`/`low_stock`), cron expression, `conditions` JSON |
| `agent_run` | agent definition, trigger, status (`queued`/`running`/`done`/`failed`/`skipped_budget`), `dedup_key`, timestamps |
| `agent_channel` | agent definition, connector code, encrypted settings, enabled (the `mode` column is kept but no longer read) |
| `agent_outbound_message` | agent run, agent definition, channel, recipient, status, business reference, body excerpt, error, sent-at — one row per outbound message, feeding the execution history and the specialty result panes |

### Schema migrations

`Config/update/*.sql` are applied by `CommerceAgents::update()` when `bin/console module:refresh` (or module activation) detects a version bump. **`module.version` in the database is not sufficient proof that the schema is actually up to date** — do not use it as evidence in an incident, a deploy check, or a CI gate without also checking `information_schema`. Two independent ways it can go stale, both observed in production:

1. **Implicit commit inside `ModuleManagement::updateModule()`.** That core Thelia method calls `$module->setVersion($newVersion)->save($con)` *before* `$instance->update($currentVersion, $newVersion, $con)`, all inside one Propel transaction. MySQL/MariaDB implicitly commit the current transaction as soon as a DDL statement (`CREATE TABLE`, `ALTER TABLE`) runs — so the first DDL statement in `update()` permanently commits the version bump too, regardless of whether a later statement in the same run then fails. `$con->rollBack()` in the `catch` block cannot undo it. Mitigation here: every `Config/update/*.sql` file is written to be idempotent/replayable (`CREATE TABLE IF NOT EXISTS`, and a prepared statement run only when `information_schema` says the column, index or foreign key is missing: MySQL has no `ADD COLUMN IF NOT EXISTS`). `update()` replays *all* of them on every call instead of trusting `$currentVersion` to skip files, so the schema converges to what the current code describes even if the recorded version is wrong or several versions behind.
2. **Stale vendor copy.** `ModuleManagement::updateModules()` scans both `local/modules/` and `vendor/thelia/modules/` for `module.xml`. If the module exists in both places and the `vendor/` copy is older (an older declared `<version>`, missing `Config/update/*.sql` files), a `module:refresh` run can process it after the current one and write the older version number back into `module.version`, even though the schema is already current. Keep a single copy of the module on disk: when it must be reachable from both directories, make one a symlink to the other.

If you ever need to *prove* the schema matches the code (not just trust the version column), compare `information_schema.columns` / `information_schema.tables` for the tables in the table above against what a fresh replay of every `Config/update/*.sql` file produces.

### Security

- Tool calls are validated server-side: schema, then context gate. The model never sees data outside the caller's scope.
- Merchant writes always go through human approval; the console needs the update permission on the module.
- Provider keys are stored by the AI layer of Thelia and stay server-side; the front widget only talks to `/agent/chat`.
- Message length is capped by the usage, the rate limit and the monthly budget are the AI layer's. The public assistant has no budget by default and stays off until the merchant sets one; the pace limit of a visitor is enforced in process by the AI layer (10 requests a minute, 100 a day by default), by session and, from Thelia 3.3.1, by IP address as well (see [M1](#m1--rate-limit-agentchat-by-ip) for 3.3.0).
- The public routes bound what they read: `context` of a proactive check (20 keys, 3 levels, 2 KB), coupon `code` (64 characters), e-mail (254), message (2000).
- A failure of the AI layer reaches a visitor as a generic sentence and a reason code, never the message of the exception, the guardrail verdict or the provider error; an administrator gets the sentence of the core (`AiFailureExplainer`). A tool that crashes tells the model only that it failed; the detail goes to the log.
- Outgoing webhooks (Slack, Mattermost) go through the HTTP client of the core: the address is checked when it is saved and again on every connection, so a name that later resolves to a private address is refused.

## Development

```bash
vendor/bin/phpunit                                   # module test suite
node --test local/modules/CommerceAgents/Tests/js    # JavaScript tests
APP_ENV=test vendor/bin/phpstan analyse -c local/modules/CommerceAgents/phpstan.neon.dist --memory-limit=-1   # level 6, 0 error expected
vendor/bin/php-cs-fixer check --config=local/modules/CommerceAgents/.php-cs-fixer.dist.php      # coding style, 0 file expected
php Thelia cache:clear                               # after adding a hook, tool or command
```

Most tests run without a database: tools are tested against fake gateways, the runtime against a fake AI gateway, the runtime against a fake tool registry; `Tests/Tool/Registry` boots the kernel and checks the real registry. The trigger detection queries (`Tests/EventListener`, `Tests/Service/Run`) are the exception — they exercise real Thelia events and Propel fixtures through `Thelia\Test\IntegrationTestCase`, so they need the Thelia test database (`php bin/test-prepare` from the project root) and run from there, e.g. `vendor/bin/phpunit -c phpunit.xml.dist local/modules/CommerceAgents/Tests/Service/Run/AgentRunQueueTest.php`.

Adding a tool:

1. A read tool for the registry: implement `Thelia\Domain\Ai\Tool\AiReadToolInterface` under `Tool/Shopping` or `Tool/Admin`, behind a gateway interface, declare it with `#[AsAiTool]` (audience, right, risks), and add its capability to `RegistryToolCapabilities`. A tool carried by the visitor implements `Agent\Tool\ToolInterface` instead.
2. Alias the gateway interface to its Thelia implementation in `CommerceAgents::configureServices()`.
3. Write the unit test with a fake gateway. The tool is discovered on its attribute; `Tests/Tool/Registry/ModuleToolsRegistryTest` lists who is offered it.

## Known limitations

- UI and prompts ship in English, French, Spanish and Italian (`I18n/`) — narrower than the back-office theme's 21-locale set (`templates/backOffice/default-twig/translations/`). On the locales it does not cover (for example `de_DE`, `cs_CZ`, `nl_NL`) the screens fall back to readable English, with no raw translation keys; the Slack/Mattermost webhook URL and e-mail recipient field descriptions go through the translation domain like the rest of the module.

See `CHANGELOG.md` for the release notes and `docs/guide-exploitation.md` (French) for a short day-to-day operator guide.

## License

LGPL-3.0-or-later.
