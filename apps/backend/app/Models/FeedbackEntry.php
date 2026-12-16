<?php

declare(strict_types=1);

namespace App\Models;

class FeedbackEntry extends RestaurantModel
{
    protected $table = 'feedback';

    protected $casts = ['anonymous' => 'boolean'];
}
