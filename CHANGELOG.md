# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [0.24.0] - 2026-12-21

### Added
- Fiscal receipts from WayForPay (`CHECK_STATUS` v2 `prroLink` / `prroNumber`) and Hutko (`get_kkt_logs`, PDF from `kkt/ereceipt/check`). Checked live only on the test merchants, without a PRRO
- `FiscalReceipt::$number`, `$receiptUrl`, `$pdfUrl`, `$expiresAt`. Monobank fills `receiptUrl` and `pdfUrl` with the Checkbox receipt (`check.checkbox.ua`) when Checkbox is the register — they open at once, unlike `taxUrl`

### Changed
- `FiscalReceipt::$type` is nullable: `null` when the gateway doesn't tell (WayForPay after a refund)

## [0.23.0] - 2026-12-21

### Added
- `Contracts\ProvidesFiscalReceipts`, `DTO\FiscalReceipt`, `Billing::fiscalReceipts()` and `Billing::providesFiscalReceipts()` — the fiscal receipts the gateway's PRRO registered for a payment (sale, return), with the tax authority link. Monobank: `GET /api/merchant/invoice/fiscal-checks`
- `invoices.auto_except_gateways` — gateways whose payments get no automatic invoice or receipt

## [0.22.0] - 2026-12-20

### Added
- `Subscription::undoCancellation()` and `SubscriptionCancellationUndone` — withdraw a cancellation at period end before `cancels_at`: the subscription renews as before, nothing is charged. Not for provider-managed rows (`NotSupportedException`)

## [0.21.0] - 2026-12-20

### Added
- `SubscriptionCancellationScheduled` — a cancellation at period end was asked for: fired by `cancel()` (once) and by a provider snapshot newly setting `cancels_at` on a running row. `SubscriptionCancelled` still fires when access actually ends

## [0.20.0] - 2026-12-18

### Added
- `ChargeOptions::$customerPhone` — WayForPay `clientPhone`, checkout and saved-card charges

### Changed
- `customerEmail` now reaches saved-card charges too, so their receipts get mailed: Monobank `merchantPaymInfo.customerEmails` on `wallet/payment`, WayForPay `clientEmail` on `CHARGE`, Hutko `sender_email` on `/api/recurring`, Stripe `receipt_email` on the PaymentIntent

## [0.19.0] - 2026-12-18

### Added
- `billing_payments.payment_method_id` — the saved card a charge went through: set by `chargeWithMethod()` and by every driver's card-saving webhook. `Payment::paymentMethod()`
- `billing.default_card` — `new_card` (as before) or `last_payment`: the card of the latest successful payment becomes the default; a late webhook of an older payment doesn't move it back
- `billing.renewal.card_fallback` — a failed renewal's retries go through the other saved cards (default first, then the newest, wrapping around), off by default
- `PaymentMethod::inChargeOrder()` — a billable's non-expired cards in that order

## [0.18.0] - 2026-12-18

### Added
- `icon` on a receipt line — a public `https` URL of the line's picture on the gateway's payment page: Monobank `basketOrder[].icon`, Stripe Checkout `product_data.images`, Paddle `product.image_url`. WayForPay, LiqPay and Hutko have no such field and ignore it. Renewals read it from `prices.meta['receipt_icon']`, next to `receipt_name` and `receipt_sku`

## [0.17.0] - 2026-12-17

### Added
- `Billing::resolveAmount(Money $amount, string $gateway)` — the gateway's money for a sum with no `Price` behind it (a balance top-up of any size, an order total): as-is when the gateway accepts the currency, else converted by the bound `CurrencyConverterContract`, else `BillingException`. `convertedFromAmount` is the whole original sum, ready for `payments.converted_from_amount`. `resolveChargeAmount()` now delegates its conversion step to it
- `PaymentMethod::makeDefault()` — lets a customer pick which saved card renewals charge; demotes the previous default of the same billable and gateway in one transaction. Saving a new card uses it too

## [0.16.0] - 2026-11-11

### Added
- **The price before conversion on invoices and receipts.** A payment converted for the gateway keeps the original amount in the new `payments.converted_from_amount` column (minor units, the whole payment; `ResolvedAmount::$convertedFromAmount` per unit, stamped by renewals). Documents snapshot it with the currency, rate and rate date into `extra['conversion']`; `InvoiceDocument::$conversion` gives it formatted, and the default templates print it under the total ("List price: $29.00, rate 41.88 as of Nov 7, 2026"). Without `converted_from_amount` nothing is printed — the amount is never re-derived from the rate
- An unpaid invoice is stamped "Unpaid" (`status_issued`), its total reads "Amount due" (`total_due`), the pay link is a button with the amount (`pay_button`) and a seller with an IBAN gets the transfer reference "Invoice No. …" (`purpose`, `purpose_text`)
- `payments.converted_from_amount` column, in the existing `billing-migrations-core` migration group

## [0.15.0] - 2026-11-09

### Added
- **Voiding an unpaid payment.** `Billing::voidPayment($payment)` invalidates the checkout on the gateway (new opt-in `Contracts\VoidsPayments`, capability `voids`), marks the row `canceled` with `voided_at`, clears `payment_url` and fires the new `PaymentVoided` event — not `PaymentCanceled`, so a voided renewal doesn't start dunning. A voided payment is final: the pay link (`billing.pay`) sends it to `return_urls.failed` instead of re-issuing it, `charge()` throws, a late `failure`/`expired` callback is ignored, and only `success` (money that arrived anyway) still makes it `paid`. Refused: paid payments, refund rows, off-session charges awaiting their webhook; a live checkout on a driver without `VoidsPayments` throws `NotSupportedException`. Drivers: Monobank (`/invoice/remove`, a refusal checked against `/invoice/status`), Stripe (`/checkout/sessions/{id}/expire`, checked against the session's status), Paddle (transaction → `canceled`, checked against its status) and Fake (its page answers 410). LiqPay, WayForPay and Hutko have no API for it (WayForPay and Hutko checked on their test merchants). The cached LiqPay form page (`billing.checkout-form`) of a voided payment answers 410
- `payments.voided_at` column, in the existing `billing-migrations-core` migration group

## [0.14.1] - 2026-10-30

### Fixed
- The pay link (`billing.pay`) answered 405 when opened with POST, as Instagram's in-app browser on iOS does with a link shared in a direct message. It now accepts GET and POST

## [0.14.0] - 2026-10-28

### Added
- **Checkout rate limit** against card testing: `checkout_rate_limit.max_attempts` checkouts per `decay_minutes` (`BILLING_CHECKOUT_RATE_LIMIT`, `BILLING_CHECKOUT_RATE_LIMIT_DECAY`), counted by `charge()` and `startSubscription()` per billable and per `ChargeOptions::$customerIp`, and by the pay link (`billing.pay`) per visitor IP on every re-issue. Over the limit `TooManyCheckoutsException` (extends `BillingException`, renders as 429 with `Retry-After`). Off-session charges and `initiation: Automatic` are not counted. Off by default
- The webhook route is limited by default: `webhook.rate_limit` requests per minute per gateway and IP (`BILLING_WEBHOOK_RATE_LIMIT`, 600) answered 429 above it, and `webhook.max_payload_kb` (`BILLING_WEBHOOK_MAX_PAYLOAD_KB`, 1024) answered 413 before the body is stored. `null` disables either; `webhook.middleware` runs after the built-in throttle

## [0.13.1] - 2026-10-27

### Fixed
- The return route (`billing.return`) sent every customer coming back through the gateway's single return URL (Monobank, LiqPay, WayForPay, Hutko) to `return_urls.success`, a declined card included. It now picks the page by the payment's status — `paid` → `success`, `failed`/`canceled` → `failed`, still `pending` → the URL's outcome — after one status poll (`ChecksPaymentStatus`, deduplicated like `billing:reconcile-pending-payments`) for a `pending` payment with an `external_id`. The final URL also carries `status={status}`

## [0.13.0] - 2026-10-23

### Added
- **A failed payment records why.** `payments.failure_code` and `payments.failure_message` hold the gateway's own reason, filled from the decline callback and the status poll: WayForPay `reasonCode`/`reason`, Monobank `errCode`/`failureReason`, LiqPay `err_code`/`err_description`, Hutko `response_code`/`response_description`, Stripe `last_payment_error.decline_code` (else `.code`)/`.message`. `Payment::failureReason()` gives both for a person to read (`Insufficient funds (1104)`). Never guessed: a field the gateway didn't send stays `null`; `canceled` gets no reason; a row paid after a decline has both cleared by `transitionTo()`. Custom drivers: `AbstractGateway::failureFrom()`
- `payments.failure_code` and `payments.failure_message` columns, in the existing `billing-migrations-core` migration group

## [0.12.11] - 2026-10-07

### Fixed
- `billing.pay` opened for an off-session charge still waiting for its webhook (`chargeWithMethod()`, a renewal — `pending`, with `external_id`, without `payment_url`) issued a new checkout: on Monobank and Stripe the customer could pay the same payment a second time, on Hutko, LiqPay and WayForPay it failed with a duplicate order id. It now redirects to `return_urls.success`, like a paid payment

## [0.12.10] - 2026-10-07

### Fixed
- `charge()`, `chargeWithMethod()`, `refund()` and `Billing::driver()` with a payment without a gateway (`gateway` null) threw a `TypeError`; they now throw `BillingException` like an unregistered gateway name
- The CHANGELOG entries of 0.5.0 and 0.6.0 named migration groups that don't exist (`billing-migrations-payments`, `billing-migrations-prices`); corrected to `billing-migrations-core` and `billing-migrations-subscriptions`

## [0.12.9] - 2026-10-07

### Fixed
- `billing:reconcile-pending-payments` measured a payment's age from `created_at`, so a checkout re-issued through the pay link on an old row was written off at once on gateways without status polling. The age now runs from `updated_at`, and such a gateway's payment is not written off while its `payment_url_expires_at` is in the future
- A pending Monobank or Stripe payment that was never charged (`external_id` null, e.g. created for an emailed pay link) was polled with an empty reference and reported an error every 15 minutes. It is skipped until the gateway gives it a reference

## [0.12.8] - 2026-10-07

### Fixed
- Deleting a price or a plan deleted every subscription on it through the database cascade, paid ones included. `Price::delete()` and `Plan::delete()` now throw `BillingException` while subscriptions exist, and the subscriptions migration restricts the delete. Existing databases keep the cascade for raw deletes — see the upgrade guide

## [0.12.7] - 2026-10-07

### Fixed
- `resume()` after a pause longer than the period: the renewal advanced from the old period end, which stayed in the past, so `billing:process-recurring-charges` charged again on every run until the period caught up with today. A period that ran out during the pause now restarts at the resume — one charge, the new period from then on
- `cancel()` (at period end) on a trial cancelled it immediately. It now schedules `cancels_at` at `trial_ends_at`; paying for the trial before then clears it

## [0.12.6] - 2026-10-07

### Fixed
- `billing:health` without an argument reported every built-in gateway the app never configured as DOWN and exited 1, so a monitoring cron always failed. Gateways with none of their secret credentials set are now listed as "not configured" and skipped

## [0.12.5] - 2026-10-07

### Fixed
- A package-managed subscription on a gateway that can't charge off-session (Paddle, a custom driver without `TokenizesPaymentMethod`) was skipped by `billing:process-recurring-charges`, stayed `active` past its period and kept access for good. It now goes through dunning like a subscription without a saved card

## [0.12.4] - 2026-10-07

### Fixed
- A failed or canceled payment against an `active` subscription whose period hadn't ended (an abandoned card-update checkout, a declined early payment) was counted as a failed renewal: the subscription went to `past_due` and dunning started for a paid period; a subscription without a gateway was canceled. Such failures are now ignored; renewals are only charged after the period ends

## [0.12.3] - 2026-10-07

### Fixed
- With a morph map (`Relation::enforceMorphMap()`), `attachPaymentMethod()` and `createCustomer()` of every driver stored the billable as its class name while payments and webhooks used the alias. A manually attached card was rejected by `chargeWithMethod()`, missing from `$billable->paymentMethods` and not found at renewal; Stripe could create a new customer on every checkout that saved a card; Monobank used different `walletId`s for the same billable. All drivers now use the alias. Rows saved before the fix keep the class name — see the upgrade guide. Apps without a morph map are not affected

## [0.12.2] - 2026-09-28

### Fixed
- `auto_invoice`/`auto_receipt` issued documents even while the seller had no name — and a document is a snapshot, so the empty seller stayed on it for good. Nothing is issued automatically until the seller has a name; an invoice already out is still marked paid.

## [0.12.1] - 2026-09-28

### Fixed
- An invoice asked for after its payment was paid (`issueInvoice()` on a paid payment) named the subscription's *next* period — by then the renewal had moved the subscription on. It now leaves the period out, like a receipt without an invoice; the invoice `auto_invoice` issues at payment time still names the period just paid for.

## [0.12.0] - 2026-09-28

### Added
- `billing.invoices.number_per_tenant` (default `true`, as before): `false` numbers every tenant's documents in one sequence — for the app that is the one seller and whose tenants are its customers.

## [0.11.0] - 2026-09-28

### Added
- **`billing.invoices.auto_invoice`** — a payment paid without an invoice (a checkout, an automatic renewal) gets one on `PaymentSucceeded`, issued already paid, before the receipt: every payment ends with an invoice and its receipt, the pair a card payment gets from Stripe. The invoice names the period just paid for — it's issued before the renewal moves the subscription on.
- **`InvoiceItemsContract`** — where a document's lines come from. Default: the payable's `receiptItems()`, as before; bind your own to use the same source as your fiscal basket. A subscription document's paid period now goes under every line, not only the one the package writes itself.

### Changed
- `issueInvoice()` accepts a paid payment: the invoice comes out paid, without a due date or a pay link, instead of throwing. Refunds still throw.

## [0.10.0] - 2026-09-28

### Added
- **Invoices and receipts, optional.** `Billing::issueInvoice()` issues an invoice for a charge still to be paid, `issueReceipt()` a receipt for a paid one — or automatically on `PaymentSucceeded` with `billing.invoices.auto_receipt`, which also marks the payment's invoice paid (`InvoicePaid`). A document is a snapshot of seller, buyer, items and total at issue time. The seller is the one passed for the document, else the gateway's own `seller` block when it has one, else `billing.invoices.seller` (`InvoiceSellerContract` for anything else), and a receipt keeps its invoice's (`brand` prints a name next to a logo that has none); the buyer from the argument or the billable's `HasBillingDetails`; items from `HasReceiptItems` or one line for the amount; a subscription payment also records the plan's name and, on an invoice, the date the paid period runs to. Numbers are the documents' own, an unbroken sequence per series, tenant and year (`INV-2026-000001`). HTML via `renderInvoice()`, PDF via `invoicePdf()` through `InvoiceRenderer` — dompdf by default, a composer suggestion rather than a requirement — with a temporary signed link (`invoicePdfUrl()`; guard it with your own `billing.invoices.pdf_middleware`, or turn it off with `pdf_route` and serve the PDF from your own route) and an HTML preview route in local/testing; `invoiceDocument()` hands out the same formatted snapshot for an email body (README recipe: an email with both PDFs attached). The template is split into parts you can override one by one, picked per document by `InvoiceTemplateResolver`, fed extra data by `InvoiceViewDataContract`, translated (uk, en, pl, de; the date format is part of each language, `billing.invoices.date_format` pins one for all). Opt-in: the `billing-migrations-invoices` group and `billing.invoices.enabled`.

## [0.9.0] - 2026-09-28

### Added
- **Paddle (Paddle Billing) as a built-in gateway — one-off payments.** Paddle is a Merchant of Record, and that shapes the driver: there is no Paddle-hosted checkout page for the web, so a transaction's payment link opens a page on your own domain that loads Paddle.js. The package ships that page as `billing.paddle.checkout` — set it as the account's default payment link — and `payment_url` stays a plain link like every other gateway's. The checkout's quantity is pinned, so a customer can't pay for a different amount than the payment is for. Prices and products travel inline in each transaction, so nothing has to be mirrored into Paddle's catalog. A payment counts as paid on `transaction.completed` — the event that already carries Paddle's fee, which lands in `payments.fee`. The paid-amount check compares against the unit prices the transaction was issued at, not a totals field, since Paddle's tax can sit either inside or on top of the price.

  Paddle never expires a transaction on its own, so the driver does it: a re-issue through `billing.pay` cancels the previous transaction before creating the next one (two live links for one payment could otherwise both be paid), and `billing:reconcile-pending-payments` cancels an open checkout once its link TTL (`link_ttl_minutes`, default 1440) has passed.

  Setup: `billing:paddle-register-webhook` registers the notification destination via the API and prints its secret (safe to re-run — Paddle returns the secret on every read); in the Paddle dashboard, set the default payment link to `/billing/paddle/checkout` (and get the domain approved before going live). Capabilities: refunds (below), status polling and health checks. Not yet: saved cards (Paddle can't charge a saved method outside its own subscriptions), and subscriptions (Paddle-managed, planned). Live-verified end to end on a Paddle sandbox account: checkout, `transaction.completed` with the fee, re-issue canceling the previous transaction.

- **Refunds that wait for the gateway's approval.** A driver's `refund()` can now return `PaymentResult(pending: true)`: `Billing::refund()` records the row as `pending` and fires nothing, and the driver's approval webhook later turns it `paid` and fires `PaymentRefunded`. `refundableRemainder()` now reserves pending refunds (`refundedAmount()` still counts only `paid` ones), and `Payment::recordRefundOf()` takes an optional status. No built-in driver other than Paddle returns a pending refund, so nothing changes for the others — but if you list `$payment->refunds`, a Paddle row may now be `pending` (a request, not money returned) or `failed` (rejected by Paddle).
- **Paddle refunds.** `Billing::refund()` creates a Paddle adjustment — a full one when refunding everything, otherwise per transaction line, scaled from the payment's amount to what the customer actually paid (tax included) and spread over the lines that still have room. Refunds issued from the Paddle dashboard are recorded too, once approved. A rejected refund is marked `failed` and logged, without an event. `billing:paddle-register-webhook` now subscribes to `adjustment.created`/`adjustment.updated` — re-run it on an existing install. Live-verified on a sandbox account: a partial refund went through `pending` to `paid` on Paddle's approval webhook.

- **`--tenant` and `--gateway` for `billing:stripe-register-webhook` and `billing:paddle-register-webhook`.** Stripe and Paddle deliver only to a URL registered in advance, so the `?tenant=` hint the other gateways get per payment has to be part of that URL — one endpoint per tenant's account. `--tenant=acme` registers with that tenant's credentials and puts the hint on the URL; `--gateway=stripe_eu` does the same for a second account registered via `Billing::extend()`. Without the options both commands behave as before.

- **`checkout_url` for Paddle** (`PADDLE_CHECKOUT_URL`, optional): sends each transaction to that site's own checkout page instead of the account's single default payment link — several sites of one business, or staging and production sharing a sandbox account. Opt-in because Paddle refuses a URL whose domain hasn't passed Website approval, even in the sandbox.

- **Provider-managed subscriptions — the gateway-agnostic core.** A subscription the provider runs (renewals, dunning, trial conversion, pause, cancellation on its side) was only half supported: `external_id` kept the schedulers away, but everything else treated the row as the package's own — the payment-outcome listener advanced its period by our interval and ran our dunning on top of the provider's, and `cancel()`/`pause()`/`resume()`/`swapPlan()` changed only the local row while the provider went on billing. Nothing ever wrote the provider's state back either. Now:
  - `Subscription::applyProviderSnapshot(SubscriptionSnapshot)` is the one place the provider's state is written — from a driver's webhook (`WebhookResult` status `synced`, applied inside the dedup claim) or from its answer to a forwarded call — and the existing events fire from what changed (`SubscriptionCreated`, `SubscriptionRenewed` with its previous status, `SubscriptionPaymentFailed`/`SubscriptionAccessSuspended`, `SubscriptionPaused`/`SubscriptionResumed`, `SubscriptionCancelled`). An older snapshot never overwrites a newer one.
  - The payment-outcome listener leaves provider-managed rows alone; `cancel()`, `pause()`, `resume()` and `swapPlan()` forward to the driver (`ManagesProviderSubscriptions`) and throw `NotSupportedException` when it can't, instead of changing only the local row.
  - `Billing::startSubscription($payment)` opens the provider's subscription checkout (`StartsProviderSubscriptions`), with the same bookkeeping as `charge()`.
  - Access for a provider-managed row: the end of a trial is soft (the provider converts it), and `past_due` follows `grace_access` without a grace window of ours — the provider owns the dunning.
  - `SubscriptionGatewayContract` is deprecated; `capabilities.subscriptions` is true for either new interface.

  **Nothing changes for package-managed subscriptions** (`external_id` null) — every new branch keys off it. Schema: `billing_subscriptions.provider_synced_at` (nullable datetime) and an index on `(gateway, external_id)`, added to the existing subscriptions migration — only provider-managed rows read or write the column. Paddle is the first driver on it (below).

- **Paddle subscriptions** (provider-managed — Paddle can't charge a saved card outside its own subscription). `Billing::startSubscription()` opens a checkout with a recurring inline price; the subscription is linked when Paddle reports it and mirrored from every `subscription.*` event, while the paid period comes only from completed transactions (Paddle moves its period forward before collecting). Each renewal and each prorated plan change is its own `Payment` row with the subscription as payable — the checkout payment is never overwritten, although Paddle copies its `custom_data` onto every later transaction. `cancel()`, `pause()` (from the end of the paid period), `resume()` and `swapPlan()` (on the product the subscription already bills; `proration_billing_mode` credential) go to Paddle, and a refusal surfaces as a `BillingException` with Paddle's code. `billing:paddle-register-webhook` subscribes to the `subscription.*` events — re-run it. Prices with `trial_days` start a card-required free trial — the first payment is recorded at 0 (the checkout charges nothing), the trial is not a paid period, and the conversion charge is a new payment with `SubscriptionRenewed` from `Trialing`; a plan swap during the trial bills nothing. Not yet: metered prices, minute/hour intervals. Live-verified on a sandbox account: checkout, a prorated plan change, pause and its undo, cancellation at period end and immediately, a trial start.

- **Trial reminders for provider-managed subscriptions.** `billing:expire-trials` used to skip every provider-managed trial, on the assumption the provider announces the end itself — true for Stripe (`trial_will_end`), not for Paddle, whose trials got no `TrialWillEnd` at all. It now fires the reminder from the mirrored `trial_ends_at` for any provider whose driver doesn't implement the new `ReportsTrialEnding` marker; only the reminder marker is written, never the status. `BillingManager::gatewaysImplementing()` lists gateways by contract.

- **Stripe subscriptions (Stripe Billing), provider-managed.** `Billing::startSubscription()` opens hosted Checkout in subscription mode with an inline price; the checkout links the row, `invoice.paid` is the proof of a paid period (Stripe moves the subscription's period when the invoice is created, before any money), every later invoice becomes its own `Payment` row, and `customer.subscription.*` mirror the rest — each event re-fetches the subscription, since Stripe doesn't deliver in order. `cancel()` and `swapPlan()` go to Stripe (`proration_behavior` credential); `pause()`/`resume()` are refused until Stripe's pause leaves preview. Trials work as on Paddle, and Stripe's own `trial_will_end` maps to `TrialWillEnd` (the driver implements `ReportsTrialEnding`). A refund of a subscription payment from the Stripe dashboard is now found by its PaymentIntent — the invoice's charge carries none of our metadata. `billing:stripe-register-webhook` on an existing endpoint now updates its events in place (keeping the signing secret) instead of refusing. Live-verified on a test account: checkout, a plan swap, an invoiced renewal, a refund of it, cancellation at period end and immediately.
- **The paid period of a provider-managed subscription only moves forward** — an older invoice processed late can't pull `current_period_ends_at` back.

### Changed
- **Stripe API version pinned to `2026-08-26.dahlia`.** The driver sent no `Stripe-Version` and the webhook endpoint was created without `api_version`, so responses and events took each account's default — on the test account used for development that was `2023-10-16`, three years and several breaking versions back. Every request now sends `Stripe-Version`, and `billing:stripe-register-webhook` sets `api_version` on the endpoint (events render in the endpoint's version, not the request's). **Re-create an existing endpoint** with `billing:stripe-register-webhook --fresh` and store the new signing secret — the command now warns when an endpoint's version differs. Checkout, saving a card, off-session charges and refunds were re-verified live on the new version.

### Fixed
- **A second account of the same gateway now gets its webhooks verified with its own secret.** Registering the same driver twice — `Billing::extend('liqpay_shop2', LiqPayGateway::class)` next to the built-in `liqpay` — already charged with the right credentials, since drivers resolve them by the name they're registered under. The signature validators didn't: each one asked for its built-in name (`'liqpay'`, `'stripe'`, ...), so every webhook of the second account was checked against the first account's secret and answered 403. They now resolve by the name the webhook arrived on (`$request->route('gateway')`), as does the WayForPay acknowledgment and the Paddle checkout page's client token. With one account per gateway nothing changes — the route name and the built-in name are the same. See "Several accounts of one gateway" in the README; custom validators should do the same (`docs/writing-a-gateway.md`).
- **WayForPay acknowledgments are now signed with the merchant the callback came for.** WayForPay only counts a callback as delivered when the response is `{orderReference, status: "accept", time, signature}` signed with the merchant's secret. The validator already picked the secret by the `?tenant=` hint, but the responder always signed with the default tenant's — so in a multi-merchant app every other merchant's callback was processed correctly and then acknowledged with a signature WayForPay rejects, and it kept re-delivering for four days. The dedup claim kept those re-deliveries from firing events twice, which is why nothing visibly broke. Single-merchant apps were never affected.

## [0.8.1] - 2026-09-20

### Fixed
- **A re-issued checkout now puts the payment back to `pending`.** `billing.pay` is the permanent link precisely because it hands a dead checkout a fresh invoice — but `charge()` wrote only the new `external_id`, URL and expiry, leaving the row's status as it was. A customer returning to an abandoned checkout an hour later (by then `canceled`, courtesy of `billing:reconcile-pending-payments`) therefore paid against a row still marked `canceled`, and `billing:reconcile-pending-payments` — which polls `pending` rows and nothing else — no longer watched it. The happy path was fine: the webhook arrives, `transitionTo(Paid)` accepts it, the subscription activates. Lose that one webhook, though, and the payment was outside the safety net that exists for exactly this: money taken, nothing delivered, and no scheduled pass that would ever notice. Any row the consumer shows by status was also misreporting a live checkout as canceled.

  `charge()` now resets the status to `pending` whenever it issues a checkout for a payment that is not already `paid`. A `paid` row is never reopened, and `PaymentLinkController` still refuses to recharge one.

## [0.8.0] - 2026-09-20

### Added
- **`SubscriptionStatus::Incomplete` — the row a checkout creates before anything is paid.** A `Payment` needs a `payable` to point at, so on a redirect checkout the subscription row has to exist before the customer ever reaches the gateway — and the package had no status for "exists, grants nothing, waiting for the first payment". The shape everyone reached for instead was a `trialing` row with an already-past `trial_ends_at` (a past date, not `null`, because `trialing` with no end date means an *open-ended* trial, i.e. access granted before payment). `billing:expire-trials` cannot tell that from a trial that ran out: it runs hourly, moves the row to `ended`, and the payment the customer is still making then lands on a subscription `recordRenewalSuccess()` refuses — money taken, no access, one warning in the log. Pressing "subscribe" again makes a second row rather than reusing the first, since the dead one no longer looks like anything a checkout can resume.

  `incomplete` is that state with a name: `isActive()` is false and `scopeActive()` skips it, and every scheduled command ignores it — it is neither a trial to expire, nor a period to renew, nor a quota to reset — so it can wait as long as the customer needs. `PaymentSucceeded` activates it: `recordRenewalSuccess()` now accepts it alongside `trialing`/`active`/`past_due`, stamping the gateway the payment came through and the first period. `PaymentFailed`/`PaymentCanceled` leave it `incomplete` — a declined card at checkout is not a failed renewal, so dunning stays out of it and the customer can retry against the same row. `SubscriptionRenewed::$previousStatus` reports `Incomplete`, which is how a listener tells a first purchase from a renewal.

  **No migration** — `subscriptions.status` is a plain string column, and existing rows keep their status. If your checkout uses the past-`trial_ends_at` trick, switch it to `Incomplete` (see "Subscribe to a 15 GB plan" in Recipes) and the whole failure mode goes away.

### Fixed
- **Docs: the built-in payment listener never revived a `canceled` subscription.** The "Statuses and history" section claimed it "flips whatever status it finds (`trialing`, `past_due`, even `canceled`) to `active`" — `recordRenewalSuccess()` has always refused anything past `past_due`, precisely so a replayed webhook cannot resurrect a finished episode or cut a pause short. The README said the opposite of the code; only the README was wrong.

## [0.7.0] - 2026-09-10

### Added
- **`TrialEnded` — the event for a trial that ran out.** `billing:expire-trials` moved expired trials to `ended` silently, so the only hook a consumer had was `TrialWillEnd`, which fires *before* the deadline. "Your free period ends in 3 days" and "your free period is over, here's how to come back" are different letters, and the second one had nothing to hang on: a consumer wanting it had to re-derive the transition from `status` + `trial_ends_at` on a schedule of its own, next to the command that already knew. The command now expires trials row by row and dispatches `TrialEnded` for each, re-checking `trialing` inside the update so a concurrent run can't announce the same trial twice.

### Fixed
- **Cancelling no longer leaves a retry date and a grace window behind.** `next_retry_at`/`grace_ends_at` describe a live dunning episode, and every path into `canceled` — `cancel()`, the `max_recurring_attempts` cut-off, a failed renewal with no saved card, `cancels_at` coming due — left them stamped on the canceled row. Access was never actually granted by them (`active()` only honours a grace window for `past_due`), but everything that renders a subscription read them back: an admin card showing "next attempt: tomorrow" for a subscription nobody will charge again, a cancellation email with both dates among its tokens. All four paths now go through the new `Subscription::markCanceled()`, which clears the schedule and dispatches `SubscriptionCancelled`. `recurring_attempts` is deliberately kept — it's the record of how many tries the episode took.

## [0.6.2] - 2026-09-10

### Fixed
- **`tenant_id` is now derived from the billable instead of being left empty.** The column is filled by the package's own writes (renewals, refunds), but a consumer creating a row by hand — `$billable->payments()->create([...])`, the documented way — set only `billable_type`/`billable_id` and left the tenant null. Nothing failed: the row was simply invisible to every tenant-scoped query and report, and nobody found out until a report came back short. `Payment`, `Subscription` and `PaymentMethod` now fill it on create from `Billable::tenantId()` when the caller left it empty; a tenant the caller passed itself is never overwritten (a cross-tenant row is a legitimate record), and a billable outside multi-tenancy keeps the column null.

  Existing rows are not touched — backfill with `UPDATE billing_payments SET tenant_id = <the billable's tenant> WHERE tenant_id IS NULL` if your reports need them.

## [0.6.1] - 2026-09-09

### Fixed
- **A saved card is no longer stolen from one billable by another.** Payment methods were keyed on the token alone (`gateway, external_customer_id, external_id`), both in the upsert and in the unique index. A token identifies a *card*, though, not a customer — so when a second billable paid with a card already saved by the first (one person paying for their own account and for a company's, an owner of two organizations), the checkout matched the first billable's row and rewrote its owner. The first billable was left with no payment method at all, and its next renewal failed on "no card" — with no `Payment` row to show for it, straight into dunning, holding a card that never expired. Both are now scoped by `billable_type` + `billable_id`, so each billable keeps its own row for the same card.

### Changed
- `billing_payment_methods.external_customer_id` and `.external_id` are now `varchar(191)` instead of `varchar(255)`, to keep the widened unique index under InnoDB's 3072-byte key limit. Gateway tokens are tens of characters; nothing in the package or its drivers approaches the old length.

## [0.6.0] - 2026-09-04

### Added
- **A payment now records who started it.** "Why did money leave my account?" is a question about the initiator, and until now the row could not answer it: nothing distinguished a checkout a customer opened from a renewal the scheduler charged off-session. The new `payments.initiation` column (`PaymentInitiation::Manual` / `Automatic`) is written at charge time — `charge()` records Manual, `chargeWithMethod()` Automatic — with `Payment::isManual()` / `isAutomatic()` to read it back.

  The defaults follow the usual pair, but the mechanism and the initiator can disagree, so both calls take `ChargeOptions(initiation: ...)`: a one-click "pay with the saved card" button is the off-session code path with a person standing right there, and a retry a consumer's own scheduler pushes through `charge()` is automatic.

  **The column is nullable and never guessed.** A payment created outside those two methods has no initiation, and both helpers answer `false` for it — unknown is not a claim either way. Rows written before this release stay `null`; backfilling them is the consumer's call, since only the consumer's own data can tell the two apart.
- `payments.initiation` column, in the existing `billing-migrations-core` migration group.

## [0.5.2] - 2026-08-26

### Added
- **A re-issued checkout can now carry the original charge's options.** The permanent pay link (`billing.pay`) issues a fresh checkout when a payment's own link has gone stale, and until now it did so with default `ChargeOptions` — silently dropping whatever the first charge carried. Two of those omissions are not cosmetic: `saveCard` (no card token means the subscription can never renew, and nothing complains) and the fiscal basket, which only auto-fills from a `HasReceiptItems` payable — something the package's own `Subscription` is not. The re-issue now resolves its options through the new `ReissueChargeOptionsContract`, the sibling of `RenewalChargeOptionsContract`. **The default (`Support\DefaultReissueChargeOptions`) returns empty options, so behaviour is unchanged** until you bind your own.

## [0.5.1] - 2026-08-26

### Added
- **An article code on the renewal receipt line.** With `billing.renewal.receipt_items` on, the default resolver now also reads `prices.meta['receipt_sku']` and puts it on the basket line as `sku` — which Monobank sends as `basketOrder.code`. Until now the only way to add one was to replace the whole resolver through `RenewalChargeOptionsContract`, which is a lot of ceremony for one string; the name has been readable from `prices.meta['receipt_name']` all along, so this is the missing half of that pair. A price without the key produces a line with no `code` at all, exactly as before.

## [0.5.0] - 2026-08-26

### Added
- **A quota cycle independent of the billing one.** Until now the allowance always lived on the billing period, so a yearly price handed out a year's worth of `included_units` up front — there was no way to sell "pay for a year, get 10,000 units every month". A price can now carry its own cadence: `prices.quota_interval` + `prices.quota_interval_count` (same entry shape as `interval`/`interval_count`), and `subscriptions.quota_period_ends_at` tracks the next boundary. A new scheduled command, `billing:reset-usage-quotas` (hourly), zeroes `current_usage` when that boundary passes, moves it forward and dispatches the new `SubscriptionQuotaReset` event. `remainingUsage()`, `reportUsage()` and `UsageLimitReached` are unchanged — they read the same counter either way.

  `quota_interval` is honoured only together with `included_units` (on its own there is nothing to reset). Unused allowance expires rather than accumulating: a gap of several missed cycles grants one fresh allowance, not several. A paid renewal restarts the cycle from that moment. Provider-managed subscriptions are reset too — unlike every other scheduled command here, a quota reset touches no gateway and no money. Paused and ended subscriptions keep their stale boundary and get a fresh allowance when they resume.

  **Nothing changes for prices without `quota_interval`** — the column is nullable, the default stays "the quota follows the paid period", and existing subscriptions are untouched.
- `prices.quota_interval`, `prices.quota_interval_count` and `subscriptions.quota_period_ends_at` columns, in the existing `billing-migrations-subscriptions` migration group.

## [0.4.0] - 2026-08-26

### Changed
- **Access no longer waits for the scheduler.** `isActive()` (and the matching `active()` scope) now derive entitlement from the subscription's own dates instead of trusting a status that a scheduled command has yet to write: a trial stops granting access the moment `trial_ends_at` passes, a cancellation the customer scheduled takes effect at `cancels_at`, and a pause with a due `pause_ends_at` grants access again at that timestamp. Previously each of those lagged until the next run of `billing:expire-trials`, `billing:process-recurring-charges` or `billing:expire-pauses` — up to a full day on the old daily cadence, which on hourly or per-minute billing is several free periods. Turn the schedule off entirely and access control now stays correct; the commands only materialize the status and fire the events. The end of a *paid* period is deliberately still soft: the renewal charge resolves asynchronously, so cutting access at `current_period_ends_at` would interrupt every customer on every renewal — that boundary stays with dunning.
- `billing:expire-trials` and `billing:send-period-notices` now run **hourly** instead of daily. Nothing about access depends on it any more, but an hours-scale notice (`'12 hours'` before a trial ends) only lands if the notice pass runs at least that often, and a day-old status makes reports and dashboards lie. Minute-scale billing still registers its own cadence.

### Added
- **Advance notice before a paid period ends.** A new scheduled command, `billing:send-period-notices`, dispatches `SubscriptionPeriodEnding` at each `billing.period_ending_notices` interval before `current_period_ends_at` — the "we'll charge your card on the 14th" reminder that a package-managed renewal has no provider to send, and, for a subscription the customer already cancelled, the "your access ends on the 14th" one. `$event->willRenew` tells the two apart, `$event->notice` says which reminder it is. Entries take the same shape as `trial_ending_notices` (a CarbonInterval string, or an int = minutes), each fires at most once per period, several due at once collapse to the closest, and a successful renewal clears the markers so the next period notifies again. Overridable per `Price` via the new `prices.period_ending_notices` column (`null` = the global list, `[]` = silent). **Empty by default** — unlike a trial ending, an advance renewal notice is a policy call, and nothing fires until the list is set. Only `active`, package-managed subscriptions are scanned: a trial has `TrialWillEnd`, a `past_due` one is already being dunned, and a provider-managed one gets the gateway's own upcoming-invoice notice.
- `prices.period_ending_notices` and `subscriptions.period_notices_sent` columns, in the existing `billing-migrations-subscriptions` migration group.
- **`SubscriptionRenewed` now says which paid period it is.** The event carries `previousStatus` — the status the subscription held right before the charge landed: `Trialing` (a trial just converted, the customer's first paid period), `PastDue` (a renewal recovered after a failed attempt, access is back) or `Active` (an ordinary renewal). Until now all three arrived as the same signal with the subscription already flipped to `active`, so a welcome, a renewal receipt and a "we got you back" notice couldn't be told apart without guessing from the payment history. `null` means the transition isn't known — a provider-managed subscription renewed on the gateway's side. Existing listeners are unaffected: the property is additive and the event's first argument is unchanged.

## [0.3.0] - 2026-08-25

### Added
- **Hutko refunds.** `Billing::refund()` now works on Hutko payments, full or partial (live-verified end to end) — it reverses through the gateway instead of throwing `NotSupportedException`, and `Billing::gateways()['hutko']['capabilities']['refunds']` reports `true`. A refusal (a rejected request or a declined reversal, both answered with HTTP 200) throws and records nothing, and Hutko's own reversal callback echoing the refund settles against the row already written rather than adding a second one. The refund row keeps the reversal's own gateway reference. WayForPay stays the one built-in gateway without API refunds.

### Fixed
- **A second partial Hutko reversal issued outside the package was silently dropped.** Hutko's reversal callback identifies the *order*, not the reversal, so every reversal of the same payment arrived under the same reference and each one after the first was treated as an already-recorded re-delivery — `refundedAmount()` then understated what had actually gone back. Reversals now settle against the order's running total, the way the gateway reports it.

## [0.2.0] - 2026-08-25

### Changed
- **Renewal retries are now a ladder instead of one fixed interval.** `billing.retry_interval_hours` is replaced by `billing.retry_intervals` — a list in the same shape as `trial_ending_notices` (a CarbonInterval string, or an int = minutes). Entry *n* paces the wait after failure *n*, a list shorter than the attempt limit repeats its last entry, and `[]` means no retries at all (the first failed renewal cancels the subscription). Default: `['6 hours', '24 hours', '48 hours']`, overridable per `Price` via the new `prices.retry_intervals` column. `BILLING_RETRY_INTERVAL_HOURS` is gone — set the config key.
- `billing.max_recurring_attempts` now defaults to `4` and counts **attempts, not retries**: the renewal charge itself plus three retries, which is what the default ladder paces out. A list of *n* intervals wants `max_recurring_attempts` = *n* + 1, or its last entries never get used.
- `grace_ends_at` is stamped at `next_retry_at` + `grace_period_days` instead of `now()` + `grace_period_days`, so the access window always outlives the wait for the next attempt. Without this, a retry interval longer than the grace period would cut access off between two attempts and hand it back on the next failure.
- A configured interval that can't be parsed, or that is zero or negative, now throws instead of being silently treated as "retry on every scheduler run".

### Added
- **Fiscal receipts on subscription renewals.** A scheduled renewal is the one charge a host never calls itself, so until now it reached the gateway without a fiscal basket, description, customer email or IP — the first payment was fiscalized and every renewal after it was not. `Contracts\RenewalChargeOptionsContract` is now where a renewal's `ChargeOptions` come from: bind your own implementation to build the basket (per-seat lines, tax codes, LiqPay's `rro_info` via `raw`), or set `billing.renewal.receipt_items` (`BILLING_RENEWAL_RECEIPT_ITEMS`, default `false`) for a generic one-line basket — the payment's full amount named after the plan, or after `prices.meta['receipt_name']`. The basket reaches Monobank (`basketOrder`), WayForPay (`products`) and Hutko (RRO `reservation_data`) exactly as it does on a first payment. Defaults are unchanged: without the binding and without the flag, a renewal goes to the gateway as before. A resolver that throws — or returns a basket that doesn't add up to the payment — fails that renewal into the normal dunning cycle rather than leaving a `pending` payment that would block the subscription's later renewals.
- `Money::parse()` — strict parser for amounts a human typed (admin form, imported spreadsheet): reads `1299`, `1299.00`, `1 299,00` (including non-breaking spaces), `1.299,00` and `1,299.00` alike, and throws instead of guessing on more than two decimals, stray characters or an ambiguous `1,299`. Unlike `fromDecimal()` it never goes through a float. Use it wherever the amount comes from a form — `(float) '1 299,00'` is `1.0`.
- `Money::format()` — human-facing output through `Number::currency()` with an optional locale, falling back to `"1299.00 UAH"` when `ext-intl` is missing (still not a package requirement).
- `Money` arithmetic: `plus()`, `minus()`, `multiply()`, `allocate()`, `equals()`, `isZero()`. `multiply()` takes a `Rounding` mode (`HalfUp` by default, plus `HalfDown`/`HalfEven`/`Up`/`Down`) — half-up drifts in the merchant's favour over a long invoice, so banker's rounding is a choice the caller makes, not a constant baked into the class. `allocate()` splits an amount by ratios without losing or inventing a minor unit (100.00 in three is 33.34 + 33.33 + 33.33) — for discounts spread over basket lines, VAT per item, revenue splits. Mixing currencies throws; a result below zero throws.
- `Payment::money()` and `Price::money()`, plus `Payment::feeMoney()` / `netMoney()` / `refundedMoney()` / `refundableRemainderMoney()` — the amount paired with the row's currency, for formatting and arithmetic. The columns and the existing integer helpers are unchanged: `$payment->amount` is still a minor-unit `int`.

## [0.1.0] - 2026-08-23

Initial release. Pre-1.0: the public API and schema may still change between minor versions.

### Added
- Gateways: LiqPay, WayForPay, Monobank Acquiring, Stripe, Hutko (all live-verified end to end), plus a `fake` gateway for local/testing. Custom drivers via `Billing::extend()` + `registerWebhook()`, one wildcard webhook route for every gateway. Per-gateway capability contracts (`RefundsPayments`, `ChecksPaymentStatus`, `TokenizesPaymentMethod`, `ChecksGatewayHealth`, `SubscriptionGatewayContract`), `Billing::gateways()` for a settings UI, currency lists with config override and `resolveChargeAmount()` (own currency → active sibling price with the same interval/pricing type → `CurrencyConverterContract`), `link_ttl_minutes` per gateway, `Billing::health()` / `billing:health`, `billing:stripe-register-webhook`.
- Multi-merchant: credentials resolved per tenant (`CredentialResolverContract`, `tenantId()` on the billable) for outgoing calls and incoming webhooks alike — the tenant rides in the callback URL as `?tenant={id}`, added automatically.
- Payments: `Payment` model (UUID v7, status/type enums, `meta`, `number` for a human-facing reference you assign, `fee` + `netAmount()`), `Billing::charge()` with `ChargeOptions` (description, email, `customerIp`, locale, `saveCard`, return URLs, `returnParams`, fiscal `receiptItems` auto-filled from a `HasReceiptItems` payable and checked against the amount, `raw`), `Billing::chargeWithMethod()` for off-session charges, manual/offline payments, the package return route (`CheckoutReturned`), permanent pay link `route('billing.pay', $payment)` (`PaymentLinkOpened`).
- Refunds: `Billing::refund($payment, ?Money)` — full or partial, a child `Payment` row per refund, capped at the original amount, serialized per payment with a cache lock, a refused refund throws. Refunds issued outside the package (gateway dashboard, disputes) are recorded from webhooks on all five gateways. `PaymentRefunded` fires exactly once per refund row, whether it was recorded by `refund()`, a webhook, a re-delivery or a queue retry.
- Saved cards: tokenization as a side effect of the first charge on every gateway (Stripe also via SetupIntent), `PaymentMethod` with per-gateway defaults, `detachPaymentMethod()`, `PaymentMethodAttached` / `PaymentMethodDetached`.
- Subscriptions: `Plan` / `Price` / `Subscription` — flat/licensed/metered pricing, minute-to-year intervals, trials (`Price::$trial_days`, `billing:expire-trials`, `TrialWillEnd` notices), pause/resume with optional auto-resume, cancel now or at period end, plan swap, usage quotas (`reportUsage()` with idempotency keys, `UsageLimitReached`), `grace_access`, provider-managed subscriptions via `external_id`. Auto-renewal (`billing:process-recurring-charges`) under a per-subscription row lock; a period that owes nothing advances without a charge. Dunning with configurable attempts / retry interval / grace — a missing or expired card, a failed initiation and a voided attempt (`PaymentCanceled`) all take the same path; a late outcome never revives a cancelled or paused subscription.
- Webhooks: durable storage with pruning, queued processing on a configurable connection/queue with its own retries, per-gateway signature validators (fail-closed), credential headers redacted before storage, unknown gateway → 404. Guarantees: a paid callback must match amount/currency, a paid payment is never reverted by a late callback, events are deduplicated per outcome and the dedup claim commits together with your listeners. `billing:reconcile-pending-payments` polls for lost webhooks through the same dedup.
- Events: `PaymentSucceeded` / `PaymentFailed` / `PaymentRefunded` / `PaymentCanceled`, `SubscriptionCreated` / `Renewed` / `PaymentFailed` / `Cancelled` / `Paused` / `Resumed` / `AccessSuspended`, `TrialWillEnd`, `PaymentMethodAttached` / `Detached`, `UsageLimitReached`, `CheckoutReturned`, `PaymentLinkOpened`.
- `Money` value object (integer minor units, two-decimal currencies, negative amounts rejected).
- Octane-compatible, database-agnostic (MySQL/MariaDB, PostgreSQL, SQLite), grouped re-publish-safe migrations, optional scheduler (`billing.schedule.enabled`). Docs: README (uk/en), `docs/use-cases.md`, `docs/writing-a-gateway.md`, `docs/architecture.md`, `docs/webhook-testing.md`.
