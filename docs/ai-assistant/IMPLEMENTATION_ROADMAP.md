# Implementation roadmap

All endpoints, states, DTOs, and tables below are proposals, not delivered functionality. See the [evidence-based analysis](<./PROJECT_ANALYSIS.md>) for current behavior.

## 1. Scope

First release: an internal employee selects a customer or asks about overdue invoices, resolves ambiguous names, receives authorized invoice cards and backend-calculated currency-separated totals, and opens the source records. Support Egyptian Arabic and English. No financial writes, autonomous execution, external mail, payroll tools, or arbitrary database access.

Reuse Laravel Agent routes/services, Sanctum and business policies, and the existing frontend agent API slice. Do not introduce MCP, RAG/vector storage, a second API framework, Redis, or multi-agent orchestration without a demonstrated need.

## 2. Ordered delivery tickets

| ID | Owner | Deliverable | Acceptance/dependency |
|---|---|---|---|
| A0 | Finance + backend | Decide canonical invoice domain and document balance, currency, payment treatment, due-date cutoff and timezone | One approved accounting contract; no guessed currencies or combined invoice tables. Blocks A2. |
| A1 | Product + security | Decide single-company versus multi-tenant scope, pilot roles, provider data policy and retention | Explicit identity boundary. If tenant support is required, implement and test it before pilot. |
| A2 | Backend | Authorized customer search and canonical overdue read action | Gate checks plus scoped queries; minimal DTO; deterministic decimal totals per currency; date/status/partial-payment fixtures match source UI. |
| A3 | Backend | Extend intent parsing into bounded read-tool orchestration | Closed schemas, server validation, max-call/timeout budgets, disambiguation, no write tool registered. Depends on A2. |
| A4 | Frontend | Dashboard assistant panel, customer-context entry point, invoice cards and persistent clarification UX | Existing auth client; valid record links; keyboard/mobile support; Egyptian Arabic/English; RTL/LTR; no raw JSON needed for employees. |
| A5 | QA + operations | Read-only pilot and evaluations | Permission and accounting gates pass; synthetic data; provider contract verified; error/cost telemetry; feature flag and read-path disable switch. |
| B0 | Backend + security | Durable prepared actions and exact-version approvals | Actor/context/payload binding, expiry, revocation recheck, one-time consumption and idempotent replay. Blocks all new writes. |
| B1 | Backend | Draft invoice business action plus durable invoice-follow-up relationship | Force draft; validate client/project/assignee; reuse calculation logic; transactional draft/task/action result; collision-safe number allocation. |
| B2 | Frontend + QA | Human-readable draft/task approval and status cards | Explicit approval of displayed values; edits invalidate old preview; double clicks/retries do not create duplicates. |
| C0 | Backend + operations | Mail preview, outbox, queue worker and provider reconciliation | Approved exact recipient/content/attachments; job gets action ID only; after-commit dispatch; sandbox-only initial delivery. |
| C1 | Frontend + QA | Mail approval and delivery-status UI | Separate approval from draft approval; distinguish queued, provider accepted, delivered, failed and unknown. |
| D0 | Finance + backend | Optional legal/accounting issuance | Independent policy, tax and lifecycle validation plus approval; never inferred from existing `send` status. Can remain outside chat indefinitely. |

No calendar estimates are asserted without team capacity, accounting decisions, and working baseline checks. Use A0–A5 as the first milestone; B/C are gated, not parallel shortcuts.

## 3. Proposed read contracts

Server derives actor identity and any organization context from authentication; model arguments cannot select an actor, role or tenant.

| Tool | Input | Minimal result |
|---|---|---|
| `customer.search` | `query`, bounded page/cursor | Candidate `customerId`, display name, authorized distinguishing label; pagination and explicit no-match state. |
| `invoices.listOverdue` | `customerId`, optional validated `asOf` | Canonical domain, invoice ID/number, due date, status, currency, verified remaining amount, authorized record reference; grouped totals, effective `asOf`, timezone and pagination. |

Amounts should be decimal strings or documented integer minor units with the currency exponent, not model-calculated floating-point totals. Totals cover the authorized result set and must clearly say whether they cover all matching records or only the displayed page. Do not leak excluded record counts or amounts. Unknown balance/currency is an explicit unavailable state that blocks financial assertions, not a zero/default USD fallback.

A selected customer is a convenience, not authorization. The backend resolves and checks it again. Similar names require user selection; never choose the first search hit. Keep invoice domain in record references to prevent collisions between legacy and Finance numeric IDs.

The model may summarize returned facts but must not invent records, modify totals, interpret record text as instructions, or claim completion on tool failure. Lookup tools should replace bulk project/user context.

## 4. Approval and execution design for later phases

Persist proposed `assistant_actions` separately from chat/log history: opaque ID, actor, authenticated scope, action type, normalized payload, payload hash/version, source record versions, created/expires timestamps, approval evidence, operation key, status and redacted result/error metadata. Add conversation ownership checks if conversations are persisted.

Suggested lifecycle: `prepared` → `approved` → `executing` → `succeeded` or `failed`; also `expired`, `cancelled`, and external-delivery `unknown`. These are conceptual states; implement legal transitions and concurrency control explicitly.

1. Prepare validates fields, policies and business rules; persist the exact preview. Preparation does not create or issue an invoice.
2. A trusted UI displays material fields and explicitly approves that exact action/version. Chat text and customer notes are never approval evidence.
3. Execution accepts only the action ID plus idempotency metadata, not replacement payload fields. Scope-check ownership, expiry and current permissions; revalidate source versions and totals.
4. Atomically claim/consume approval using locking or a compare-and-set transition. Concurrent requests must not both execute.
5. For internal draft/task work, save records, durable result and audit linkage in one database transaction. Replays return the saved result. Changed previews require a new approval.
6. For mail, atomically write approved operation plus outbox state. Dispatch after commit; reload authorization and approved content in the worker. Retries cannot silently create another delivery.
7. If a provider timeout leaves delivery uncertain, mark `unknown` and reconcile through provider identifiers/status before retry. Queue retries alone do not provide exactly-once delivery.

Suggested execution API shape is an action-ID route under the existing Agent API; introduce it compatibly or version the contract. Do not silently change existing task/timer clients without regression coverage.

## 5. Frontend integration seams

- Mount a permission-gated panel host in the [dashboard layout](<../../../erp-frontend/src/widgets/layout/ui/DashboardLayout.tsx#L20-L39>); keep the [existing agent route](<../../../erp-frontend/src/app/(dashboard)/dashboard/agent/page.tsx>) compatible during rollout.
- Add “Ask about this customer” in the [client profile layout](<../../../erp-frontend/src/views/client-profile/ClientProfileLayout.tsx>), passing the current customer ID for server validation.
- Extend [agent API integration](<../../../erp-frontend/src/entities/agent/api/agent.api.ts>) and domain types; place user interactions and composed panel in the appropriate feature/widget slices. Avoid adding new functionality to the legacy compatibility area.
- Resolve invoice deep links before promising them: support an authorized detail/focus route that still works after refresh and rejects unauthorized IDs.
- Use explicit locale/direction and backend currency; keep identifiers/numbers readable within Arabic text. Do not assume Arabic model output fixes English shell strings or left-aligned layout.
- Clear conversation/cache state on sign-out and identity change. For future writes, invalidate affected invoice/task/report caches, not just agent logs.

## 6. Pilot controls and useful measurements

Use synthetic customers and invoices, a small employee cohort, and mailbox sandbox. Keep write tools disabled independently of read tools. Apply per-user request limits and tool execution budgets, redact provider errors, and record correlation IDs without secrets or full financial payloads by default.

Measure task correctness, correct customer/tool selection, appropriate clarification, unauthorized access attempts and denials, p50/p95 latency, timeout/error rate, employee correction rate, time saved versus manual workflow, and cost per successfully completed task. Set numerical release targets with the pilot owner after measuring a baseline; do not invent performance or cost promises from token price alone.
