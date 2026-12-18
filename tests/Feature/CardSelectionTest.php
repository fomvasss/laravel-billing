<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Tests\Feature;

use Fomvasss\Billing\Enums\SubscriptionStatus;
use Fomvasss\Billing\Facades\Billing;
use Fomvasss\Billing\Jobs\ProcessWebhookJob;
use Fomvasss\Billing\Models\Payment;
use Fomvasss\Billing\Models\PaymentMethod;
use Fomvasss\Billing\Models\Plan;
use Fomvasss\Billing\Models\Price;
use Fomvasss\Billing\Models\Subscription;
use Fomvasss\Billing\Tests\Fixtures\TestUser;
use Fomvasss\Billing\Tests\TestCase;
use Fomvasss\Billing\Webhooks\BillingWebhookCall;
use Illuminate\Support\Facades\Http;

/**
 * Which saved card a payment went through (payments.payment_method_id), billing.default_card and
 * billing.renewal.card_fallback.
 */
class CardSelectionTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('billing.gateways.monobank.token', 'test-token');
    }

    public function test_a_checkout_records_the_card_it_saved(): void
    {
        $user = TestUser::create(['name' => 'Buyer']);
        $payment = $this->pendingPayment($user);

        $this->checkoutWebhook($payment, 'card_new');

        $method = PaymentMethod::query()->where('external_id', 'card_new')->sole();
        $this->assertSame($method->id, $payment->fresh()->payment_method_id);
    }

    public function test_paying_with_a_known_card_at_checkout_moves_the_default_only_under_last_payment(): void
    {
        $user = TestUser::create(['name' => 'Buyer']);
        $this->card($user, 'card_main', default: true);
        $old = $this->card($user, 'card_old', default: false);

        $this->checkoutWebhook($this->pendingPayment($user), 'card_old');
        $this->assertFalse($old->fresh()->is_default);

        config(['billing.default_card' => 'last_payment']);
        $this->checkoutWebhook($this->pendingPayment($user), 'card_old');
        $this->assertTrue($old->fresh()->is_default);
    }

    public function test_a_late_webhook_of_an_older_payment_does_not_move_the_default_back(): void
    {
        config(['billing.default_card' => 'last_payment']);
        $user = TestUser::create(['name' => 'Buyer']);
        $first = $this->card($user, 'card_first', default: false);
        $second = $this->card($user, 'card_second', default: false);

        $older = $this->pendingPayment($user);
        $this->checkoutWebhook($this->pendingPayment($user), 'card_second');
        $this->assertTrue($second->fresh()->is_default);

        // The older checkout's webhook lands late — its paid_at is backdated to when it was paid
        $older->forceFill(['status' => 'paid', 'paid_at' => now()->subHour(), 'payment_method_id' => $first->id])->save();
        $older->promoteCard();

        $this->assertTrue($second->fresh()->is_default);
        $this->assertFalse($first->fresh()->is_default);
    }

    public function test_charge_with_method_records_the_card_and_promotes_it_once_paid(): void
    {
        config(['billing.default_card' => 'last_payment']);
        Http::fake(['https://api.monobank.ua/api/merchant/wallet/payment' => Http::response(['invoiceId' => 'inv_w', 'status' => 'processing'])]);

        $user = TestUser::create(['name' => 'Buyer']);
        $this->card($user, 'card_main', default: true);
        $spare = $this->card($user, 'card_spare', default: false);
        $payment = $this->pendingPayment($user);

        Billing::chargeWithMethod($payment, $spare);

        $this->assertSame($spare->id, $payment->fresh()->payment_method_id);
        $this->assertFalse($spare->fresh()->is_default);

        $this->webhook(['invoiceId' => 'inv_w', 'status' => 'success', 'reference' => (string) $payment->id]);

        $this->assertTrue($spare->fresh()->is_default);
    }

    public function test_renewal_retries_go_through_the_other_cards_with_card_fallback(): void
    {
        config(['billing.renewal.card_fallback' => true]);
        Http::fake(['https://api.monobank.ua/api/merchant/wallet/payment' => Http::response(['invoiceId' => 'inv_r', 'status' => 'processing'])]);

        $subscription = $this->dueSubscription();
        $user = $subscription->billable;
        $this->card($user, 'card_default', default: true);
        $this->travel(1)->minutes();
        $this->card($user, 'card_expired', default: false, expiresAt: now()->subMonth());
        $this->card($user, 'card_newest', default: false);

        $this->assertSame('card_default', $this->renewalCard($subscription, attempts: 0));
        $this->assertSame('card_newest', $this->renewalCard($subscription, attempts: 1));
        $this->assertSame('card_default', $this->renewalCard($subscription, attempts: 2));
    }

    public function test_renewal_charges_only_the_default_card_without_card_fallback(): void
    {
        Http::fake(['https://api.monobank.ua/api/merchant/wallet/payment' => Http::response(['invoiceId' => 'inv_r', 'status' => 'processing'])]);

        $subscription = $this->dueSubscription();
        $this->card($subscription->billable, 'card_default', default: true);
        $this->card($subscription->billable, 'card_spare', default: false);

        $this->assertSame('card_default', $this->renewalCard($subscription, attempts: 1));
    }

    /** Runs the renewal at the given attempt count and returns the token of the card it charged. */
    private function renewalCard(Subscription $subscription, int $attempts): string
    {
        Payment::query()->delete();
        $subscription->forceFill(['status' => SubscriptionStatus::PastDue, 'recurring_attempts' => $attempts, 'next_retry_at' => null])->save();

        $this->artisan('billing:process-recurring-charges')->assertSuccessful();

        return Payment::query()->sole()->paymentMethod->external_id;
    }

    private function dueSubscription(): Subscription
    {
        $user = TestUser::create(['name' => 'Buyer']);
        $plan = Plan::create(['code' => 'pro-' . uniqid(), 'name' => 'Pro']);
        $price = Price::create([
            'plan_id' => $plan->id,
            'gateway' => 'monobank',
            'currency' => 'UAH',
            'amount' => 2900,
            'pricing_type' => 'flat',
            'interval' => 'month',
            'interval_count' => 1,
        ]);

        return Subscription::create([
            'status' => SubscriptionStatus::Active,
            'gateway' => 'monobank',
            'price_id' => $price->id,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
            'current_period_ends_at' => now()->subDay(),
        ]);
    }

    private function card(TestUser $user, string $token, bool $default, ?\DateTimeInterface $expiresAt = null): PaymentMethod
    {
        return PaymentMethod::create([
            'gateway' => 'monobank',
            'external_customer_id' => 'wallet_' . $user->id,
            'external_id' => $token,
            'is_default' => $default,
            'expires_at' => $expiresAt,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
        ]);
    }

    private function pendingPayment(TestUser $user): Payment
    {
        return Payment::create([
            'status' => 'pending',
            'type' => 'charge',
            'gateway' => 'monobank',
            'amount' => 10000,
            'currency' => 'UAH',
            'payable_type' => TestUser::class,
            'payable_id' => $user->id,
            'billable_type' => TestUser::class,
            'billable_id' => $user->id,
        ]);
    }

    private function checkoutWebhook(Payment $payment, string $cardToken): void
    {
        $this->webhook([
            'invoiceId' => 'inv_' . $payment->id,
            'status' => 'success',
            'reference' => (string) $payment->id,
            'paymentInfo' => ['maskedPan' => '444403******1902', 'paymentSystem' => 'visa'],
            'walletData' => ['walletId' => 'wallet_' . $payment->billable_id, 'cardToken' => $cardToken, 'status' => 'created'],
        ]);
    }

    private function webhook(array $payload): void
    {
        ProcessWebhookJob::dispatch(BillingWebhookCall::create([
            'name' => 'monobank',
            'url' => 'https://example.test/billing/webhooks/monobank',
            'payload' => $payload,
        ]));
    }
}
