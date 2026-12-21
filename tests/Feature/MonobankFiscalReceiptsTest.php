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

class MonobankFiscalReceiptsTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('billing.gateways.monobank.token', 'test-token');
    }

    public function test_receipts_of_the_invoice_are_mapped_without_the_pdf(): void
    {
        Http::fake(['api.monobank.ua/api/merchant/invoice/fiscal-checks*' => Http::response(['checks' => [
            ['id' => 'chk_1', 'type' => 'sale', 'status' => 'done', 'taxUrl' => 'https://cabinet.tax.gov.ua/cashregs/check?id=1', 'file' => 'JVBERi0x', 'fiscalizationSource' => 'checkbox'],
            ['id' => 'chk_2', 'type' => 'return', 'status' => 'process', 'file' => 'JVBERi0x'],
        ]])]);

        $receipts = Billing::fiscalReceipts($this->payment(['external_id' => 'inv_1']));

        $this->assertCount(2, $receipts);
        $this->assertSame(FiscalReceipt::TYPE_SALE, $receipts[0]->type);
        $this->assertTrue($receipts[0]->done);
        $this->assertSame('https://cabinet.tax.gov.ua/cashregs/check?id=1', $receipts[0]->url);
        $this->assertSame('checkbox', $receipts[0]->source);
        $this->assertSame('https://check.checkbox.ua/chk_1', $receipts[0]->receiptUrl);
        $this->assertSame('https://check.checkbox.ua/api/v1/receipts/chk_1/pdf', $receipts[0]->pdfUrl);
        $this->assertArrayNotHasKey('file', $receipts[0]->raw);
        $this->assertSame(FiscalReceipt::TYPE_RETURN, $receipts[1]->type);
        $this->assertFalse($receipts[1]->done);
        $this->assertNull($receipts[1]->url);
        $this->assertNull($receipts[1]->receiptUrl, 'not from Checkbox — no Checkbox links');
        $this->assertNull($receipts[1]->pdfUrl);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'invoiceId=inv_1') && $request->header('X-Token') === ['test-token']);
    }

    public function test_a_refund_asks_for_the_invoice_of_its_charge(): void
    {
        Http::fake(['api.monobank.ua/*' => Http::response(['checks' => []])]);

        $charge = $this->payment(['external_id' => 'inv_7', 'status' => 'paid']);
        $refund = $this->payment(['type' => 'refund', 'status' => 'paid', 'parent_payment_id' => $charge->id]);

        $this->assertSame([], Billing::fiscalReceipts($refund));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'invoiceId=inv_7'));
    }

    public function test_no_gateway_invoice_means_no_request(): void
    {
        Http::fake();

        $this->assertSame([], Billing::fiscalReceipts($this->payment()));
        Http::assertNothingSent();
    }

    public function test_a_gateway_without_the_contract_returns_nothing(): void
    {
        Http::fake();

        $this->assertFalse(Billing::providesFiscalReceipts('fake'));
        $this->assertFalse(Billing::providesFiscalReceipts(null));
        $this->assertTrue(Billing::providesFiscalReceipts('monobank'));
        $this->assertSame([], Billing::fiscalReceipts($this->payment(['gateway' => 'fake', 'external_id' => 'x'])));
        Http::assertNothingSent();
    }

    public function test_a_transport_error_throws_for_the_caller_to_retry(): void
    {
        Http::fake(['api.monobank.ua/*' => Http::response(['errText' => 'boom'], 500)]);

        $this->expectException(RequestException::class);

        Billing::fiscalReceipts($this->payment(['external_id' => 'inv_1']));
    }

    private function payment(array $attributes = []): Payment
    {
        $user = TestUser::create(['name' => 'Buyer']);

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
            ...$attributes,
        ]);
    }
}
