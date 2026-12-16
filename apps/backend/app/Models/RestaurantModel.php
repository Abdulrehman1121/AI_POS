<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToRestaurant;
use Illuminate\Database\Eloquent\Model;

abstract class RestaurantModel extends Model
{
    use BelongsToRestaurant;

    protected $guarded = ['id'];
}
