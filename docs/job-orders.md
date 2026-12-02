# Job orders: where things live

Read this before changing anything about job orders, so you only open the files that matter. Last updated 2026-12-02.

## Server (this repo)

| What | File |
|---|---|
| Shop side: list, detail, update, approve / reject, photos, archive | `app/Http/Controllers/Api/V1/JobOrderController.php` |
| Walk-in or from-appointment order (`POST jobs`) rules | `app/Support/WalkInOrderIntake.php` (request shape: `Requests/Store/StoreJobOrderRequest`) |
| Customer orders: repair request, order request, online service order, payment policy | `app/Http/Controllers/Api/V1/CustomerJobOrderController.php` |
| Online service order (`POST service-orders`) rules | `app/Support/ServiceOrderIntake.php` (request shape: `Requests/Store/PlaceServiceOrderRequest`) |
| Any edit or stage move (`PUT jobs/{job}`, board Next / Back / Hold / Resume) | `app/Support/JobOrderUpdate.php` |
| Payments, GCash verify / reject, discounts, deposit waiver | `app/Http/Controllers/Api/V1/OrderPaymentController.php` |
| Quotation, confirm, assignees, materials | `OrderFlowController` |
| Next / Back / Hold / Resume | `OrderProductionController` (calls `JobOrderUpdate`) |
| Cancel, refund, follow-up, delivery, claims, batches, rules | `Order{Cancel,Refund,FollowUp,Delivery,Claim*,Batch,Rules}Controller` |
| Group orders: people, lines, spreadsheet import, size counts | `JobOrderRosterController`, `Support/JobOrderRosterService`, `Support/RosterImportService`, `Support/SizeSummary` |
| Public tracker (`/track/{code}`) | `JobOrderTrackingController` |
| The model: statuses, quantity rules, deposit fraction, hiding money from staff | `app/Models/JobOrder.php` |

Each class lists its steps in order in the docblock at its top. Start there.

### Where each rule lives

- Branch access (a manager or staff member pinned to a branch): `Concerns/ChecksOrderAccess` (`branchAccessDenied`, `orderAccessDenied`).
- Ordering-flow checklist (confirm, start work, fitting needed): `Support/OrderReadiness`.
- Drop-off check for online repairs and alterations (no work until the shop checks the garment): `Support/GarmentCheck`.
- What is paid when (full / deposit / percent; design → service → shop): `Support/OrderRequirements`.
- Deposit gate before production ("No DP, No Cut"): `JobOrderUpdate::checkDeposit()`. Paid so far is always `total_amount - balance - discount_amount`.
- Rush fee: `Support/RushFee`. Design price: `Support/DesignPricing`.
- Order number and tracking code: `Support/OrderNumber`, `Support/TrackingCode`.
- Telling the shop (owner, branch managers): `Support/ShopActivityNotifier`. Emails that must not break a save go through `Support/SafeNotify`.

### Patterns to keep

- Intake and update classes check first and save after. Each step returns `?JsonResponse`, where null means it passed, and `check()` chains the steps with `??`, so the first problem is the answer.
- Don't throw `HttpResponseException` from a Support class. The catch-all renderer in `bootstrap/app.php` turns it into a 500.
- The online order form works the price out the same way as `ServiceOrderIntake::linesFromOrder()` / `totalUp()` (client `service-order/orderLines.ts` `unitFor`, `orderMath.ts`). Change both together.

### Known issues (not fixed yet)

- `balance` and `payment_status` are worked out in about 8 places with small differences: `OrderPaymentController` (pay, verify, discount add / remove, reject), `OrderBatches`, `OrderQuotation`, `OrderDeliveryController` and `GarmentCheckController`. Unifying them changes edge cases, so it needs a decision first.

## Client (`sutura-client/src`)

| What | Where |
|---|---|
| Online order form (customer) and walk-in form (shop) | `components/service-order/` (`useServiceOrder`, `orderSubmit.ts` → `service-orders`, `WalkInOrder` + `walkInSubmit.ts` → `jobs`) |
| Repair and from-appointment form (older) | `components/jobs/JobCreateForm.tsx` + `jobs/wizard/` (also posts to `jobs`) |
| Board and list | `app/dashboard/jobs/page.tsx`, `components/jobs/` (`useJobs`, `JobKanbanBoard`, modals) |
| Order page | `app/dashboard/jobs/[id]`, `components/jobs/useJobDetail.ts`, `jobs/detail/`, `jobs/financials/` |
| Sizes page | `app/dashboard/jobs/sizes`, `components/jobs/sizes/` |
| Customer's orders and tracker | `app/account/orders`, `components/account/orders/`, `components/shared/OrderTrackingView.tsx`, `app/track` |

## Tests

Run `php artisan config:clear` first, then `php vendor/bin/phpunit`, so the tests use in-memory SQLite and never the real database. On 2026-12-02 the suite had 375 tests, and 48 of them were already failing (old flows such as `WearerQuantityTest` and `PreProductionFlowTest`). Compare the list of failing tests before and after a change, not only the count.

The job order tests: `tests/Feature/Api/V1/` `JobOrderTest`, `CustomerServiceOrderTest`, `WalkInSameStepsTest`, `OrderPaymentRulesTest`, `PricingOptionUnitTest`, `BulkAndMultiGarmentSystemTest`, `OrderCriticalFixesTest`, `SizeSummaryTest`, `PreProductionFlowTest`, `WearerQuantityTest`, `BranchManagerFlowTest`.
