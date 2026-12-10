<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Resources\Json\JsonResource;

class AdminUserResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'is_active' => $this->is_active,
            'is_blocked' => $this->is_blocked,
            'email_verified' => !is_null($this->email_verified_at),
            'last_login_at' => $this->last_login_at,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'notes' => $this->notes,
            'profile_picture' => $this->profile_picture,
            'phone' => $this->phone,
            'addresses' => $this->addresses,
            'orders_count' => $this->orders_count ?? $this->orders()->count(),
            'total_spent' => array_key_exists('total_spent_sum', $this->resource->getAttributes())
                ? (float) ($this->total_spent_sum ?? 0)
                : $this->total_spent,
            'last_order_at' => array_key_exists('last_order_at_max', $this->resource->getAttributes())
                ? $this->last_order_at_max
                : $this->last_order_at,
        ];
    }
}
