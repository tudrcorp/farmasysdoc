<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un cobro (abono o total) de una cuenta por cobrar, con su comprobante. Inmutable: se registra con
 * {@see \App\Services\Finance\AccountsReceivableCollectionRegistrar}.
 */
class AccountsReceivableCollection extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'accounts_receivable_id',
        'collected_at',
        'payment_method',
        'payment_reference',
        'currency',
        'amount_usd',
        'amount_ves',
        'bcv_rate',
        'remaining_after_usd',
        'proof_path',
        'notes',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'collected_at' => 'date',
            'amount_usd' => 'decimal:2',
            'amount_ves' => 'decimal:2',
            'bcv_rate' => 'decimal:6',
            'remaining_after_usd' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<AccountsReceivable, $this>
     */
    public function accountsReceivable(): BelongsTo
    {
        return $this->belongsTo(AccountsReceivable::class);
    }
}
