<?php

namespace App\Models\SupportAndConnect\Ticket;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SupportTicketReply extends Model
{
    use HasFactory, HasPrivateAttachment;

    protected $fillable = [
        'support_ticket_id',
        'admin_id',
        'user_id',
        'reply',
        'reply_id',
        'attachment', // Add this line
    ];

    protected $with = [
        'admin',
        'user',
    ];


    // The parent reply relationship
    public function parent()
    {
        return $this->belongsTo(SupportTicketReply::class, 'reply_id');
    }

    // The children replies (nested replies)
    public function children()
    {
        return $this->hasMany(SupportTicketReply::class, 'reply_id');
    }

    public function supportTicket()
    {
        return $this->belongsTo(SupportTicket::class);
    }

    public function admin()
    {
        return $this->belongsTo(Admin::class); // Assuming you have an Admin model
    }
    // Relationship with the User
    public function user()
    {
        return $this->belongsTo(User::class); // Assuming you have a User model
    }


    /** Customers must not see the account details of the staff member who answered. */
    public function hideStaff(): self
    {
        return $this->setRelation('admin', $this->admin_id ? (new Admin)->forceFill(['name' => 'Support team']) : null);
    }
}
