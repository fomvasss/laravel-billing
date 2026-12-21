<?php

declare(strict_types=1);

namespace Fomvasss\Billing\DTO;

/** A fiscal receipt a ProvidesFiscalReceipts gateway returned for a payment. */
final readonly class FiscalReceipt
{
    public const TYPE_SALE = 'sale';
    public const TYPE_RETURN = 'return';

    public function __construct(
        public string $id,
        /** self::TYPE_SALE, self::TYPE_RETURN, or null when the gateway doesn't tell (WayForPay after a refund). */
        public ?string $type,
        /** Registered with the tax authority — only then $url opens a real receipt. */
        public bool $done,
        /** The receipt on the tax authority's site, safe to hand to the customer. Opens seconds after the payment, not at once. */
        public ?string $url = null,
        /** The register the receipt came from (Monobank: `checkbox`, `monopay`, ...). */
        public ?string $source = null,
        /** The gateway's entry as is, minus bulky fields (Monobank's base64 PDF). */
        public array $raw = [],
        /** Fiscal number the register assigned (WayForPay `prroNumber`, Hutko `ORDERTAXNUM`). */
        public ?string $number = null,
        /** The receipt on the register provider's own page (Checkbox), open right away — unlike $url. */
        public ?string $receiptUrl = null,
        /** The receipt as a PDF. */
        public ?string $pdfUrl = null,
        /** When $pdfUrl stops working (Hutko's presigned S3); null — it doesn't. Keep the id, not the link, and ask again. */
        public ?\DateTimeImmutable $expiresAt = null,
    ) {}
}
