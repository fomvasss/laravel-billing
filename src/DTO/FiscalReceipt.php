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
        /** self::TYPE_SALE or self::TYPE_RETURN */
        public string $type,
        /** Registered with the tax authority — only then $url opens a real receipt. */
        public bool $done,
        /** The receipt on the tax authority's site, safe to hand to the customer. */
        public ?string $url = null,
        /** The register the receipt came from (Monobank: `checkbox`, `monopay`, ...). */
        public ?string $source = null,
        /** The gateway's entry as is, minus bulky fields (Monobank's base64 PDF). */
        public array $raw = [],
    ) {}
}
