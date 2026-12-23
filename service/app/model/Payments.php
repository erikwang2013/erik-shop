<?php
/**
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace app\model;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payments extends BaseModel
{
    protected $table = "shop_payments";

    protected static function boot(): void
    {
        parent::boot();
        // 空交易号统一存 NULL：uk_transaction_no 允许多个 NULL，避免多条待支付单撞唯一键
        static::saving(function (self $model) {
            if ($model->getAttribute('transaction_no') === '') {
                $model->setAttribute('transaction_no', null);
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Orders::class, "order_id");
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(Users::class, "user_id");
    }

    public function platformSettlements(): HasMany
    {
        return $this->hasMany(PlatformSettlements::class, "payment_id");
    }

}
