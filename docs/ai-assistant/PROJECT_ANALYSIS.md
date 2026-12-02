# Project and assistant readiness analysis

Reviewed 2026-11-30. Evidence is static source unless explicitly stated otherwise. “Missing” means not present in the reviewed assistant path, not necessarily absent from every deployment or external system.

## 1. Actual architecture

| Area | Observed implementation | Implication |
|---|---|---|
| Backend | Laravel 12, PHP constraint `^8.2`, Sanctum, Spatie permissions; [dependencies](<../../composer.json#L8-L27>) | Implement inside the existing modular PHP application; no second NestJS API needed. |
| Frontend | Next.js 16.2-compatible dependency range, React 19, TanStack Query, Axios, Zod; [manifest](<../../../erp-frontend/package.json#L14-L85>) | Existing dashboard and API infrastructure can host the assistant. Declared ranges are not deployed-version proof. |
| Organization | Incremental FSD migration; [migration guide](<../../../erp-frontend/MIGRATION.md#L1-L44>) | Preserve thin routes, existing slices, and generic shared infrastructure; do not combine assistant delivery with a broad migration. |
| Existing agent | Authenticated `/api/v1/agent` parse, preview, execute, logs; [routes](<../../app/Modules/Agent/Routes/api.php#L6-L13>) | Extend this feature rather than creating a competing assistant subsystem. |
| Model adapter | Responses API, structured JSON intent parser, 20-second timeout, configured default `gpt-4.1-mini`; [parser](<../../app/Modules/Agent/Services/AgentCommandParserService.php#L16-L47>), [configuration](<../../config/services.php#L38-L41>) | Already integrated at source level, but not yet a multi-turn tool-calling collections assistant. |
| Queue | Database queue is configuration default, with `after_commit=false`; [queue configuration](<../../config/queue.php#L16-L45>) | Reuse Laravel queue infrastructure when needed. Actual deployed driver/worker operation was not checked. |

## 2. Existing functionality versus the plan

| Requirement | Current state | Next step |
|---|---|---|
| Natural-language input | Arabic/English instructions and structured action parsing exist; [instructions](<../../app/Modules/Agent/Services/AgentCommandParserService.php#L50-L62>) | Add collections intents, bounded read tools, and persistent clarification context. |
| Tool execution | Only `project.create_tasks`, `project.start_timer`, `reports.get`; [dispatcher](<../../app/Modules/Agent/Services/AgentActionService.php#L29-L50>) | Add customer search and overdue reads first. |
| Permissions | Agent permission plus action-specific Gates; [task authorization](<../../app/Modules/Agent/Services/AgentActionService.php#L57-L72>) | Preserve these checks and add invoice policy plus row-level query scoping. |
| Dashboard interface | Action console with editable JSON, preview/result JSON, and recent logs; [console](<../../../erp-frontend/src/views/agent/AgentActionsPage.tsx#L143-L270>) | Add conversational UX and typed record cards, not just more JSON templates. |
| Invoice drafts | Legacy project invoice action saves `DRAFT`; [creation](<../../app/Modules/Client/Actions/CreateProjectInvoiceAction.php#L18-L33>) | Decide invoice domain before exposing creation. |
| Finance invoice items/tax | Separate Finance domain has items and calculated totals; [model](<../../app/Modules/Finance/Models/FinanceInvoice.php#L20-L73>) | Reuse domain calculations, but close currency/balance gaps first. |
| Durable approvals | Preview logs exist, but execute accepts a fresh action/payload; [controller](<../../app/Modules/Agent/Controllers/AgentActionController.php#L57-L108>) | Add immutable, expiring, single-use approved actions. |
| External email | Reviewed send methods change invoice status only; [Finance send](<../../app/Modules/Finance/Controllers/FinanceInvoiceController.php#L243-L255>), [legacy send](<../../app/Modules/Client/Actions/SendInvoiceAction.php#L15-L27>) | Do not label this as email delivery or legal issuance. Build separate preview/delivery workflow later. |
| Audit | Per-user payload/preview/result/error logs; [schema](<../../app/Modules/Agent/Database/Migrations/2026_06_03_000000_create_agent_action_logs_table.php#L11-L24>) | Add approval linkage, correlation, idempotency and redaction/retention. |
| Multi-company separation | Reviewed Agent schema and invoice models have no tenant field; application content search found no `tenant_id` or `company_id` | Establish whether “company” means a tenant or a CRM customer. Do not claim multi-tenant isolation is implemented. |

## 3. Priority findings

### P0 — Choose one source of invoice truth

There are two distinct domains, not one ready-made collections service:

- [Legacy Invoice](<../../app/Modules/Invoice/Models/Invoice.php#L38-L64>) stores amount, currency, status, due date and paid date; its creation contract is a total amount, not line items.
- [FinanceInvoice](<../../app/Modules/Finance/Models/FinanceInvoice.php#L20-L48>) stores line-item-derived totals and tax/discount fields; its [schema](<../../database/migrations/2026_05_06_100000_create_finance_invoices_table.php#L11-L31>) and [resource](<../../app/Modules/Finance/Resources/FinanceInvoiceResource.php#L14-L30>) do not expose currency or a payment-derived outstanding balance.

The assistant must not merge these tables, interpret invoice totals as verified remaining balances, or invent currency. Choose the active financial workflow with the finance owner; then define a canonical read adapter and any required schema changes. Finance is a reasonable candidate for line-item drafts, but the choice remains a business decision, not a confirmed fact from code.

### P0 — Preview is not a server-enforced approval

The [execute endpoint](<../../app/Modules/Agent/Controllers/AgentActionController.php#L76-L108>) validates and executes the submitted payload without requiring a stored preview identifier. Policies are rechecked by the service, which is useful, but there is no binding to the exact employee-reviewed payload, expiry, or single-use approval.

The [frontend preview gate](<../../../erp-frontend/src/views/agent/AgentActionsPage.tsx#L118-L140>) compares a browser request key. That is UX protection, not backend authorization. A direct API caller can skip preview. Require persisted action execution by ID before financial writes or email.

### P1 — Replays can create duplicates or reverse timer intent

[Task creation](<../../app/Modules/Agent/Services/AgentActionService.php#L108-L142>) uses a transaction but creates new rows on each execution. No request idempotency key or unique operation identifier is enforced in this assistant flow. [Timer execution](<../../app/Modules/Agent/Services/AgentActionService.php#L185-L197>) calls a toggle, so replaying `project.start_timer` can stop an active timer rather than safely repeat “start.”

Keep timers out of the collections MVP. Add operation-level idempotency and explicit start/stop semantics before expanding these writes.

### P1 — Overdue semantics need one authoritative definition

[Legacy `isOverdue`](<../../app/Modules/Invoice/Models/Invoice.php#L118-L125>) considers an explicit overdue status or a sent invoice with a past due-date timestamp. The [scheduled marking action](<../../app/Modules/Client/Actions/MarkOverdueInvoicesAction.php#L14-L18>) uses dates strictly before today. [Finance `isOverdue`](<../../app/Modules/Finance/Models/FinanceInvoice.php#L123-L126>) checks only sent invoices with a past date, despite the Finance schema allowing an overdue status.

These implementations can disagree, particularly on due-today and already-overdue records. Resolve business timezone/date boundaries before exposing “overdue” totals; do not quietly choose a new assistant-only definition.

### P1 — Context disclosure and coverage are broader/narrower than useful

The [parser context](<../../app/Modules/Agent/Services/AgentCommandParserService.php#L89-L136>) sends up to 50 visible projects, up to 30 tasks per project, and up to 100 user IDs/names. Project visibility is checked, but the user query is not narrowed to the current task or project. Older projects and users beyond the limits may not be represented.

Replace bulk context with purpose-limited, authorized lookup tools. Record data-processing/retention choices before sending customer financial data to a provider. Do not treat omitted context as proof a record does not exist.

### P1 — Strict provider schema needs live contract verification

The [parser schema](<../../app/Modules/Agent/Services/AgentCommandParserService.php#L142-L169>) requests `strict=true` while leaving nested `payload.additionalProperties=true`. This is a provider-compatibility risk that mocked responses do not establish as valid. Use per-action closed schemas or typed tools, and test the exact request against the selected provider. This review did not make a live call or observe a provider rejection.

### P1 — Audit is not yet an atomic action ledger

Success logs are inserted after service execution, while parsing/preview failures occur outside the execute catch; [controller](<../../app/Modules/Agent/Controllers/AgentActionController.php#L23-L108>). A successful write followed by logging failure can be reported as failure, inviting a duplicate retry. Permission middleware rejections also occur before controller logging.

Persist an operation record before work, commit internal write results with its terminal state, and separately capture denied/invalid attempts with redacted metadata. Do not store raw provider error bodies as a default audit practice; [parser error handling](<../../app/Modules/Agent/Services/AgentCommandParserService.php#L43-L45>) currently includes the response body in an exception.

### P1 — Existing reminder recipients bypass invoice row visibility

The [reminder dispatcher](<../../app/Modules/Reminder/Services/ReminderDispatchService.php#L91-L106>) selects all `view_finance` users, then sends matching invoices to that same recipient set without per-invoice policy checks. The [notification](<../../app/Modules/Notification/Notifications/FinanceInvoiceDueReminderNotification.php#L24-L50>) includes invoice/client identifiers and amounts. In contrast, [FinanceInvoicePolicy](<../../app/Policies/FinanceInvoicePolicy.php#L20-L28>) requires invoice permissions and record access.

This is an existing source-level disclosure path for recipients who can view finance but cannot view a particular invoice. It was not exercised against live accounts. Report it separately; do not reuse this recipient selection for assistant email or broaden assistant permissions to match it. No unrelated fix was made.

### P1 — Follow-up linkage and record navigation need explicit support

[Project tasks](<../../app/Modules/Project/Models/ProjectTask.php#L41-L56>) have project/milestone relationships but no invoice reference in their writable fields. An invoice-related follow-up must have a durable, domain-qualified relationship, not just an invoice number in free text. Frontend review found invoice access through a list/edit modal rather than a dedicated detail route; verify or implement an authorized record focus/deep link before promising invoice-card links.

### P2 — Frontend localization and test setup need scoped preparation

The [dashboard shell](<../../../erp-frontend/src/widgets/layout/ui/DashboardLayout.tsx#L20-L39>) is a suitable panel host, but uses physical-left margins. [Currency formatting](<../../../erp-frontend/src/shared/lib/formatters.ts#L19-L26>) defaults to USD and `en-US`; assistant cards must receive authoritative currency and an explicit display locale. Arabic input alone does not establish bilingual/RTL product support.

The [Playwright server configuration](<../../../erp-frontend/playwright.config.ts#L77-L82>) waits on port 5173 while [the dev script](<../../../erp-frontend/package.json#L5-L12>) is plain `next dev`, which normally uses port 3000. Align this before claiming browser acceptance coverage. This mismatch was inspected, not reproduced; no application tests were run.

## 4. Assessment of the two supplied plans

The shared proposal is directionally strong: one bounded workflow, deterministic backend tools, ambiguity handling, independent approvals, no arbitrary SQL, no automatic sending, and a read-first rollout. Those principles should remain.

Necessary project-specific corrections:

1. An Agent module and dashboard console already exist; reuse them.
2. Customer lookup and financial reads are new assistant capabilities, not existing registered tools.
3. Invoice domain, currency, balance and overdue semantics are prerequisites, not implementation details to guess.
4. “Two companies” cannot be tested as tenant isolation merely by creating two CRM clients. If the product is single-company, test customer/project/portal isolation instead and explicitly defer multi-tenancy.
5. Existing invoice `send` is a status transition; distinguish draft approval, financial issuance, provider acceptance, and delivery.
6. The additional model names/prices in section 7 are unverified recommendations. Current code uses another configurable default; select through provider verification and bilingual evaluations, not document claims.
7. Queue infrastructure already exists in source. Focus later work on durable delivery state and after-commit dispatch, not installing Redis or another backend framework.

## 5. Decisions inspection cannot settle

Finance owner: which invoice domain is authoritative, whether partial payments are supported, currency source, overdue rules, and what legal/accounting issuance means.

Product/security owner: single-company versus multi-tenant product, permitted data sent to the model, transcript retention, pilot users, approval lifetime, and emergency write disablement.

Operations owner: approved provider/model/account/region, mail provider and sandbox, actual database/queue deployment, worker supervision, and delivery reconciliation capabilities.

These are implementation sign-offs, not reasons to delay producing the analysis or to guess business rules.
