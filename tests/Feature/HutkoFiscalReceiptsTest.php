<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Tests\Feature;

use Fomvasss\Billing\DTO\FiscalReceipt;
use Fomvasss\Billing\Exceptions\BillingException;
use Fomvasss\Billing\Facades\Billing;
use Fomvasss\Billing\Models\Payment;
use Fomvasss\Billing\Tests\Fixtures\TestUser;
use Fomvasss\Billing\Tests\TestCase;
use Illuminate\Support\Facades\Http;

/**
 * get_kkt_logs + kkt/ereceipt/check (docs.hutko.org/uk/docs/page/50). Responses shaped on the
 * docs' examples; live only the test merchant's 1065 "Invalid transaction" was seen.
 */
class HutkoFiscalReceiptsTest extends TestCase
{
    private const PDF = 'https://merchportal-ereceipt.s3.amazonaws.com/r.pdf?AWSAccessKeyId=AK&Signature=S&Expires=1950000000';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('billing.gateways.hutko.merchant_id', '1700002');
        $app['config']->set('billing.gateways.hutko.secret_key', 'secret_test');
    }

    public function test_sale_and_return_receipts_with_their_pdfs(): void
    {
        Http::fake([
            'pay.hutko.org/api/get_kkt_logs' => Http::response(['response' => [
                '1499968937' => ['type' => 'purchase', 'request' => ['CHECKHEAD' => ['ORDERNUM' => 4765]], 'response' => ['UID' => 'U1', 'ORDERNUM' => '4765', 'ERRORCODE' => 0, 'ORDERTAXNUM' => '123456789']],
                '1499968999' => ['type' => 'reverse', 'response' => ['UID' => 'U2', 'ORDERNUM' => '4766', 'ERRORCODE' => 0, 'ORDERTAXNUM' => '123456790']],
                'response_status' => 'success',
            ]]),
            'pay.hutko.org/kkt/ereceipt/check' => Http::response(['check_url' => self::PDF]),
        ]);
        $payment = $this->payment();

        $receipts = Billing::fiscalReceipts($payment);

        $this->assertCount(2, $receipts);
        $this->assertSame('1499968937', $receipts[0]->id);
        $this->assertSame(FiscalReceipt::TYPE_SALE, $receipts[0]->type);
        $this->assertTrue($receipts[0]->done);
        $this->assertSame('123456789', $receipts[0]->number);
        $this->assertSame(self::PDF, $receipts[0]->pdfUrl);
        $this->assertSame(1950000000, $receipts[0]->expiresAt?->getTimestamp());
        $this->assertNull($receipts[0]->url);
        $this->assertSame(FiscalReceipt::TYPE_RETURN, $receipts[1]->type);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'get_kkt_logs')
            && $request['request']['order_id'] === (string) $payment->id
            && $request['request']['signature'] === sha1('secret_test|1700002|' . $payment->id));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), 'ereceipt/check')
            && $request['request']['transaction_id'] === '1499968999'
            && $request['request']['receipt_type'] === 'receipt');
    }

    public function test_a_receipt_the_register_rejected_is_not_done_and_no_pdf_is_asked(): void
    {
        Http::fake(['pay.hutko.org/api/get_kkt_logs' => Http::response(['response' => [
            '1' => ['type' => 'capture', 'response' => ['ERRORCODE' => 5, 'ORDERTAXNUM' => '']],
            'response_status' => 'success',
        ]])]);

        $receipt = Billing::fiscalReceipts($this->payment())[0];

        $this->assertFalse($receipt->done);
        $this->assertSame(FiscalReceipt::TYPE_SALE, $receipt->type);
        $this->assertNull($receipt->pdfUrl);
        Http::assertSentCount(1);
    }

    public function test_an_unknown_type_and_a_missing_pdf_stay_null(): void
    {
        Http::fake([
            'pay.hutko.org/api/get_kkt_logs' => Http::response(['response' => [
                '1' => ['type' => 'something_new', 'response' => ['ERRORCODE' => 0, 'ORDERTAXNUM' => '9']],
                'response_status' => 'success',
            ]]),
            'pay.hutko.org/kkt/ereceipt/check' => Http::response(['error_code' => 1007, 'error_message' => 'Parameter is incorrect']),
        ]);

        $receipt = Billing::fiscalReceipts($this->payment())[0];

        $this->assertNull($receipt->type);
        $this->assertNull($receipt->pdfUrl);
        $this->assertNull($receipt->expiresAt);
    }

    public function test_an_order_without_fiscalization_has_no_receipts(): void
    {
        Http::fake(['pay.hutko.org/*' => Http::response(['response' => ['error_code' => 1065, 'error_message' => 'Invalid transaction', 'response_status' => 'failure']])]);

        $this->assertSame([], Billing::fiscalReceipts($this->payment()));
    }

    public function test_another_error_throws(): void
    {
        Http::fake(['pay.hutko.org/*' => Http::response(['response' => ['error_code' => 1014, 'error_message' => 'Invalid signature', 'response_status' => 'failure']])]);

        $this->expectException(BillingException::class);

        Billing::fiscalReceipts($this->payment());
    }

    public function test_a_refund_asks_for_its_charges_order(): void
    {
        Http::fake(['pay.hutko.org/*' => Http::response(['response' => ['error_code' => 1065, 'response_status' => 'failure']])]);
        $charge = $this->payment();
        $refund = $this->payment(['type' => 'refund', 'parent_payment_id' => $charge->id]);

        Billing::fiscalReceipts($refund);

        Http::assertSent(fn ($request) => $request['request']['order_id'] === (string) $charge->id);
    }

    private function payment(array $attributes = []): Payment
    {
        $user = TestUser::create(['name' => 'Buyer']);

        return Payment::create([
            'status' => 'paid',
            'type' => 'charge',
            'gateway' => 'hutko',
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
