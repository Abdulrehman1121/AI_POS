<?php

declare(strict_types=1);

namespace App\Models;

class GoodsReceipt extends RestaurantModel
{
    protected $hidden = ['request_key', 'request_hash'];
}
