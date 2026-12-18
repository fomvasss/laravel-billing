<?php

declare(strict_types=1);

namespace Fomvasss\Billing\Models;

use Fomvasss\Billing\Concerns\DerivesTenantId;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;

class PaymentMethod extends Model
{
    use DerivesTenantId;
    use HasUuids;

    protected $table = 'billing_payment_methods';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'is_default' => 'boolean',
        ];
    }

    public function billable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Makes this card the one renewals charge — for this billable and gateway only, the scope
     * is_default has everywhere (defaultPaymentMethodFor()). One transaction: demote-then-promote
     * is two statements, and two concurrent calls interleaved outside one leave either two
     * defaults or none.
     */
    public function makeDefault(): static
    {
        DB::transaction(function () {
            static::query()
                ->where('billable_type', $this->billable_type)
                ->where('billable_id', $this->billable_id)
                ->where('gateway', $this->gateway)
                ->whereKeyNot($this->getKey())
                ->update(['is_default' => false]);

            $this->forceFill(['is_default' => true])->save();
        });

        return $this;
    }

    /**
     * The billable's chargeable cards for a gateway in the order off-session charges try them:
     * the default first, then the newest. Expired cards are left out — charging one is a decline
     * the bank hasn't been asked about yet.
     *
     * @return Collection<int, static>
     */
    public static function inChargeOrder(string $billableType, string $billableId, string $gateway): Collection
    {
        return static::query()
            ->where('billable_type', $billableType)
            ->where('billable_id', $billableId)
            ->where('gateway', $gateway)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('is_default')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
