<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Models;

use Fomvasss\Billing\BillingManager;
use Fomvasss\Billing\Concerns\DerivesTenantId;
use Fomvasss\Billing\Contracts\ManagesProviderSubscriptions;
use Fomvasss\Billing\DTO\SubscriptionSnapshot;
use Fomvasss\Billing\Enums\Interval;
use Fomvasss\Billing\Enums\PricingType;
use Fomvasss\Billing\Enums\SubscriptionStatus;
use Fomvasss\Billing\Events\SubscriptionAccessSuspended;
use Fomvasss\Billing\Events\SubscriptionCancellationScheduled;
use Fomvasss\Billing\Events\SubscriptionCancellationUndone;
use Fomvasss\Billing\Events\SubscriptionCancelled;
use Fomvasss\Billing\Events\SubscriptionCreated;
use Fomvasss\Billing\Events\SubscriptionPaused;
use Fomvasss\Billing\Events\SubscriptionQuotaReset;
use Fomvasss\Billing\Events\SubscriptionPaymentFailed;
use Fomvasss\Billing\Events\SubscriptionRenewed;
use Fomvasss\Billing\Events\SubscriptionResumed;
use Fomvasss\Billing\Events\UsageLimitReached;
use Fomvasss\Billing\Exceptions\BillingException;
use Fomvasss\Billing\Exceptions\NotSupportedException;
use Fomvasss\Billing\Support\Intervals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Subscription extends Model
{
    use DerivesTenantId;
    use HasUuids;

    protected $table = 'billing_subscriptions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'qty' => 'integer',
            'current_usage' => 'float',
            'trial_ends_at' => 'datetime',
            'trial_notices_sent' => 'array',
            'current_period_ends_at' => 'datetime',
            'quota_period_ends_at' => 'datetime',
            'period_notices_sent' => 'array',
            'cancels_at' => 'datetime',
            'pause_ends_at' => 'datetime',
            'grace_ends_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'recurring_attempts' => 'integer',
            'provider_synced_at' => 'datetime',
        ];
    }

    /**
     * Fills trial_ends_at from the Price's trial_days when a subscription is created as `trialing`
     * without an explicit end date — otherwise the column would have to be restated at every call
     * site that already picked the price. Deliberately narrow: only for a row that says it is a
     * trial (a trial_ends_at on an `active` row is dead data — `onTrial()` and `billing:expire-trials`
     * both key off the status), and never overriding a date the caller passed itself.
     */
    protected static function booted(): void
    {
        static::creating(function (self $subscription) {
            // A price with its own quota cycle needs its first boundary from the moment the
            // subscription starts — including a trial, where the allowance is already usable and
            // no renewal has happened yet to stamp one.
            if ($subscription->quota_period_ends_at === null && $subscription->price?->hasOwnQuotaCycle()) {
                $subscription->quota_period_ends_at = $subscription->nextQuotaPeriodEnd();
            }

            if ($subscription->trial_ends_at !== null || $subscription->status !== SubscriptionStatus::Trialing) {
                return;
            }

            $trialDays = $subscription->price?->trial_days ?? 0;

            if ($trialDays > 0) {
                $subscription->trial_ends_at = now()->addDays($trialDays);
            }
        });
    }

    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    public function price(): BelongsTo
    {
        return $this->belongsTo(Price::class);
    }

    /**
     * Quota consumption for the current period, orthogonal to price.pricing_type (works on flat
     * prices too — see "Ліміти/квоти" in the package plan). $idempotencyKey guards against
     * double-counting a retried call (cache, not a durable ledger — see plan for why).
     */
    public function reportUsage(float $quantity, ?string $idempotencyKey = null): void
    {
        // Usage only ever goes up within a period — a negative "correction" would silently undo
        // metered billing. Reset it explicitly (or let a paid renewal do it) instead.
        if ($quantity < 0) {
            throw new \InvalidArgumentException("Usage quantity cannot be negative, got {$quantity}.");
        }

        if ($idempotencyKey && ! Cache::add("billing:usage:{$this->id}:{$idempotencyKey}", true, now()->addDay())) {
            return;
        }

        $wasOverLimit = $this->remainingUsage() !== null && $this->remainingUsage() <= 0;

        $this->increment('current_usage', $quantity);

        $includedUnits = $this->price?->included_units;

        if ($includedUnits !== null && ! $wasOverLimit && $this->current_usage >= $includedUnits) {
            UsageLimitReached::dispatch($this->fresh());
        }
    }

    /** Null when the price has no quota (included_units is null) — pure pay-as-you-go. */
    public function remainingUsage(): ?float
    {
        $includedUnits = $this->price?->included_units;

        return $includedUnits === null ? null : $includedUnits - $this->current_usage;
    }

    /**
     * A package-managed subscription pauses locally — the gateway is never called (see greespi's
     * paused status in the package plan). $until schedules an automatic resume() via
     * billing:expire-pauses; omit for an indefinite pause that only an explicit resume() ends.
     * A provider-managed one asks the provider, which may pause right away or only at the end of
     * the period — the row takes whatever state the provider reports back.
     */
    public function pause(?\DateTimeInterface $until = null): void
    {
        if ($this->isProviderManaged()) {
            $this->applyProviderSnapshot($this->providerDriver()->pause($this, $until));

            return;
        }

        if ($this->status === SubscriptionStatus::Paused) {
            return;
        }

        $this->update(['status' => SubscriptionStatus::Paused, 'pause_ends_at' => $until]);

        SubscriptionPaused::dispatch($this);
    }

    public function resume(): void
    {
        if ($this->isProviderManaged()) {
            $this->applyProviderSnapshot($this->providerDriver()->resume($this));

            return;
        }

        if ($this->status !== SubscriptionStatus::Paused) {
            return;
        }

        $this->update([
            'status' => SubscriptionStatus::Active,
            'pause_ends_at' => null,
            // A period that ran out during the pause restarts now: renewing it from the old end
            // would leave the new end in the past too, and every run would charge again until
            // the period caught up with today.
            ...($this->current_period_ends_at?->isPast() ? ['current_period_ends_at' => now()] : []),
        ]);

        SubscriptionResumed::dispatch($this);
    }

    /**
     * A package-managed subscription cancels locally: at period end it only schedules cancels_at,
     * which billing:process-recurring-charges finalizes. A provider-managed one is cancelled by the
     * provider — cancelling only our row would leave the provider billing the customer.
     */
    public function cancel(bool $atPeriodEnd = true): void
    {
        if ($this->isProviderManaged()) {
            $this->applyProviderSnapshot($this->providerDriver()->cancel($this, $atPeriodEnd));

            return;
        }

        // a trial has no paid period yet — it runs until trial_ends_at; an incomplete row has
        // nothing to run until, so it cancels now
        $endsAt = $this->current_period_ends_at
            ?? ($this->status === SubscriptionStatus::Trialing ? $this->trial_ends_at : null);

        if ($atPeriodEnd && $endsAt !== null) {
            $scheduled = $this->cancels_at === null;

            $this->update(['cancels_at' => $endsAt]);

            if ($scheduled) {
                SubscriptionCancellationScheduled::dispatch($this);
            }

            return;
        }

        $this->markCanceled(['cancels_at' => now()]);
    }

    /**
     * Withdraws a cancellation at period end while the subscription still runs: clears cancels_at,
     * so billing:process-recurring-charges renews it as before. Nothing is charged — the period is
     * paid. A finalized (`canceled`) row can't come back: that is a new subscription. Provider-managed
     * rows aren't supported — the provider holds the cancellation, clearing our row alone would lie.
     */
    public function undoCancellation(): void
    {
        if ($this->isProviderManaged()) {
            throw new NotSupportedException('Undoing a cancellation is not supported for provider-managed subscriptions.');
        }

        if (! $this->isCancelling()) {
            return;
        }

        $this->update(['cancels_at' => null]);

        SubscriptionCancellationUndone::dispatch($this);
    }

    /**
     * The one way into `canceled`: stamps the status, clears the dunning schedule and dispatches
     * SubscriptionCancelled. next_retry_at/grace_ends_at describe a live dunning episode, and the
     * episode is over — kept on a canceled row they are a retry date that will never come and a
     * grace window nothing honours, read back by everything that renders a subscription (admin
     * cards, a "your subscription was cancelled" email that has both dates in its tokens).
     * recurring_attempts stays: it's the record of how many tries the episode took, not a promise
     * of another one.
     */
    public function markCanceled(array $attributes = []): void
    {
        $this->update([
            ...$attributes,
            'status' => SubscriptionStatus::Canceled,
            'cancels_at' => $attributes['cancels_at'] ?? $this->cancels_at ?? now(),
            'grace_ends_at' => null,
            'next_retry_at' => null,
        ]);

        SubscriptionCancelled::dispatch($this);
    }

    /**
     * A package-managed subscription swaps the price locally, with no proration — the next renewal
     * simply charges the new one. A provider-managed one asks the provider, whose own proration
     * rules apply.
     */
    public function swapPlan(Price $newPrice): void
    {
        if ($this->isProviderManaged()) {
            $this->applyProviderSnapshot($this->providerDriver()->swapPrice($this, $newPrice));

            return;
        }

        $this->update(['price_id' => $newPrice->id]);
    }

    /**
     * The one way a provider-managed subscription's state is written — from a webhook (through
     * WebhookResultDispatcher, inside the dedup claim) or from the provider's answer to a forwarded
     * cancel/pause/resume/swap. The events come from comparing the state before and after, so a
     * driver never picks them, and a snapshot that changes nothing fires nothing:
     *
     * - the paid period moved forward on an active row → SubscriptionRenewed (previous status)
     * - first link to the provider (external_id was null) → SubscriptionCreated
     * - into canceled → SubscriptionCancelled
     * - cancels_at newly set on a row still running → SubscriptionCancellationScheduled
     * - into past_due → SubscriptionPaymentFailed, plus SubscriptionAccessSuspended without grace access
     * - into paused / out of paused → SubscriptionPaused / SubscriptionResumed
     *
     * The package's own dunning fields (recurring_attempts, grace_ends_at, next_retry_at) are never
     * touched — the provider runs the dunning. Returns false, writing nothing, for a snapshot older
     * than the last one applied: providers don't deliver in order.
     */
    public function applyProviderSnapshot(SubscriptionSnapshot $snapshot): bool
    {
        if ($snapshot->occurredAt !== null
            && $this->provider_synced_at !== null
            && Carbon::instance($snapshot->occurredAt)->lt($this->provider_synced_at)) {
            return false;
        }

        $previousStatus = $this->status;
        $wasLinked = $this->isProviderManaged();
        $wasScheduled = $this->cancels_at !== null;
        // The paid period only ever moves forward: an older invoice processed late (deliveries
        // aren't ordered, and a driver that re-fetches state can't tell) must not pull it back.
        $periodEnd = $snapshot->currentPeriodEndsAt !== null ? Carbon::instance($snapshot->currentPeriodEndsAt) : null;
        $periodEnd = $periodEnd !== null && ($this->current_period_ends_at === null || $periodEnd->gt($this->current_period_ends_at))
            ? $periodEnd
            : null;
        $renewed = $snapshot->status === SubscriptionStatus::Active && $periodEnd !== null;

        $this->fill([
            'external_id' => $snapshot->externalId,
            'status' => $snapshot->status,
            'cancels_at' => $snapshot->cancelsAt,
            'pause_ends_at' => $snapshot->pauseEndsAt,
            'provider_synced_at' => $snapshot->occurredAt ?? now(),
            ...($periodEnd !== null ? ['current_period_ends_at' => $periodEnd] : []),
            ...($snapshot->trialEndsAt !== null ? ['trial_ends_at' => $snapshot->trialEndsAt] : []),
            ...($snapshot->priceId !== null ? ['price_id' => $snapshot->priceId] : []),
        ]);

        if ($snapshot->priceId !== null) {
            $this->unsetRelation('price');
        }

        if ($renewed) {
            $this->fill(['period_notices_sent' => null, ...$this->freshAllowance()]);
        }

        $this->save();

        if (! $wasLinked) {
            SubscriptionCreated::dispatch($this);
        }

        if ($renewed) {
            SubscriptionRenewed::dispatch($this, $previousStatus);
        }

        if (! $wasScheduled && $this->cancels_at !== null && $this->status !== SubscriptionStatus::Canceled) {
            SubscriptionCancellationScheduled::dispatch($this);
        }

        if ($this->status !== $previousStatus) {
            match ($this->status) {
                SubscriptionStatus::Canceled => SubscriptionCancelled::dispatch($this),
                SubscriptionStatus::PastDue => $this->announceProviderPastDue(),
                SubscriptionStatus::Paused => SubscriptionPaused::dispatch($this),
                default => $previousStatus === SubscriptionStatus::Paused ? SubscriptionResumed::dispatch($this) : null,
            };
        }

        return true;
    }

    private function announceProviderPastDue(): void
    {
        SubscriptionPaymentFailed::dispatch($this);

        if (! $this->hasGraceAccess()) {
            SubscriptionAccessSuspended::dispatch($this);
        }
    }

    /**
     * Usage and quota for a fresh paid period — shared by a package renewal and a provider one.
     * Usage resets when it drove the bill (metered) OR when the price carries a period quota
     * (included_units) — a fresh paid period means a fresh allowance either way. Quota-less
     * flat/licensed usage is left alone: there it's just a counter the consumer owns. A price with
     * its own quota cycle restarts it from now rather than continuing the old cadence: the
     * allowance was just zeroed, so the next reset is a full cycle away.
     */
    private function freshAllowance(): array
    {
        $price = $this->price;

        return [
            'current_usage' => $price !== null && ($price->pricing_type === PricingType::Metered || $price->included_units !== null)
                ? 0
                : $this->current_usage,
            'quota_period_ends_at' => $price?->hasOwnQuotaCycle()
                ? $this->nextQuotaPeriodEnd(now())
                : $this->quota_period_ends_at,
        ];
    }

    private function providerDriver(): ManagesProviderSubscriptions
    {
        if ($this->gateway === null) {
            throw new BillingException("Subscription {$this->id} is provider-managed but has no gateway.");
        }

        $driver = app(BillingManager::class)->driver($this->gateway, $this->billable?->tenantId());

        if (! $driver instanceof ManagesProviderSubscriptions) {
            throw NotSupportedException::forCapability($this->gateway, ManagesProviderSubscriptions::class);
        }

        return $driver;
    }

    /**
     * The successful counterpart of recordRenewalFailure(): moves into the next period and clears
     * the whole dunning state. Shared by a paid renewal (HandleSubscriptionPaymentOutcome), by the
     * first payment of an `incomplete` subscription — the checkout that created the row — and by a
     * renewal that owed nothing at all and so never reached a gateway (ProcessRecurringChargesCommand
     * on a metered period with zero consumption).
     *
     * Returns false, changing nothing, for a subscription that is no longer running: a late or
     * replayed success must not silently revive a canceled/ended one, nor cut a pause short and
     * strand pause_ends_at. Reviving those is a product decision the consumer makes from its own
     * PaymentSucceeded listener, not something a stray webhook should do on its own.
     */
    public function recordRenewalSuccess(?string $gateway = null): bool
    {
        if (! in_array($this->status, [SubscriptionStatus::Incomplete, SubscriptionStatus::Trialing, SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)) {
            Log::warning('Billing: ignored a renewal success for a subscription that is no longer running', [
                'subscription_id' => $this->id,
                'status' => $this->status->value,
            ]);

            return false;
        }

        // Captured before the update — by dispatch time the row is `active` either way, and the
        // transition it came from is what tells a welcome apart from a renewal (same reason
        // recordRenewalFailure() captures $wasPastDue).
        $previousStatus = $this->status;

        $this->update([
            'status' => SubscriptionStatus::Active,
            // A trial subscription is created before anyone knows how it will be paid
            // (gateway=null) — the first successful payment is what decides it, and without this
            // stamp process-recurring-charges (whereNotNull gateway) would never renew it.
            'gateway' => $this->gateway ?? $gateway,
            'current_period_ends_at' => $this->nextPeriodEnd(),
            // A fresh period gets a fresh set of ending notices — the old markers described the
            // period that just got paid for.
            'period_notices_sent' => null,
            'recurring_attempts' => 0,
            'grace_ends_at' => null,
            'next_retry_at' => null,
            // paying for a trial scheduled to cancel at its end is a change of mind
            ...($previousStatus === SubscriptionStatus::Trialing ? ['cancels_at' => null] : []),
            ...$this->freshAllowance(),
        ]);

        SubscriptionRenewed::dispatch($this, $previousStatus);

        return true;
    }

    /** Null for a one-off/lifetime price — there is no recurring cycle to advance. */
    public function nextPeriodEnd(): ?Carbon
    {
        $price = $this->price;

        if ($price?->interval === null) {
            return null;
        }

        // NoOverflow inside advance(): Jan 30 + 1 month is Feb 28, not "Feb 30" spilling into
        // Mar 2 (Carbon overflows by default). Known simplification: after one clamp the anchor
        // day stays clamped (Jan 31 → Feb 28 → Mar 28), we don't keep the original day-of-month
        // the way Stripe's billing anchor does.
        return $this->advance($this->current_period_ends_at ?? now(), $price->interval, $price->interval_count);
    }

    /**
     * The next quota boundary for a price that renews its allowance on its own cadence
     * (price.quota_interval) — null for every other price, where the quota simply lives on the
     * paid period. $base defaults to the current boundary so repeated calls walk the cycle
     * forward instead of re-anchoring to the moment the method happened to be called.
     */
    public function nextQuotaPeriodEnd(?Carbon $base = null): ?Carbon
    {
        $price = $this->price;

        if (! $price?->hasOwnQuotaCycle()) {
            return null;
        }

        return $this->advance($base ?? $this->quota_period_ends_at ?? now(), $price->quota_interval, $price->quota_interval_count);
    }

    /**
     * Zeroes the allowance and moves the boundary to the next future one. Catch-up is deliberate:
     * if the scheduler was down for three months the customer gets one fresh allowance, not three
     * — an unused month expires, it does not accumulate. Returns false when there is nothing to
     * do, so the caller can tell a real reset from a no-op.
     */
    public function resetUsageQuota(): bool
    {
        if (! $this->price?->hasOwnQuotaCycle() || $this->quota_period_ends_at === null) {
            return false;
        }

        if ($this->quota_period_ends_at->isFuture()) {
            return false;
        }

        $boundary = $this->quota_period_ends_at;

        // A loop, not a single add: the gap since the missed boundary can span several cycles.
        do {
            $boundary = $this->advance($boundary, $this->price->quota_interval, $this->price->quota_interval_count);
        } while ($boundary->isPast());

        $this->update(['current_usage' => 0, 'quota_period_ends_at' => $boundary]);

        SubscriptionQuotaReset::dispatch($this);

        return true;
    }

    private function advance(Carbon $base, Interval $interval, int $count): Carbon
    {
        return match ($interval) {
            Interval::Minute => $base->copy()->addMinutes($count),
            Interval::Hour => $base->copy()->addHours($count),
            Interval::Day => $base->copy()->addDays($count),
            Interval::Week => $base->copy()->addWeeks($count),
            // NoOverflow — see nextPeriodEnd() for why, and for the known anchor-day simplification.
            Interval::Month => $base->copy()->addMonthsNoOverflow($count),
            Interval::Year => $base->copy()->addYearsNoOverflow($count),
        };
    }

    /**
     * The dunning step: bumps recurring_attempts, either schedules the next retry inside a grace
     * window or — once max_recurring_attempts is reached — cancels outright. Shared by an actual
     * declined charge (HandleSubscriptionPaymentOutcome::handlePaymentFailed()) and a renewal that
     * never got as far as calling the gateway because there's no saved card to charge
     * (ProcessRecurringChargesCommand) — from the customer's perspective "no card on file" and "the
     * card was declined" deserve the identical grace/retry treatment, not a silent no-op for the
     * former. Callers own the trial/gateway-less guards that decide whether this is even reachable.
     */
    public function recordRenewalFailure(): void
    {
        $attempts = $this->recurring_attempts + 1;
        $maxAttempts = (int) config('billing.max_recurring_attempts', 4);
        $intervals = $this->retryIntervals();
        // Captured before the update: access is only ever "cut" on the transition INTO past_due,
        // never on a later retry within the same episode (it's already off by then).
        $wasPastDue = $this->status === SubscriptionStatus::PastDue;

        // An empty interval list means "don't retry at all" (the same "[] = off" the trial notices
        // use) — the first failed renewal is then also the last.
        if ($intervals === [] || $attempts >= $maxAttempts) {
            $this->markCanceled(['recurring_attempts' => $attempts, 'cancels_at' => now()]);

            return;
        }

        // Spaces the retries out — without this, the scheduler would re-pick a past_due
        // subscription every run and burn through max_recurring_attempts within minutes, making
        // the grace window meaningless.
        $nextRetryAt = now()->add(Intervals::parse($intervals[min($attempts, count($intervals)) - 1], 'retry interval'));

        $this->update([
            'status' => SubscriptionStatus::PastDue,
            'recurring_attempts' => $attempts,
            // Anchored on the next attempt, not on now(): the window has to outlive the wait, or a
            // retry pace longer than grace_period_days would cut access off between two attempts
            // and hand it back on the next failure — access flickering on and off mid-dunning.
            'grace_ends_at' => $nextRetryAt->copy()->addDays((int) config('billing.grace_period_days', 3)),
            'next_retry_at' => $nextRetryAt,
        ]);

        SubscriptionPaymentFailed::dispatch($this);

        if (! $wasPastDue && ! $this->hasGraceAccess()) {
            SubscriptionAccessSuspended::dispatch($this);
        }
    }

    /**
     * The dunning pace for this subscription: the Price's own retry_intervals when it has one,
     * otherwise config('billing.retry_intervals') — null on the Price means "use the global list",
     * [] means "no retries for this price". Entry n paces the wait after failure n, and a list
     * shorter than max_recurring_attempts repeats its last entry (see recordRenewalFailure()).
     *
     * @return list<string|int>
     */
    public function retryIntervals(): array
    {
        return array_values($this->price?->retry_intervals ?? (array) config('billing.retry_intervals', ['6 hours', '24 hours', '48 hours']));
    }

    /**
     * When SubscriptionPeriodEnding fires before current_period_ends_at: the Price's own
     * period_ending_notices when it has one, otherwise config('billing.period_ending_notices').
     * null on the Price means "use the global list", [] means "no notices for this price". Same
     * entry shape as trial_ending_notices (a CarbonInterval string, or an int = minutes), and off
     * globally by default — an advance renewal notice is a policy, not a universal need.
     *
     * @return list<string|int>
     */
    public function periodEndingNotices(): array
    {
        return array_values($this->price?->period_ending_notices ?? (array) config('billing.period_ending_notices', []));
    }

    /**
     * Whether isActive() stays true for a past_due subscription while dunning retries run
     * (grace_access=true, the default) or turns false the moment the first renewal fails
     * (grace_access=false) — config('billing.grace_access'), overridable per Price. Purely an
     * access policy: recurring_attempts/grace_ends_at and the retry cycle are unaffected either way.
     */
    public function hasGraceAccess(): bool
    {
        return $this->price?->grace_access ?? (bool) config('billing.grace_access', true);
    }

    /**
     * The gateway owns this subscription's lifecycle (it was started through
     * Billing::startSubscription() and carries the provider's own reference in external_id) —
     * renewals, dunning and trial conversion happen on the provider's side and reach this row only
     * through applyProviderSnapshot(). The package's schedulers and its payment-outcome listener
     * skip such rows; cancel()/pause()/resume()/swapPlan() forward to the provider.
     * external_id null = package-managed, the default.
     * Per-SUBSCRIPTION, not per-gateway, on purpose: Stripe supports both modes at once.
     */
    public function isProviderManaged(): bool
    {
        return $this->external_id !== null;
    }

    /**
     * "Is the customer entitled to the service right now" — the one check most consumer code
     * actually wants, and deliberately NOT the same question as `status === Active`.
     *
     * Entitlement is derived from the row's own dates, never from how recently a scheduled command
     * ran: `billing:expire-trials`, `billing:expire-pauses` and the cancellation pass of
     * `billing:process-recurring-charges` only materialize a status that this method already
     * treats as settled. Turn the whole schedule off and access stays correct — only events and
     * housekeeping stop. Three boundaries are hard, because nothing that happens later can undo
     * them: a trial that ran out, a cancellation the customer already scheduled, and a pause whose
     * resume time has come (access returns at pause_ends_at, not at the next hourly run).
     *
     * The end of a paid period is deliberately NOT one of them: the renewal charge goes out within
     * the minute and resolves asynchronously through a webhook, so cutting access at
     * current_period_ends_at would blink every customer offline on every renewal. That boundary is
     * dunning's job — past_due plus the grace window.
     *
     * A provider-managed subscription softens two more boundaries, both for the same reason: the
     * provider decides, and tells us by webhook. The end of a trial is the provider converting it
     * (a hard cut would blink the customer offline until that webhook lands), and past_due has no
     * grace window of ours — the provider owns the dunning and cancels when it gives up, so access
     * follows hasGraceAccess() alone for as long as the provider keeps it past_due.
     *
     * scopeActive() is the same predicate in SQL and is covered by a parity test — change one,
     * change both.
     */
    public function isActive(): bool
    {
        if ($this->cancels_at !== null && $this->cancels_at->isPast()) {
            return false;
        }

        return match ($this->status) {
            SubscriptionStatus::Trialing => $this->isProviderManaged() || $this->trial_ends_at === null || $this->trial_ends_at->isFuture(),
            SubscriptionStatus::Active => true,
            SubscriptionStatus::PastDue => $this->hasGraceAccess() && ($this->isProviderManaged() || $this->onGracePeriod()),
            // A scheduled resume that is already due: expire-pauses will flip the status on its
            // next run, but the customer's own instruction took effect at pause_ends_at.
            SubscriptionStatus::Paused => $this->pause_ends_at !== null && $this->pause_ends_at->isPast(),
            default => false,
        };
    }

    public function onTrial(): bool
    {
        return $this->status === SubscriptionStatus::Trialing
            && ($this->trial_ends_at === null || $this->trial_ends_at->isFuture());
    }

    /** A failed renewal still being retried — access usually stays on until this window closes. */
    public function onGracePeriod(): bool
    {
        return $this->grace_ends_at !== null && $this->grace_ends_at->isFuture();
    }

    public function isCanceled(): bool
    {
        return $this->status === SubscriptionStatus::Canceled;
    }

    /** Cancelled at period end (cancel()) but still running until then. */
    public function isCancelling(): bool
    {
        return $this->cancels_at !== null && $this->cancels_at->isFuture() && ! $this->isCanceled();
    }

    /**
     * The SQL half of isActive() — same predicate, same three hard boundaries, including past_due
     * still inside the dunning grace window. Kept honest by a parity test that runs one fixture
     * matrix through both halves and demands the same answer, so this is not a comment asking to
     * be remembered: change one, the test fails until you change the other.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        // Mirrors hasGraceAccess(): a Price with grace_access=true always counts; grace_access=null
        // falls back to the global default, so it's only added to the sub-query when that default
        // is actually true (grace_access=false on a Price is never included either way).
        $graceAccessDefault = (bool) config('billing.grace_access', true);

        $query
            ->where(fn (Builder $query) => $query->whereNull('cancels_at')->orWhere('cancels_at', '>', now()))
            ->where(function (Builder $query) use ($graceAccessDefault) {
                $query->where(fn (Builder $query) => $query
                    ->where('status', SubscriptionStatus::Trialing)
                    ->where(fn (Builder $query) => $query->whereNull('trial_ends_at')->orWhere('trial_ends_at', '>', now())->orWhereNotNull('external_id')))
                    ->orWhere('status', SubscriptionStatus::Active)
                    ->orWhere(fn (Builder $query) => $query
                        ->where('status', SubscriptionStatus::Paused)
                        ->whereNotNull('pause_ends_at')
                        ->where('pause_ends_at', '<=', now()))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('status', SubscriptionStatus::PastDue)
                        ->where(fn (Builder $query) => $query->where('grace_ends_at', '>', now())->orWhereNotNull('external_id'))
                        ->whereHas('price', function (Builder $priceQuery) use ($graceAccessDefault) {
                            $priceQuery->where('grace_access', true);

                            if ($graceAccessDefault) {
                                $priceQuery->orWhereNull('grace_access');
                            }
                        }));
            });
    }

    /** @param  Builder<self>  $query */
    public function scopeForBillable(Builder $query, Model $billable): void
    {
        $query->where('billable_type', $billable->getMorphClass())->where('billable_id', $billable->getKey());
    }
}
