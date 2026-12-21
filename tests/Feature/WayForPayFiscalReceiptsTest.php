<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Tests\Feature;

use Fomvasss\Billing\DTO\FiscalReceipt;
use Fomvasss\Billing\Facades\Billing;
use Fomvasss\Billing\Models\Payment;
use Fomvasss\Billing\Tests\Fixtures\TestUser;
use Fomvasss\Billing\Tests\TestCase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * CHECK_STATUS v2 `prroLink` / `prroNumber` — one receipt per order. The responses are shaped on
 * the test merchant's (fields present, "" when not fiscalized); a fiscalized one wasn't seen live.
 */
class WayForPayFiscalReceiptsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('billing.gateways.wayforpay.merchant_account', 'test_merchant');
        $app['config']->set('billing.gateways.wayforpay.merchant_domain', 'example.test');
        $app['config']->set('billing.gateways.wayforpay.secret_key', 'secret_test');
    }

    public function test_a_fiscalized_order_gives_one_sale_receipt(): void
    {
        $this->fakeStatus(['transactionStatus' => 'Approved', 'prroLink' => 'https://receipt.example.test/r/abc', 'prroNumber' => '12345', 'cardPan' => '41****1111']);
        $payment = $this->payment();

        $receipts = Billing::fiscalReceipts($payment);

        $this->assertCount(1, $receipts);
        $this->assertSame('12345', $receipts[0]->id);
        $this->assertSame('12345', $receipts[0]->number);
        $this->assertSame(FiscalReceipt::TYPE_SALE, $receipts[0]->type);
        $this->assertTrue($receipts[0]->done);
        $this->assertSame('https://receipt.example.test/r/abc', $receipts[0]->receiptUrl);
        $this->assertNull($receipts[0]->url);
        $this->assertNull($receipts[0]->expiresAt);
        $this->assertArrayNotHasKey('cardPan', $receipts[0]->raw);

        Http::assertSent(fn ($request) => $request['transactionType'] === 'CHECK_STATUS'
            && $request['apiVersion'] === 2
            && $request['orderReference'] === (string) $payment->id
            && $request['merchantSignature'] === hash_hmac('md5', 'test_merchant;' . $payment->id, 'secret_test'));
    }

    public function test_a_tax_authority_link_goes_to_url(): void
    {
        $this->fakeStatus(['transactionStatus' => 'Approved', 'prroLink' => 'https://cabinet.tax.gov.ua/cashregs/check?id=1', 'prroNumber' => '7']);

        $receipt = Billing::fiscalReceipts($this->payment())[0];

        $this->assertSame('https://cabinet.tax.gov.ua/cashregs/check?id=1', $receipt->url);
        $this->assertNull($receipt->receiptUrl);
    }

    public function test_after_a_refund_the_type_is_unknown_and_the_charges_order_is_asked(): void
    {
        $this->fakeStatus(['transactionStatus' => 'Refunded', 'refundAmount' => 100, 'prroLink' => 'https://receipt.example.test/r/abc', 'prroNumber' => '12345']);
        $charge = $this->payment(['status' => 'paid']);
        $refund = $this->payment(['type' => 'refund', 'status' => 'paid', 'parent_payment_id' => $charge->id]);

        $receipts = Billing::fiscalReceipts($refund);

        $this->assertNull($receipts[0]->type);
        Http::assertSent(fn ($request) => $request['orderReference'] === (string) $charge->id);
    }

    public function test_an_order_not_fiscalized_has_no_receipts(): void
    {
        $this->fakeStatus(['transactionStatus' => 'Approved', 'prroLink' => '', 'prroNumber' => '']);

        $this->assertSame([], Billing::fiscalReceipts($this->payment()));
    }

    public function test_a_transport_error_throws(): void
    {
        Http::fake(['api.wayforpay.com/*' => Http::response('boom', 502)]);

        $this->expectException(RequestException::class);

        Billing::fiscalReceipts($this->payment());
    }

    private function fakeStatus(array $fields): void
    {
        Http::fake(['api.wayforpay.com/api' => Http::response(['merchantAccount' => 'test_merchant', 'amount' => 100, 'currency' => 'UAH', ...$fields])]);
    }

    private function payment(array $attributes = []): Payment
    {
        $user = TestUser::create(['name' => 'Buyer']);

        return Payment::create([
            'status' => 'paid',
            'type' => 'charge',
            'gateway' => 'wayforpay',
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
