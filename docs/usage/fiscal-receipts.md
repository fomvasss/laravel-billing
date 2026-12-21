# Fiscal receipt items

The package has one neutral basket shape — a list of lines in minor units — and each driver maps it to its gateway's own fiscal or line-item field.

```php
[
    ['name' => 'Coffee beans 1 kg', 'qty' => 2, 'unitAmount' => 45000, 'sku' => 'BEANS-1KG', 'icon' => 'https://shop.test/beans.png'], // sku, icon optional
    ['name' => 'Delivery', 'qty' => 1, 'unitAmount' => 9000],
]
```

`icon` is a public `https` URL of the line's picture, shown next to it on the payment page where the gateway has one (Monobank, Stripe, Paddle — see the table below). The gateway fetches it itself, so a local or private URL shows nothing. Square images read best.

## From the payable

A payable implementing `Contracts\HasReceiptItems` provides the basket automatically — `charge()`, `startSubscription()` and `chargeWithMethod()` all fill `ChargeOptions::$receiptItems` from it when the caller didn't pass any:

```php
use Fomvasss\Billing\Contracts\HasReceiptItems;
use Fomvasss\Billing\Contracts\Payable;

class Order extends Model implements Payable, HasReceiptItems
{
    public function receiptItems(): array
    {
        return $this->items->map(fn (OrderItem $item) => [
            'name' => $item->product->name,
            'qty' => $item->qty,
            'unitAmount' => $item->unit_price, // minor units
            'sku' => $item->product->sku,
        ])->all();
    }
}
```

Explicit `ChargeOptions(receiptItems: [...])` wins over the payable.

## The total must match

The sum of `round(unitAmount × qty)` over the lines must equal `$payment->amount`, or the charge throws `BillingException` before the gateway is called. Not pedantry: Stripe bills the sum of its line items rather than your amount, and the paid callback — checked against `amount` — would then refuse to mark the payment paid.

## Per gateway

| Gateway | Where the basket goes |
|---|---|
| Monobank | `merchantPaymInfo.basketOrder` (`name`, `qty`, `sum` = unit amount, `code` = sku, `icon`), on checkout and off-session charges |
| WayForPay | `productName[]`, `productCount[]`, `productPrice[]` (signed). Without items — one line named after the description |
| Hutko | `reservation_data` — base64 JSON for Hutko's programmable RRO, prices in decimal units; on checkout and `/api/recurring`. Hutko may append its own lines (a card-BIN discount) |
| Stripe | Checkout `line_items` (display only, not fiscal; `icon` → `product_data.images`). Off-session PaymentIntents have no basket — ignored |
| Paddle | One transaction item per line (`icon` → `product.image_url`). Quantity pinned so the customer can't change it |
| LiqPay | **Not used.** LiqPay's `rro_info` references goods registered in your LiqPay account by id — pass it via `raw` |

LiqPay fiscalization:

```php
Billing::charge($payment, new ChargeOptions(raw: [
    'rro_info' => [
        'items' => $order->items->map(fn ($item) => [
            'id' => $item->product->liqpay_goods_id,
            'amount' => $item->qty,
            'price' => $item->unit_price / 100,
            'cost' => $item->total / 100,
        ])->all(),
        'delivery_emails' => [$order->user->email],
    ],
]));
```

## Renewals

A scheduled renewal has no caller and its payable is the package's `Subscription`, which doesn't implement `HasReceiptItems` — so a first payment would be fiscalized and every renewal after it bare. Renewal options come from `Contracts\RenewalChargeOptionsContract` instead.

The cheap way, for a subscription that just needs one line:

```php
// config/billing.php
'renewal' => ['receipt_items' => true], // BILLING_RENEWAL_RECEIPT_ITEMS=true
```

Every renewal then carries one line: the whole payment amount, `qty` 1, named after the plan — or after `prices.meta['receipt_name']` — with `prices.meta['receipt_sku']` as `sku` and `prices.meta['receipt_icon']` as `icon` when set. It never splits into `qty × unitAmount`: a per-seat or metered total may not divide evenly in minor units.

Anything richer (per-seat lines, tax codes, LiqPay's `rro_info`, the customer's email and IP) — bind your own resolver:

```php
use Fomvasss\Billing\Contracts\RenewalChargeOptionsContract;
use Fomvasss\Billing\DTO\ChargeOptions;
use Fomvasss\Billing\Models\Payment;
use Fomvasss\Billing\Models\Subscription;

// AppServiceProvider::register()
$this->app->bind(RenewalChargeOptionsContract::class, fn () => new class implements RenewalChargeOptionsContract
{
    public function resolve(Subscription $subscription, Payment $payment): ChargeOptions
    {
        $organization = $subscription->billable;

        return new ChargeOptions(
            receiptItems: [[
                'name' => "Subscription «{$subscription->price->plan->name}», 1 month",
                'qty' => 1,
                'unitAmount' => $payment->amount,
                'sku' => $subscription->price->plan->code,
            ]],
            customerEmail: $organization->billing_email,
            customerIp: $organization->last_ip, // LiqPay requires one for paytoken
            description: "Subscription renewal #{$subscription->id}",
        );
    }
});
```

> [!WARNING]
> A resolver that throws — or returns a basket that doesn't add up to `$payment->amount` — fails that renewal: the payment is written off as `failed` and the subscription enters dunning. Keep it to reading what is already on the models, with no outbound calls.

## Getting the receipt back

The basket above goes to the gateway; the receipt its PRRO registers comes back over a gateway implementing `Contracts\ProvidesFiscalReceipts` — Monobank, WayForPay and Hutko. The paid webhook doesn't carry it, so ask for it after `PaymentSucceeded`:

```php
use Fomvasss\Billing\DTO\FiscalReceipt;
use Fomvasss\Billing\Facades\Billing;

$receipt = collect(Billing::fiscalReceipts($payment))
    ->first(fn (FiscalReceipt $r) => $r->type === FiscalReceipt::TYPE_SALE && $r->done);

$receipt?->url; // https://cabinet.tax.gov.ua/cashregs/check?... — give it to the customer
```

What a receipt carries depends on the gateway:

| | `url` (tax authority) | `receiptUrl` (provider's page) | `pdfUrl` | `number` | `type` |
|---|---|---|---|---|---|
| Monobank | `taxUrl` | Checkbox: `check.checkbox.ua/{id}` | Checkbox: `…/api/v1/receipts/{id}/pdf` | — | sale / return |
| WayForPay | `prroLink`, if it points there | `prroLink` otherwise | — | `prroNumber` | sale; `null` once the order is refunded |
| Hutko | — | — | presigned S3, `expiresAt` set | `ORDERTAXNUM` | sale / return |

- `url` on the tax authority's site opens 3–30 seconds after the payment, not at once; Checkbox's `receiptUrl` and `pdfUrl` open right away — prefer them when set: `$receipt->receiptUrl ?? $receipt->url`.
- With `expiresAt` set, don't store the link: store the payment (or `id`) and call `fiscalReceipts()` again when the customer asks for the PDF.
- `type` is `null` when the gateway doesn't say. WayForPay keeps one receipt per order and doesn't tell a return receipt from the sale's, so after a refund its single receipt comes back untyped.
- For a refund row the list is the receipts of the charge it refunds; the refund's own is a `TYPE_RETURN`.
- An empty list or a receipt not `done` yet — the register hasn't caught up, or the merchant has no PRRO: ask again later (a queued job with a backoff, a few attempts). On Monobank the receipt was there within the same second as the payment, but a busy register may lag.
- A transport error throws — retry the same way.
- `Billing::providesFiscalReceipts($payment->gateway)` tells whether asking makes sense at all.

The package doesn't store receipts: keep the URL where your app needs it (`$payment->meta`, say). When the receipt is the customer's document, `invoices.auto_except_gateways` stops [automatic invoices and receipts](invoices.md#automatic-documents) for that gateway.
