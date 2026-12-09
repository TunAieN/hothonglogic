# Support ownership and handoff

This addition keeps the existing customer Support / operational Incident split, public plan approval, source execution services and wallet settlement controls. The UX reference archive supplies layout examples only; its sample records are not application data.

## Install

Back up the target database and restore the backup into an isolated instance before any production schema change. Confirm the target identity and review the migration preview. Apply only `logistics-backend/database/migrations/2026_12_05_000087_add_order_purchase_ownership.php`; do not run all pending migrations. Migration 000086 and the earlier Support migrations must already exist.

`order_purchase_assignments.order_id` is the primary key, enforcing at most one buyer per whole Order. Restrictive foreign keys reference Order, owner and assigning user. Owner/acceptance index, assigned/accepted/started timestamps and optimistic version support the work queue. No legacy owner is inferred from shop creator or confirmer. Rollback intentionally refuses to drop operational ownership history; roll source forward or restore a verified backup under an explicit recovery plan.

Use normal application credentials at runtime. The Windows deployment wrapper uses the already provisioned, process-scoped migrator secret. It verifies production identity and backup integrity, previews the one migration, fingerprints all existing tables, and restores runtime credentials. Its host paths and server identity are intentional safeguards; other hosts must supply their own reviewed operator procedure, never copy production secrets.

## Permissions and daily operation

* Buyer: active `sales` employee with `orders.read` and `orders.update`. The responsible buyer accepts the entire Order, including every shop/SKU/tracking. Shop `created_by` and `confirmed_by` remain separate actors.
* Buyer coordinator: `orders.read` plus `orders.purchase.assign`. Grant this narrow permission through the existing role management process to designated coordinators only. Existing `all` administrators already qualify. No role grants are automatically added by this migration. Assignment and handoff require a reason and version; audit retains both people, actor and timestamps. Handoff resets acceptance while preserving the earliest processing timestamp.
* CSKH: existing Support read/update/assign permissions and correct case scope. Keep the case manager while sending independent work to departments. Sales work can prefer the Order buyer, an explicit eligible employee, or the department queue. An unavailable owner falls back to the queue without changing ownership.
* Specialist: existing scoped Support department permissions. Open **Công việc của tôi / Hàng đợi bộ phận**, claim, inspect source, upload private evidence, report the work/result/recommendation/missing information, then return the result. Completing work does not close the case, post money or approve a plan.
* CSKH reviews the returned result or requests clarification. Clarification creates another required work item; completed evidence is retained. Required verification work must finish before a final proposal or publication. A clarification after a public plan makes that plan outdated.
* Coordinator can transfer active Support work with a reason, independently of Order ownership. Server locks and rechecks ownership when claiming, updating or uploading evidence.
* Accountant continues using the existing independent propose/review/approve/execute/reconcile wallet flow. Support handoff grants no financial authority.

## SLA

Configure `support_center.first_response_minutes` by case priority and `support_center.work_sla` by kind. The default acceptance/work/wait limits are 60/480/1440 minutes; shop, warehouse and finance have separate profiles. Newly created cases snapshot the first-response deadline in their creation audit. Existing cases are not retroactively given a deadline.

`support-center:check-sla` is registered every five minutes inside the business-write guard. Run Laravel's scheduler using the host's existing service configuration. `artisan schedule:list` verifies registration, not that the host service is running. Overdue work notifies the current manager and authorized coordinators for that department; first-response warnings target CSKH coordinators. No broad employee broadcast or automatic buyer reassignment occurs. Warnings are deduplicated by work version/stage or case first response. A public staff reply or published public plan satisfies first response.

## Customer self cancellation

Use the existing customer session, not staff authentication. Eligibility requires an owned customer-portal submission in `pending`/`awaiting_deposit`, no acceptance/start, source purchase, goods, delivery, invoice, locked financial processing, confirmed receipt, wallet application, ledger or outstanding refund. Pending/completed payment intents and unresolved callback events block cancellation. Ambiguous legacy or inconsistent deposit records fail closed and offer CSKH support.

Assignment alone does not prevent self cancellation before acceptance. Cancellation locks Customer → Order → vouchers, repeats eligibility, cancels only unused deposit vouchers through the financial service, marks Order cancelled and records audit/notification. The same UUID can safely retry; different contents conflict. No refund or wallet posting is created. A late SePay receipt for a cancelled source is retained for reconciliation; never silently revive or credit it.

## Endpoints

| Route | Purpose |
| --- | --- |
| `GET /api/purchase-ownership` | Bounded Order ownership queue |
| `GET /api/orders/{order}/purchase-owner` | Assignment, eligibility and permitted staff |
| `POST /api/orders/{order}/purchase-owner` | Assign/handoff/accept with version and UUID |
| `GET /api/support-cases/my-work?scope=mine\|queue` | Department scoped work inbox |
| `POST /api/support-cases/my-work/{work}/claim` | Versioned exclusive claim |
| `POST /api/support-cases/my-work/{work}/update` | Specialist report and evidence selection |
| `POST /api/support-cases/{case}/work-items` | Owner/queue/person assignment |
| `POST /api/support-cases/{case}/work-items/{work}` | Existing work or coordinator transfer |
| `POST /api/support-cases/{case}/work-results` | CSKH review or clarification |
| `GET /customer-portal/orders/{order}/self-cancellation` | Owned Order eligibility |
| `POST /customer-portal/orders/{order}/self-cancel` | Repeat-safe guarded cancellation |

Existing private evidence, public plan, customer acceptance, resolution and finance endpoints remain authoritative. Business write middleware applies to mutations; customer cancellation is throttled. Customer responses do not expose staff ownership audit, private reports or internal evidence.

## Verification and recovery

Run backend tests only against the approved isolated MySQL test database. Never run business fixtures against production. Real worker concurrency tests cover owner competition, duplicate cancellation, acceptance/cancellation, work claim and payment callback/cancellation. Existing wallet concurrency and business regression suites remain required. Run the Customer Vitest suite, the Admin Support suite using `tests/supportMaster.vitest.config.mjs`, and both production builds. Keep private backup, test logs, session material and real screenshots outside source control.

On version conflict, reload and review; do not blindly overwrite. On callback reconciliation, accountants inspect the retained receipt through the existing process. On deployment fingerprint mismatch, stop and inspect the recorded changes; no automatic destructive rollback is performed.
