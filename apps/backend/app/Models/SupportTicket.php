<?php

declare(strict_types=1);

namespace App\Models;

class SupportTicket extends Model
{
    public function messages(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(TicketMessage::class); }
}
