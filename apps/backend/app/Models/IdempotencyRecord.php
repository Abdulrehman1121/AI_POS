<?php

declare(strict_types=1);

namespace App\Models;

class IdempotencyRecord extends RestaurantModel
{
    protected $casts = ['response' => 'array'];
}
