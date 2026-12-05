# Urban Goodz: what makes it the best it can be

Ranked by (impact on launch and growth) over (effort), grounded in what the code and the live system actually do today.

## 0. Launch blockers (fix before spending on growth)
1. Stripe test webhook signing secret installed (user), then an end-to-end QA payment: hold -> cancel -> hold released.
2. Cron every minute (stranded tick, Order Anywhere dispatch and offer windows assume it). Host currently runs it every 5.
3. Customer, driver and vendor app builds with signing keys; phone checks of Skylar (2D), driver reimbursement screen,
   notification preferences, Stranded flows.
4. 11 pending driver applications (Monique now flags them); QA order 100013 cleanup, then drop MONIQUE_DELAYED_ORDERS_ACTION=ask.
5. Settings only the owner can supply: MAIL_FROM_ADDRESS, server map key, ORDER_ANYWHERE_MARKUP_PERCENT, SMS provider.
6. A STAGING environment. Everything so far was deployed straight to production by build-beside-and-swap; it worked, but one
   more person-made mistake is one outage. Staging + a nightly off-host backup copy + error tracking (Sentry-style) is the
   cheapest insurance in this list.

7. DEPENDENCY SECURITY: `composer audit` reports 88 advisories across 24 packages, including 4 rated critical
   (phpoffice/phpspreadsheet x2, laravel/framework x1 [locked at 12.50.0; a patch release fixes it], mtdowling/jmespath.php x1)
   and many high (league/commonmark, guzzle, symfony http-foundation/kernel, dompdf, phpseclib, aws-sdk). A patch-level
   `composer update` of those packages, run through STAGING with the full test suite, is a launch-week task. Exposure depends
   on use (spreadsheet import/export, markdown, PDF), so check which are reachable from user input first.

## 1. Stranded: better than a roadside club
- Free to ask, optional reward (done). Add: one-tap SOS that shares live location with chosen contacts; check-in timers.
- A membership ("Stranded Plus") using the existing member-fee settings: priority dispatch, pre-priced tows, covered fees.
- A real professional network: tow/mechanic onboarding, insurance docs, transparent quotes and ETAs, bidding when more than one answers.
- Coverage map for ops: where requests have no responder, to recruit Samaritans and providers where they are needed.
- Light requester path (ask first, verify while help is on the way) so verification never delays an emergency.
- Helper recognition: badges, streaks, "Samaritan of the month", points redeemable in the marketplace.
- Low-signal fallback (SMS), in-app chat, photo of the vehicle/plate, a live ETA that is honest.
- B2B: apartment complexes, rideshare/delivery fleets, employers, credit unions and insurers as channel partners.

## 2. Order Anywhere
- Paste a product link or snap a photo -> instant quote (the AI can read it).
- Transparent price breakdown, substitutions the customer approves in-app, scheduled and recurring orders, tips, ratings.
- Instant driver payouts, stacked/batched orders, surge-free "busy zone" incentives for drivers.

## 3. Creator Commerce (TikTok-style)
- DONE (backend): a real For You feed (smoothed engagement, freshness, follows, past likes, fair look for new reels, seen-reels sink,
  one creator cannot fill the screen, blocked/reported hidden, stable paging; sort=latest keeps the old order; dials in
  config/urban_goodz_feed.php). NEXT: watch-time and skip signals from the app, saves/purchases as signals, autoplay, infinite scroll.
- Shoppable tags that go straight to checkout; live shopping; creator storefronts.
- Video pipeline: transcoding, thumbnails, AI moderation before publish; creator tiers and fast payouts; affiliate attribution.

## 4. Skylar and Monique
- Skylar: memory (reorders, favourites, birthdays), proactive nudges, voice ordering, Spanish. Monique: weekly board-style
  brief, anomaly and fraud alerts, cash-flow forecast; widen her autonomy ladder as her actions prove themselves.
- Rigged 3D body of the real Skylar (today the only rig is the executive's).

## 5. Platform
- Admin 2FA, audit log, data export/delete requests (CCPA), accessibility pass, image CDN, feature flags, staged rollouts.
- Unified wallet/loyalty/gift cards, referral engine, in-app support with response-time targets.

## 6. Load board: shipper billing, then social-media sourcing (decided Dec 2026: launch first, build these after)
Read `docs/qa/LOAD_BOARD_BRIEF.md` first: today NOTHING charges a shipper (completing a load only creates a pending driver
earning and a pending ledger row). Order of work, each its own release behind a flag that is off by default:

**6a. Shipper billing (Release 12).** Each shipper pays for its own loads; the driver is paid in full.
- Card hold at posting (load goes live only after the hold); capture per load after proof of delivery; one charge per shipper
  on a shared route; driver sees one route total with a line per shipper; one failed payment never delays the others.
- Cancellation after a driver claims the load: a fee, with the driver's share, written into shipper terms first.
- Decide first: holds expire after ~7 days (re-authorise, or charge at posting and refund); fee handling on small loads;
  pay guarantee OFF by default (if on: capped per shipper, history required, collections process); card only in v1 with a
  net-30 placeholder column; confirm with Stripe/legal whether the existing manual driver payout is acceptable without
  Connect (Connect is not finished on the account).
- Mandatory tests: shipper A can never see shipper B's load/package/price; B's failed payment does not delay A or C;
  cancellation split; hold expiry; refund on cancel; the reconciler completes a paid-but-unreported capture.
- Reuse: `UrbanGoodzPaymentService` (manual capture, `live_controlled`, `URBAN_GOODZ_LIVE_UNRESTRICTED`), the idempotent
  completion + reconciler pattern, `UrbanGoodzPaymentLedger`, webhook dedup, the driver earning/payout flow.
- Rollout: single-shipper routes in test mode, then multi-shipper in test mode, then one real $1 load, then live.

**6a-2. Shipper pricing and plans (decided direction, Dec 2026; set the numbers after ~50-100 real loads).**
Not a monthly fee for everyone: this is a two-sided marketplace and casual, price-sensitive shippers (the social-media
kind) will not pay a subscription before they have seen value; fewer shippers means fewer loads and drivers leave.
- **Pay as you go** (default): a platform fee on each load (percentage with a minimum). Launch offer: first 3 loads with no
  platform fee. A "free trial" never means a free load (the driver is always paid); it means our fee is waived. Card on file.
- **Route plan** (shippers with recurring/multi-stop routes): 30-day free trial, then a monthly fee. Includes the route
  builder, recurring schedules, a lower per-load fee, a dedicated driver pool and reporting.
- **Business**: invoicing/net-30, API, priority drivers (the placeholder column from 6a; not built in v1).
- Price the Route plan below what a typical route shipper saves: monthly fee < (pay-as-you-go fee - plan fee) x loads per
  month x average load value. Decide the pay-as-you-go fee and what the plan includes BEFORE building.
- Trial rules (auto-renewal / negative-option laws, chargeback avoidance): card at signup, no charge until the trial ends,
  clear renewal price and date shown at signup, a reminder email ~7 days before the trial ends, one-click cancel.
- Build on top of shipper billing (6a), using Stripe's subscription billing for the monthly part and per-load charges for
  the rest; check whether the existing store-subscription module (`subscription_*` settings) can supply the plan/trial
  plumbing before writing new code. Launch with pay-per-load only.

**6b. Social-media sourcing (after billing; it depends on verified, paying shippers).** No scraping of Facebook/Instagram/
TikTok/X (breaks platform terms, gets blocked, legal exposure, scam-heavy). Shippers come to us through consent-based paths:
1. "Add from a post" in the admin: paste a post's text or a screenshot -> the existing AI parser
   (`LoadBoardNLPService::parseLoadFromText`, plus a vision step for screenshots) -> a DRAFT load with the shipper's contact
   -> a person reviews -> the shipper gets a message with our link to confirm and pay.
2. A public "Post a load" page and QR code (no account to start; card authorised before the load goes live). We share the
   link in our own posts/ads and when replying to a shipper's public post.
3. An inbound Messenger/WhatsApp Business number: shipper messages us, the AI builds a draft load. Inbound only; outbound
   needs opt-in and approved templates.
4. A forwarding mailbox (e.g. `loads@`) on the existing email ingestion.
5. A referral reward using the existing `LoadPartnerReferral` record.
Guard rails: take a load only with the shipper's consent via our link, never republish their post; verify the shipper and
hold their card before the load is visible to drivers (the main defence against fake loads and double brokering);
no bulk unsolicited texts or calls (TCPA), mind CAN-SPAM for email.

**6c. Existing partner connectors.** DAT and Truckstop adapters work once credentials exist; Direct Freight, Trulos,
TruckSmarter, Trucker Path and TB Load are fail-closed ("awaiting partnership agreement and API credentials"). TrukTek's
public board works without credentials but is read-only. Pursue partnerships in parallel; they are business work, not code.
