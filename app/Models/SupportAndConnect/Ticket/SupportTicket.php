<?php

namespace App\Models\SupportAndConnect\Ticket;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SupportTicket extends Model
{
    use HasFactory, HasPrivateAttachment;

    protected $fillable = [
        'user_id',
        'subject',
        'message',
        'status',
        'priority', // Add this line
        'attachment', // Add this line
    ];



    protected $with = [
        'user',
        'replies',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replies()
    {
        return $this->hasMany(SupportTicketReply::class);
    }

    /** The ticket as the customer may see it: staff appear only as "Support team". */
    public function forCustomer(): self
    {
        foreach ($this->replies as $reply) {
            $reply->hideStaff();
        }

        return $this;
    }
}
