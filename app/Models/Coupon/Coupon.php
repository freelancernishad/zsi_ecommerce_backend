<?php

namespace App\Models\Coupon;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'type', 'value', 'valid_from', 'valid_until', 'is_active', 'usage_limit', 'per_user_limit', 'min_amount', 'max_amount'
    ];

    protected $casts = [
        'valid_from' => 'datetime',
        'valid_until' => 'datetime',
        'is_active' => 'boolean',
        'value' => 'decimal:2',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'per_user_limit' => 'integer',
    ];

    // Relationship with coupon associations (many-to-many)
    public function associations()
    {
        return $this->hasMany(CouponAssociation::class);
    }

    /**
     * Get all the usages of this coupon.
     */
    public function usages()
    {
        return $this->hasMany(CouponUsage::class);
    }

    /**
     * Check if the coupon is valid.
     */
    /** Codes that must never redeem again, even if a legacy row is active. */
    public const BLOCKED_CODES = ['MAX95', 'TEST94', 'SIHABTEST'];

    public function isValid()
    {
        if (!$this->is_active) {
            return false;
        }
        if (in_array(self::normalizeCode($this->code), self::BLOCKED_CODES, true)) {
            return false;
        }
        if ($this->type === 'percentage' && (float) $this->value > 90.0) {
            return false;
        }

        $now = now();

        if ($this->valid_from && $this->valid_from->gt($now)) {
            return false;
        }

        if ($this->valid_until && $this->valid_until->lt($now)) {
            return false;
        }

        return true;
    }

    /**
     * Check if coupon usage limit is exceeded.
     */
    /** Usages that actually consume the coupon: paid/COD/processing orders, plus legacy rows with no order. Unpaid, cancelled, refunded and failed orders never consume it. */
    public function countableUsages()
    {
        return $this->usages()->where(function ($q) {
            $q->whereNull('order_id')
              ->orWhereHas('order', function ($oq) {
                  $oq->whereNotIn('status', ['cancelled', 'canceled', 'refunded', 'failed', 'returned'])
                     ->where(function ($pq) {
                         $pq->whereIn('payment_status', ['paid', 'partially_refunded', 'cod', 'cash_on_delivery', 'completed'])
                            ->orWhereIn('status', ['processing', 'shipped', 'delivered', 'completed', 'confirmed'])
                            // COD orders are confirmed at checkout even though
                            // payment_status stays 'pending' until delivery;
                            // without this, usage/per-user limits could be
                            // bypassed by spamming COD orders (C4/R3).
                            ->orWhereRaw("LOWER(COALESCE(payment_method, '')) IN ('cod', 'cash_on_delivery', 'cash')");
                     });
              });
        });
    }

    public function hasUsageLimit()
    {
        return $this->usage_limit && $this->countableUsages()->count() >= $this->usage_limit;
    }

    /**
     * Whether this user has already used the coupon per_user_limit times.
     * Null limit = unlimited per user (previous behaviour).
     * Callers must reject guests separately when a limit is set.
     */
    public function hasPerUserLimitReached(?int $userId): bool
    {
        if (!$this->per_user_limit || !$userId) {
            return false;
        }
        return $this->countableUsages()->where('user_id', $userId)->count() >= (int) $this->per_user_limit;
    }

    /** Canonical coupon code form: trimmed + uppercase, everywhere. */
    public static function normalizeCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }

    /** Find by code regardless of the case the customer typed or legacy rows. */
    public static function findByCode(?string $code): ?self
    {
        $normalized = self::normalizeCode($code);
        if ($normalized === '') {
            return null;
        }
        return self::whereRaw('UPPER(TRIM(code)) = ?', [$normalized])->first();
    }

    /** Always store codes in canonical form. */
    protected function code(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => ['code' => self::normalizeCode((string) $value)],
        );
    }

    /**
     * Get the discount amount based on the coupon type.
     * Defense in depth: never negative, never above the amount,
     * even if legacy/DB-edited rows carry negative value or max_amount.
     */
    public function getDiscountAmount($amount)
    {
        $amount = max(0.0, (float) $amount);
        $value = max(0.0, (float) $this->value);

        if ($this->type == 'percentage') {
            $discount = (min($value, 90.0) / 100) * $amount;
        } else {
            $discount = $value; // Fixed discount value
        }

        // Apply max_amount as a cap for the discount (common for percentage coupons)
        $maxAmount = (float) ($this->max_amount ?? 0);
        if ($maxAmount > 0 && $discount > $maxAmount) {
            $discount = $maxAmount;
        }

        return max(0.0, min($discount, $amount));
    }
}
