<?php

declare(strict_types=1);

namespace App\Models;

class PrinterDevice extends RestaurantModel
{
    protected $table = 'printers';

    protected $casts = ['is_active' => 'boolean'];
}
