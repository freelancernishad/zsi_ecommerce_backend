<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number', 'order_type', 'pos_receipt_number', 'pos_cashier_id', 'user_id', 'original_subtotal', 'subtotal', 'discount', 
        'coupon_code', 'coupon_type', 'coupon_value',
        'shipping_cost', 'payment_fee', 'tax', 'tax_rate', 'tax_details', 'total', 'tendered_amount', 'change_amount', 'status', 
        'payment_method', 'payment_method_name', 'payment_gateway', 'transaction_id', 'payment_details',
        'shipping_method', 'shipping_address_id',
        'shipping_first_name', 'shipping_last_name', 'shipping_email', 
        'shipping_phone', 'shipping_country', 'shipping_street_address', 
        'shipping_city', 'shipping_state', 'shipping_zip_code',
        'payment_status', 'fulfillment_status', 'delivery_status',
        'courier_name', 'tracking_number', 'tracking_url', 'shipped_at',
        'cj_order_id', 'cj_order_status', 'cj_tracking_number',
        'alibaba_order_id', 'alibaba_order_status', 'alibaba_tracking_number',
        'notes', 'stock_deducted', 'restocked_at',
        'idempotency_key', 'idempotency_payload_hash', 'supplier_order_status', 'supplier_order_ref', 'shipped_email_sent_at'
    ];

    protected $casts = [
        'tax_details' => 'array',
        'payment_details' => 'array',
        'tax_rate' => 'float',
        'tax' => 'float',
        'payment_fee' => 'float',
        'stock_deducted' => 'boolean',
        'restocked_at' => 'datetime',
        'shipped_email_sent_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistories()
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('created_at', 'desc');
    }

    public function shippingAddress()
    {
        return $this->belongsTo(Address::class, 'shipping_address_id');
    }

    /**
     * Resolve the customer's IANA timezone from stored metadata or shipping country/state.
     */
    public function resolveCustomerTimezone(): string
    {
        $details = is_array($this->payment_details) ? $this->payment_details : [];
        $storedTz = $details['customer_timezone'] ?? null;
        if (is_string($storedTz) && $storedTz !== '' && in_array($storedTz, \DateTimeZone::listIdentifiers(), true)) {
            return $storedTz;
        }

        $country = strtoupper(trim((string) $this->shipping_country));
        $state = strtoupper(trim((string) $this->shipping_state));

        $countryAliases = [
            'UNITED STATES' => 'US', 'USA' => 'US', 'U.S.' => 'US', 'U.S.A.' => 'US',
            'UNITED KINGDOM' => 'GB', 'UK' => 'GB', 'GREAT BRITAIN' => 'GB',
            'BANGLADESH' => 'BD', 'CANADA' => 'CA', 'AUSTRALIA' => 'AU',
            'INDIA' => 'IN', 'UNITED ARAB EMIRATES' => 'AE', 'UAE' => 'AE',
            'SINGAPORE' => 'SG', 'GERMANY' => 'DE', 'FRANCE' => 'FR',
            'JAPAN' => 'JP', 'SAUDI ARABIA' => 'SA', 'MALAYSIA' => 'MY',
        ];
        $iso = $countryAliases[$country] ?? (strlen($country) === 2 ? $country : '');

        if ($iso === 'US') {
            $usStateTz = [
                'HI' => 'Pacific/Honolulu', 'HAWAII' => 'Pacific/Honolulu',
                'AK' => 'America/Anchorage', 'ALASKA' => 'America/Anchorage',
                'CA' => 'America/Los_Angeles', 'CALIFORNIA' => 'America/Los_Angeles',
                'WA' => 'America/Los_Angeles', 'WASHINGTON' => 'America/Los_Angeles',
                'OR' => 'America/Los_Angeles', 'OREGON' => 'America/Los_Angeles',
                'NV' => 'America/Los_Angeles', 'NEVADA' => 'America/Los_Angeles',
                'AZ' => 'America/Phoenix', 'ARIZONA' => 'America/Phoenix',
                'CO' => 'America/Denver', 'COLORADO' => 'America/Denver',
                'UT' => 'America/Denver', 'UTAH' => 'America/Denver',
                'NM' => 'America/Denver', 'NEW MEXICO' => 'America/Denver',
                'MT' => 'America/Denver', 'MONTANA' => 'America/Denver',
                'WY' => 'America/Denver', 'WYOMING' => 'America/Denver',
                'ID' => 'America/Boise', 'IDAHO' => 'America/Boise',
                'TX' => 'America/Chicago', 'TEXAS' => 'America/Chicago',
                'IL' => 'America/Chicago', 'ILLINOIS' => 'America/Chicago',
                'MN' => 'America/Chicago', 'MINNESOTA' => 'America/Chicago',
                'WI' => 'America/Chicago', 'WISCONSIN' => 'America/Chicago',
                'MO' => 'America/Chicago', 'MISSOURI' => 'America/Chicago',
                'LA' => 'America/Chicago', 'LOUISIANA' => 'America/Chicago',
                'TN' => 'America/Chicago', 'TENNESSEE' => 'America/Chicago',
                'AL' => 'America/Chicago', 'ALABAMA' => 'America/Chicago',
                'OK' => 'America/Chicago', 'OKLAHOMA' => 'America/Chicago',
                'KS' => 'America/Chicago', 'KANSAS' => 'America/Chicago',
                'IA' => 'America/Chicago', 'IOWA' => 'America/Chicago',
                'AR' => 'America/Chicago', 'ARKANSAS' => 'America/Chicago',
                'MS' => 'America/Chicago', 'MISSISSIPPI' => 'America/Chicago',
                'NE' => 'America/Chicago', 'NEBRASKA' => 'America/Chicago',
                'SD' => 'America/Chicago', 'SOUTH DAKOTA' => 'America/Chicago',
                'ND' => 'America/Chicago', 'NORTH DAKOTA' => 'America/Chicago',
            ];
            return $usStateTz[$state] ?? 'America/New_York';
        }

        if ($iso === 'CA') {
            $caStateTz = [
                'BC' => 'America/Vancouver', 'BRITISH COLUMBIA' => 'America/Vancouver',
                'AB' => 'America/Edmonton', 'ALBERTA' => 'America/Edmonton',
                'SK' => 'America/Regina', 'SASKATCHEWAN' => 'America/Regina',
                'MB' => 'America/Winnipeg', 'MANITOBA' => 'America/Winnipeg',
                'NS' => 'America/Halifax', 'NOVA SCOTIA' => 'America/Halifax',
                'NB' => 'America/Moncton', 'NEW BRUNSWICK' => 'America/Moncton',
                'NL' => 'America/St_Johns', 'NEWFOUNDLAND AND LABRADOR' => 'America/St_Johns',
            ];
            return $caStateTz[$state] ?? 'America/Toronto';
        }

        if ($iso === 'AU') {
            $auStateTz = [
                'WA' => 'Australia/Perth', 'WESTERN AUSTRALIA' => 'Australia/Perth',
                'SA' => 'Australia/Adelaide', 'SOUTH AUSTRALIA' => 'Australia/Adelaide',
                'QLD' => 'Australia/Brisbane', 'QUEENSLAND' => 'Australia/Brisbane',
                'NT' => 'Australia/Darwin', 'NORTHERN TERRITORY' => 'Australia/Darwin',
            ];
            return $auStateTz[$state] ?? 'Australia/Sydney';
        }

        if ($iso !== '') {
            $tzList = @\DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $iso);
            if (!empty($tzList) && isset($tzList[0])) {
                return $tzList[0];
            }
        }

        return (string) config('app.timezone', 'UTC');
    }

    /**
     * Format the order's created_at timestamp in the customer's local timezone.
     */
    public function formatLocalCreatedAt(string $format = 'M j, Y g:i A T'): string
    {
        $tz = $this->resolveCustomerTimezone();
        $dt = $this->created_at ? $this->created_at->copy()->setTimezone($tz) : now($tz);
        return $dt->format($format);
    }
}
