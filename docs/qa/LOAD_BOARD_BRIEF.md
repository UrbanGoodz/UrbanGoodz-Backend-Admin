# Load board: what exists today, and where shipper billing would plug in

Read-only trace of the code at `claude/post-r4-fixes`, written before any billing work. Purpose: so the developer
building "shipper billing" (each shipper pays for its own loads on a shared route; the driver is paid in full) starts
from what is really there. Nothing here has been changed.

## 1. The pieces that exist

| Piece | Where | What it does today |
|---|---|---|
| Load record | `app/Models/UrbanGoodzLoadBoardLoad.php`, table `urban_goodz_load_board_loads` | One load: origin/destination, equipment, `payout_amount`, `driver_payout_amount`, `customer_price`, `platform_margin`, `processing_fee`, `accessorials`, `business_client_id` (the shipper), `assigned_driver_id`, timestamps, `delivery_proof`, `cancelled_at`, `cancellation_reason`, `metadata` (JSON). |
| Statuses | `UrbanGoodzLoadBoardLoad::STATUSES` | available, sourced, draft, under_review, recommended, offered, assigned, in_transit, picked_up, delivered, completed, cancelled, exception. |
| Service | `app/Services/UrbanGoodz/UrbanGoodzLoadBoardService.php` | `createLoad`, `acceptLoad`, `reassignLoad`, `updateStatus`, `placeBid`, `acceptBid`, `rejectBid`, `withdrawBid`, `completeWithEarnings`, `getEligibleDriversForLoad`. |
| Bids | `UrbanGoodzLoadBoardBid` | Drivers bid; admin accepts or rejects (`UrbanGoodzLoadBoardController@acceptBid`). |
| Shipper posting | `BusinessPortalController@loadBoardStore` / `loadBoardCancel` (`routes/business.php`) | A business client posts a load. It goes **straight to `available` with no payment step**. Cancel is allowed at any status except `delivered`/`cancelled`, with **no fee**. |
| Driver side | `UrbanGoodzDriverApiController` (`load-board`, `bid`, `my-bids`) and `UrbanGoodzDriverActiveJobsController` (`accept`) | Browse, bid, accept (self-serve). |
| Routes of packages | `UrbanGoodzDedicatedRoute` (one `business_client_id`) with `UrbanGoodzRoutePackage` (each has its **own** `business_client_id`) | Packages on one route can already belong to different business clients; this is the natural place for "several shippers on one route". |
| Driver pay price | `UrbanGoodzDriverPricingService::calculatePayout('logistics_loads', ...)` | Runs at `createLoad`; result saved in `metadata.driver_payout_amount`. |

## 2. How money moves today (this is the key finding)

- **Nothing charges a shipper.** `completeWithEarnings()` (`delivered` -> `completed`) does two things only:
  1. creates a **pending `UrbanGoodzDriverEarning`** for the driver (`effective_driver_payout`);
  2. writes an **inbound `UrbanGoodzPaymentLedger` row** (`payment_method = 'platform'`, `payment_status = 'pending'`,
     idempotency key `load_board_income_{id}`) recording what the shipper *owes*.
  That ledger row is a record, not a collection. No card is held, authorised or charged anywhere in the load flow.
- **Drivers are paid from earnings**, via `requestPayout` (pending earnings -> `UrbanGoodzPayoutSettings::quote`, weekly
  free, same-day with a fee). That path is admin-approved and is not Stripe Connect.
- **Stripe Connect is not finished on the account** (Stripe's checklist shows four steps open), so any design that needs
  Connect transfers to drivers is blocked until that is done.

## 3. Gaps against the spec

| Spec item | Today | Needed |
|---|---|---|
| Card hold at posting; load goes live only when authorised | Load goes `available` instantly | A `payment_pending` state (or flag) between post and `available`; authorise before it becomes visible. |
| Charge each load after proof of delivery | Ledger row only | Capture (or charge) per load when POD is accepted. |
| Multi-shipper route = one charge per shipper | Route has one client; packages carry their own | Group by `business_client_id` per route; one payment per shipper. |
| Driver sees one route total, a line per shipper | Earnings are per load/package | A route-level earnings summary built from the same earnings rows. |
| Shippers never see each other's loads/prices | Business portal is scoped by `business_client_id` for loads; route/package views must be re-checked | A test that fails the build if one shipper can read another's load, package or price. |
| One failed payment must not hold up the others | n/a | Per-load payment state; driver earning created from delivery, not from payment. |
| Cancel after claim: driver gets a share of the fee | Cancel is free at any stage | Fee rule, stored on the load, set by config, plus the shipper terms that say so. |
| Driver pay guarantee (UG pays first, collects later) | n/a | Optional; see decisions below. |

## 4. Reusable code (do not rebuild)

- `UrbanGoodzPaymentService` + `StripePaymentGateway`: manual-capture holds, idempotency keys, the `live_controlled`
  cap and allowlists, the `URBAN_GOODZ_LIVE_UNRESTRICTED` switch.
- `payments:reconcile-stripe-checkout` and `completePaidSession()` (idempotent completion pattern: claim the row with
  `is_paid = 0`, then run the hook once).
- `UrbanGoodzPaymentLedger` (already the load board's money record) and `UrbanGoodzWebhookEvent` dedup.
- `UrbanGoodzDriverEarning` and the payout request flow.

## 5. Decisions to settle before building (my recommendations)

1. **Authorisation holds expire (about 7 days).** A load posted for pickup later than that cannot stay held. Options:
   re-authorise on a schedule, or charge at posting and refund on cancel. Decide by the maximum "post to pickup" gap.
2. **Fees.** Every charge pays Stripe's percentage plus a fixed fee; many small loads cost more. Price the fee into the
   shipper's total or set a minimum load price.
3. **Pay guarantee: default OFF.** If it is on, it must be capped per shipper (history required, maximum exposure) and
   needs a collections process. Also note Stripe funds are not available instantly, so paying the driver first is a
   cash advance by UG.
4. **Card only in v1.** Keep an invoice/net-30 placeholder column, do not build it.
5. **Connect and legal.** Holding shippers' money until proof of delivery and splitting it with drivers is the kind of
   flow Stripe and a lawyer should confirm. Ask Stripe whether the existing manual driver payout is acceptable for this
   model or whether Connect is required first.
6. **Terms.** Shipper terms must state the cancellation fee and the driver share before any code enforces it.

## 6. Build rules that fit this codebase

- Everything behind one config flag, **off by default**, with `UrbanGoodzPaymentSettings` mode `sandbox` until the final
  real-phone check. Staging builds point at the live backend, so the flag is the only protection.
- Additive migrations only (new columns/tables; no renames or drops).
- Every money write is idempotent (key per load per event) and covered by a test, including the double-completion race.
- Mandatory tests: shipper A cannot see shipper B; B's failed payment does not delay A's or C's driver earning;
  cancellation fee split; hold expiry; refund on cancel; the reconciler finishes a paid-but-unreported capture.
- Run the existing suite, then add the new tests; do not touch the store-checkout gateway.
- Roll out in this order: single-shipper routes in test mode, then multi-shipper in test mode, then one real $1 load
  by the owner, then live.
