<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Contracts;

use Fomvasss\Billing\DTO\FiscalReceipt;
use Fomvasss\Billing\Models\Payment;

/**
 * Optional, like ChecksPaymentStatus — a gateway with a fiscal register (PRRO) behind it that hands
 * the receipts back over its API. Fetched on demand, not pushed: the paid webhook doesn't carry
 * them, and a receipt may lag the payment while the register is busy.
 */
interface ProvidesFiscalReceipts
{
    /**
     * Every receipt of the payment's gateway invoice, in the gateway's order. For a refund row —
     * the receipts of the charge it refunds (sales and returns alike): pick by FiscalReceipt::$type.
     * An empty list when the invoice has none (yet).
     *
     * @return list<FiscalReceipt>
     */
    public function fiscalReceipts(Payment $payment): array;
}
