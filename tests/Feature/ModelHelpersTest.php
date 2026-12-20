<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Tests\Feature;

use Fomvasss\Billing\Enums\SubscriptionStatus;
use Fomvasss\Billing\Events\SubscriptionCancellationScheduled;
use Fomvasss\Billing\Events\SubscriptionCancellationUndone;
use Fomvasss\Billing\Events\SubscriptionCancelled;
use Fomvasss\Billing\Models\Payment;
use Fomvasss\Billing\Models\Plan;
use Fomvasss\Billing\Models\Price;
use Fomvasss\Billing\Models\Subscription;
use Fomvasss\Billing\Support\Money;
use Fomvasss\Billing\Tests\Fixtures\TestUser;
use Fomvasss\Billing\Tests\TestCase;
use Illuminate\Support\Facades\Event;

class ModelHelpersTest extends TestCase
{
    public function test_subscription_is_active_while_trialing_active_or_within_grace(): void
    {
        $this->assertTrue($this->subscription(['status' => SubscriptionStatus::Trialing])->isActive());
        $this->assertTrue($this->subscription(['status' => SubscriptionStatus::Active])->isActive());
        $this->assertTrue($this->subscription(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()])->isActive());

        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->subDay()])->isActive());
        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::Canceled])->isActive());
        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::Ended])->isActive());
        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::Paused])->isActive());
    }

    public function test_subscription_on_trial_requires_a_future_trial_end(): void
    {
        $this->assertTrue($this->subscription(['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addWeek()])->onTrial());
        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->subDay()])->onTrial());
        $this->assertFalse($this->subscription(['status' => SubscriptionStatus::Active, 'trial_ends_at' => now()->addWeek()])->onTrial());
    }

    public function test_subscription_is_cancelling_until_the_period_ends(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addWeek()]);
        $subscription->cancel(); // at period end

        $this->assertTrue($subscription->fresh()->isCancelling());
        $this->assertFalse($subscription->fresh()->isCanceled());

        $subscription->cancel(atPeriodEnd: false);

        $this->assertTrue($subscription->fresh()->isCanceled());
        $this->assertFalse($subscription->fresh()->isCancelling());
    }

    public function test_a_cancellation_at_period_end_is_announced_once(): void
    {
        Event::fake([SubscriptionCancellationScheduled::class, SubscriptionCancelled::class]);
        $subscription = $this->subscription(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addWeek()]);

        $subscription->cancel();
        $subscription->fresh()->cancel();

        Event::assertDispatchedTimes(SubscriptionCancellationScheduled::class, 1);
        Event::assertNotDispatched(SubscriptionCancelled::class);
    }

    public function test_a_scheduled_cancellation_can_be_undone_until_cancels_at(): void
    {
        Event::fake([SubscriptionCancellationUndone::class, SubscriptionCancelled::class]);
        $subscription = $this->subscription(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addWeek()]);
        $subscription->cancel();

        $subscription->fresh()->undoCancellation();
        $subscription->fresh()->undoCancellation();

        $this->assertNull($subscription->fresh()->cancels_at);
        $this->assertFalse($subscription->fresh()->isCancelling());
        $this->assertTrue($subscription->fresh()->isActive());
        Event::assertDispatchedTimes(SubscriptionCancellationUndone::class, 1);

        $canceled = $this->subscription(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addWeek()]);
        $canceled->cancel(atPeriodEnd: false);
        $canceled->fresh()->undoCancellation();
        $this->assertTrue($canceled->fresh()->isCanceled(), 'завершену підписку не повернути');
        Event::assertDispatchedTimes(SubscriptionCancellationUndone::class, 1);
    }

    public function test_an_immediate_cancellation_is_not_announced_as_scheduled(): void
    {
        Event::fake([SubscriptionCancellationScheduled::class]);

        $this->subscription(['status' => SubscriptionStatus::Active, 'current_period_ends_at' => now()->addWeek()])->cancel(atPeriodEnd: false);
        $this->subscription(['status' => SubscriptionStatus::Incomplete])->cancel();

        Event::assertNotDispatched(SubscriptionCancellationScheduled::class);
    }

    public function test_cancelling_a_trial_at_period_end_keeps_it_until_the_trial_ends(): void
    {
        $trialEndsAt = now()->addWeek()->startOfSecond();
        $subscription = $this->subscription(['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => $trialEndsAt]);

        $subscription->cancel();

        $this->assertSame(SubscriptionStatus::Trialing, $subscription->fresh()->status);
        $this->assertTrue($subscription->fresh()->cancels_at->equalTo($trialEndsAt));
        $this->assertTrue($subscription->fresh()->isActive());

        $subscription->fresh()->recordRenewalSuccess('fake');

        $this->assertNull($subscription->fresh()->cancels_at);
    }

    public function test_cancelling_an_incomplete_subscription_at_period_end_cancels_it_now(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Incomplete]);

        $subscription->cancel();

        $this->assertTrue($subscription->fresh()->isCanceled());
    }

    public function test_a_price_or_plan_with_subscriptions_cannot_be_deleted(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::Canceled]);
        $price = $subscription->price;

        foreach ([$price, $price->plan] as $model) {
            try {
                $model->delete();
                $this->fail(class_basename($model) . ' was deleted');
            } catch (\Fomvasss\Billing\Exceptions\BillingException) {
            }
        }

        $this->assertNotNull($subscription->fresh());

        $unused = Price::create(['plan_id' => $price->plan_id, 'currency' => 'UAH', 'amount' => 100, 'pricing_type' => 'flat']);
        $this->assertTrue($unused->delete());
    }

    public function test_grace_access_can_be_disabled_globally(): void
    {
        $subscription = $this->subscription(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()]);
        $this->assertTrue($subscription->isActive()); // default: access survives the grace window

        config(['billing.grace_access' => false]);

        $this->assertFalse($subscription->isActive()); // now cut immediately, even though grace_ends_at is still future
    }

    public function test_price_grace_access_overrides_the_global_default_either_way(): void
    {
        // global stays true (default), this Price opts OUT — access still cuts immediately
        $noAccess = $this->subscriptionWithPriceMeta(['grace_access' => false], ['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()]);
        $this->assertFalse($noAccess->isActive());

        // global turned off, this Price opts back IN — access survives the grace window
        config(['billing.grace_access' => false]);
        $keepsAccess = $this->subscriptionWithPriceMeta(['grace_access' => true], ['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()]);
        $this->assertTrue($keepsAccess->isActive());
    }

    public function test_subscription_scopes(): void
    {
        $user = TestUser::create(['name' => 'Buyer']);
        $this->subscription(['status' => SubscriptionStatus::Active], $user);
        $this->subscription(['status' => SubscriptionStatus::Canceled], $user);
        // active() matches isActive(): past_due inside the grace window still counts, expired doesn't
        $this->subscription(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()], $user);
        $this->subscription(['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->subDay()], $user);

        $this->assertCount(2, Subscription::active()->get());
        $this->assertCount(4, Subscription::forBillable($user)->get());
    }

    public function test_active_scope_respects_the_grace_access_override(): void
    {
        // matches isActive(): a past_due row with grace_access=false must NOT count as active,
        // even while grace_ends_at is still in the future.
        $this->subscriptionWithPriceMeta(['grace_access' => false], ['status' => SubscriptionStatus::PastDue, 'grace_ends_at' => now()->addDay()]);
        $this->subscription(['status' => SubscriptionStatus::Active]);

        $this->assertCount(1, Subscription::active()->get());
    }

    public function test_payment_status_helpers_and_scopes(): void
    {
        $user = TestUser::create(['name' => 'Buyer']);
        $paid = $this->payment(['status' => 'paid'], $user);
        $pending = $this->payment(['status' => 'pending'], $user);

        $this->assertTrue($paid->isPaid());
        $this->assertFalse($paid->isPending());
        $this->assertTrue($pending->isPending());
        $this->assertFalse($pending->isFailed());
        $this->assertFalse($paid->isRefund());

        $this->assertCount(1, Payment::paid()->get());
        $this->assertCount(1, Payment::pending()->get());
        $this->assertCount(2, Payment::forBillable($user)->get());
    }

    public function test_payment_refunded_amount_sums_only_paid_refunds(): void
    {
        $charge = $this->payment(['status' => 'paid', 'amount' => 10000]);

        $this->payment(['status' => 'paid', 'type' => 'refund', 'amount' => 2500, 'parent_payment_id' => $charge->id]);
        $this->payment(['status' => 'failed', 'type' => 'refund', 'amount' => 9999, 'parent_payment_id' => $charge->id]);

        $this->assertSame(2500, $charge->refundedAmount());
    }

    /** The int getters stay ints; the Money twins just pair them with the row's currency. */
    public function test_payment_money_helpers_mirror_the_integer_ones(): void
    {
        $charge = $this->payment(['status' => 'paid', 'amount' => 10000, 'fee' => 130]);
        $this->payment(['status' => 'paid', 'type' => 'refund', 'amount' => 2500, 'parent_payment_id' => $charge->id]);

        $this->assertTrue($charge->money()->equals(new Money(10000, 'UAH')));
        $this->assertTrue($charge->feeMoney()->equals(new Money(130, 'UAH')));
        $this->assertTrue($charge->netMoney()->equals(new Money(9870, 'UAH')));
        $this->assertTrue($charge->refundedMoney()->equals(new Money(2500, 'UAH')));
        $this->assertTrue($charge->refundableRemainderMoney()->equals(new Money(7500, 'UAH')));

        $this->assertSame(10000, $charge->amount);
        $this->assertSame('100.00', $charge->money()->toDecimal());
    }

    /** An unknown fee stays unknown — null, never a Money(0) that reads as "no commission". */
    public function test_payment_money_helpers_keep_an_unknown_fee_null(): void
    {
        $charge = $this->payment(['status' => 'paid', 'amount' => 10000]);

        $this->assertNull($charge->fee);
        $this->assertNull($charge->feeMoney());
        $this->assertNull($charge->netMoney());
    }

    public function test_price_money_pairs_the_amount_with_its_currency(): void
    {
        $plan = Plan::create(['code' => 'pro-' . uniqid(), 'name' => 'Pro']);
        $price = Price::create(['plan_id' => $plan->id, 'currency' => 'USD', 'amount' => 1999, 'pricing_type' => 'flat']);

        $this->assertTrue($price->money()->equals(new Money(1999, 'USD')));
        $this->assertSame('19.99', $price->money()->toDecimal());
    }

    public function test_payment_has_active_payment_url(): void
    {
        $this->assertFalse($this->payment([])->hasActivePaymentUrl());
        $this->assertTrue($this->payment(['payment_url' => 'https://x.test', 'payment_url_expires_at' => null])->hasActivePaymentUrl());
        $this->assertTrue($this->payment(['payment_url' => 'https://x.test', 'payment_url_expires_at' => now()->addHour()])->hasActivePaymentUrl());
        $this->assertFalse($this->payment(['payment_url' => 'https://x.test', 'payment_url_expires_at' => now()->subHour()])->hasActivePaymentUrl());
    }

    private function subscription(array $attributes, ?TestUser $user = null): Subscription
    {
        $user ??= TestUser::create(['name' => 'Buyer']);
        $plan = Plan::create(['code' => 'pro-' . uniqid(), 'name' => 'Pro']);
        $price = Price::create(['plan_id' => $plan->id, 'currency' => 'UAH', 'amount' => 10000, 'pricing_type' => 'flat', 'interval' => 'month', 'interval_count' => 1]);

        return Subscription::create([
            'gateway' => 'fake',
            'price_id' => $price->id,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
            ...$attributes,
        ]);
    }

    /** Same as subscription(), but the Price carries its own attributes (e.g. grace_access). */
    private function subscriptionWithPriceMeta(array $priceAttributes, array $attributes, ?TestUser $user = null): Subscription
    {
        $user ??= TestUser::create(['name' => 'Buyer']);
        $plan = Plan::create(['code' => 'pro-' . uniqid(), 'name' => 'Pro']);
        $price = Price::create([
            'plan_id' => $plan->id,
            'currency' => 'UAH',
            'amount' => 10000,
            'pricing_type' => 'flat',
            'interval' => 'month',
            'interval_count' => 1,
            ...$priceAttributes,
        ]);

        return Subscription::create([
            'gateway' => 'fake',
            'price_id' => $price->id,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
            ...$attributes,
        ]);
    }

    private function payment(array $attributes, ?TestUser $user = null): Payment
    {
        $user ??= TestUser::create(['name' => 'Buyer']);

        return Payment::create([
            'status' => 'pending',
            'type' => 'charge',
            'gateway' => 'fake',
            'amount' => 10000,
            'currency' => 'UAH',
            'payable_type' => TestUser::class,
            'payable_id' => $user->id,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
            ...$attributes,
        ]);
    }
}
