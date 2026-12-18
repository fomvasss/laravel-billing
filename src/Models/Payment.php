<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Models;

use Fomvasss\Billing\Concerns\DerivesTenantId;
use Fomvasss\Billing\Enums\PaymentInitiation;
use Fomvasss\Billing\Enums\PaymentStatus;
use Fomvasss\Billing\Enums\PaymentType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Fomvasss\Billing\Support\Money;
use Illuminate\Support\Facades\Log;

class Payment extends Model
{
    use DerivesTenantId;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'billing_payments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'type' => PaymentType::class,
            'initiation' => PaymentInitiation::class,
            'amount' => 'integer',
            'fee' => 'integer',
            'converted_from_amount' => 'integer',
            'exchange_rate' => 'float',
            'exchange_rate_at' => 'datetime',
            'payment_url_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'voided_at' => 'datetime',
            'raw_response' => 'array',
            'meta' => 'array',
        ];
    }

    /**
     * Auto-manage paid_at on status change — status=Paid stamps it (once), anything else clears it.
     * Ported from dropshop's Payment::booted() `saving()` hook, moved from every driver/manual-flow
     * caller into the base model (see "Додатково звірено" #2 in the package plan).
     */
    protected static function booted(): void
    {
        static::saving(function (self $payment) {
            if (! $payment->isDirty('status')) {
                return;
            }

            $payment->paid_at = $payment->status === PaymentStatus::Paid
                ? ($payment->paid_at ?? now())
                : null;
        });
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    public function parentPayment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_payment_id');
    }

    /** The saved card this charge went through — null when unknown or not a card. Deleted cards stay null-resolving. */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * billing.default_card = last_payment: a paid charge makes its card the default, unless a
     * later paid charge of the same billable and gateway went through a card too — a re-delivered
     * webhook of an older payment must not move the default back. Called when the payment is paid
     * and when its card gets linked (a checkout webhook may save the card after or before the
     * status flips, depending on the driver).
     */
    public function promoteCard(): void
    {
        if (config('billing.default_card') !== 'last_payment' || ! $this->isPaid() || $this->payment_method_id === null) {
            return;
        }

        $method = $this->paymentMethod;

        if ($method === null || $method->is_default) {
            return;
        }

        $newer = static::query()
            ->where('billable_type', $this->billable_type)
            ->where('billable_id', $this->billable_id)
            ->where('gateway', $this->gateway)
            ->where('status', PaymentStatus::Paid)
            ->whereNotNull('payment_method_id')
            ->whereKeyNot($this->getKey())
            ->where('paid_at', '>', $this->paid_at ?? now())
            ->exists();

        if (! $newer) {
            $method->makeDefault();
        }
    }

    /** Refunds/chargebacks against this charge — child rows with type=refund. */
    public function refunds(): HasMany
    {
        return $this->hasMany(self::class, 'parent_payment_id');
    }

    public function isPaid(): bool
    {
        return $this->status === PaymentStatus::Paid;
    }

    public function isPending(): bool
    {
        return $this->status === PaymentStatus::Pending;
    }

    /**
     * Withdrawn by the merchant through Billing::voidPayment() — final, unlike a plain `canceled`
     * (an expired checkout), which the pay link re-issues.
     */
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::Failed;
    }

    /**
     * The gateway's reason for a refused charge, for a person to read — "Insufficient funds (1104)".
     * Null when the gateway didn't say, or the payment isn't failed.
     */
    public function failureReason(): ?string
    {
        if (! $this->isFailed() || ($this->failure_code === null && $this->failure_message === null)) {
            return null;
        }

        return match (true) {
            $this->failure_message === null => $this->failure_code,
            $this->failure_code === null => $this->failure_message,
            default => "{$this->failure_message} ({$this->failure_code})",
        };
    }

    public function isRefund(): bool
    {
        return $this->type === PaymentType::Refund;
    }

    /**
     * Charged without anyone present — a scheduled renewal or a dunning retry. A null `initiation`
     * (a row from before the column, or a payment created outside charge()/chargeWithMethod())
     * answers false here and false to isManual() alike: unknown is not a claim either way.
     */
    public function isAutomatic(): bool
    {
        return $this->initiation === PaymentInitiation::Automatic;
    }

    public function isManual(): bool
    {
        return $this->initiation === PaymentInitiation::Manual;
    }

    /**
     * Applies a status change with one invariant: once Paid, a webhook/reconcile-driven transition
     * can never move this row away from it — a delayed or out-of-order delivery (an earlier decline
     * arriving after a later success, or a re-issued reference's stale "expired" landing after the
     * new one already paid) must not revert an already-paid Payment. Paid -> Paid (a duplicate
     * success delivery) is allowed as a no-op. Reissuing a failed/canceled Payment back to Paid
     * (PaymentLinkController's "old link expired, the new one paid") is allowed — Paid is the only
     * terminal value here.
     *
     * $attributes are merged into the same update() call (external_id, fee, ...) so callers don't
     * need a second write. Returns false — no write happens — when the transition is rejected; the
     * caller should treat the webhook/poll result as Ignored rather than as this outcome.
     */
    public function transitionTo(PaymentStatus $status, array $attributes = []): bool
    {
        if ($this->status === PaymentStatus::Paid && $status !== PaymentStatus::Paid) {
            Log::warning('Billing: ignored a payment status transition away from Paid', [
                'payment_id' => $this->id,
                'from' => $this->status->value,
                'to' => $status->value,
            ]);

            return false;
        }

        // A voided charge stays voided: a late `failure`/`expired` delivery for its old invoice
        // must not reopen it. Paid still wins — money that did arrive is recorded, not dropped.
        if ($this->isVoided() && $status !== PaymentStatus::Paid) {
            return false;
        }

        if ($this->isVoided()) {
            Log::warning('Billing: a voided payment was paid', ['payment_id' => $this->id]);
        }

        // A decline followed by a successful retry on the same row (Stripe reuses the PaymentIntent,
        // WayForPay/Hutko the order reference) must not keep showing the old refusal.
        if ($status === PaymentStatus::Paid) {
            $attributes = [...$attributes, 'failure_code' => null, 'failure_message' => null];
        }

        $this->update([...$attributes, 'status' => $status]);

        return true;
    }

    /**
     * amount + currency as one value object, for the cases where the pair travels together —
     * formatting for a receipt, arithmetic that must not lose a kopiyka (Money::allocate()),
     * handing an amount to refund(). The columns themselves stay plain minor-unit integers:
     * $payment->amount is still an int, and every helper below still returns one.
     */
    public function money(): Money
    {
        return new Money($this->amount, $this->currency);
    }

    /**
     * Total refunded against this charge, in minor units — 0 when nothing was refunded. Counts
     * soft-deleted refund rows too: the money left the merchant account whether or not the row was
     * later hidden, and dropping them would re-open room to refund the same amount twice.
     */
    public function refundedAmount(): int
    {
        return (int) $this->refunds()->withTrashed()->where('status', PaymentStatus::Paid)->sum('amount');
    }

    /** refundedAmount() as Money — see money(). */
    public function refundedMoney(): Money
    {
        return new Money($this->refundedAmount(), $this->currency);
    }

    /**
     * The one place a refund row is built, whether it came from our own Billing::refund() call or
     * from the gateway telling us about one issued elsewhere (its dashboard, a cardholder dispute).
     * A refund is always its own row with a positive amount — the original charge is immutable.
     * Pending is a refund the gateway accepted but still has to approve (Paddle) — the money hasn't
     * moved yet, so refundedAmount() leaves it out while refundableRemainder() reserves it.
     */
    public static function recordRefundOf(self $charge, Money $money, ?string $externalId = null, array $raw = [], PaymentStatus $status = PaymentStatus::Paid): self
    {
        return static::create([
            'status' => $status,
            'type' => PaymentType::Refund,
            'gateway' => $charge->gateway,
            'amount' => $money->amount,
            'currency' => $money->currency,
            'external_id' => $externalId,
            'raw_response' => $raw,
            'tenant_id' => $charge->tenant_id,
            'payable_type' => $charge->payable_type,
            'payable_id' => $charge->payable_id,
            'billable_type' => $charge->billable_type,
            'billable_id' => $charge->billable_id,
            'parent_payment_id' => $charge->id,
        ]);
    }

    /**
     * What can still be refunded against this charge, minor units. A refund still awaiting the
     * gateway's approval is reserved here even though refundedAmount() doesn't count it yet —
     * otherwise a second refund could be requested for money the first one is about to return.
     */
    public function refundableRemainder(): int
    {
        return $this->amount - (int) $this->refunds()->withTrashed()
            ->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Pending])
            ->sum('amount');
    }

    /** refundableRemainder() as Money — see money(). */
    public function refundableRemainderMoney(): Money
    {
        return new Money($this->refundableRemainder(), $this->currency);
    }

    /**
     * Lookup by the human-facing payment number ("PAY-2026-000123") — the package stores the
     * column but never generates it; your app assigns numbers in a Payment::creating() hook
     * (numbering schemes are project-specific). See "Payment numbers" in the README.
     */
    public static function findByNumber(string $number): ?self
    {
        return static::query()->where('number', $number)->first();
    }

    /**
     * What the merchant actually receives: amount minus the gateway's fee, minor units. Null while
     * the fee is unknown (the gateway didn't report it and nothing else assigned one) — never a
     * guess. Derived, not stored: refundedAmount() reasoning. See "Gateway fee and net amount" in
     * the README.
     */
    public function netAmount(): ?int
    {
        return $this->fee === null ? null : $this->amount - $this->fee;
    }

    /** The gateway's fee as Money — null while it is unknown, same as the `fee` column. */
    public function feeMoney(): ?Money
    {
        return $this->fee === null ? null : new Money($this->fee, $this->currency);
    }

    /** netAmount() as Money — null while the fee is unknown. */
    public function netMoney(): ?Money
    {
        $net = $this->netAmount();

        return $net === null ? null : new Money($net, $this->currency);
    }

    /** The checkout link is still usable — no need to call charge() again (see BillingManager::charge()). */
    public function hasActivePaymentUrl(): bool
    {
        return $this->payment_url !== null
            && ($this->payment_url_expires_at === null || $this->payment_url_expires_at->isFuture());
    }

    /** @param  Builder<self>  $query */
    public function scopePaid(Builder $query): void
    {
        $query->where('status', PaymentStatus::Paid);
    }

    /** @param  Builder<self>  $query */
    public function scopePending(Builder $query): void
    {
        $query->where('status', PaymentStatus::Pending);
    }

    /** @param  Builder<self>  $query */
    public function scopeForBillable(Builder $query, Model $billable): void
    {
        $query->where('billable_type', $billable->getMorphClass())->where('billable_id', $billable->getKey());
    }
}
