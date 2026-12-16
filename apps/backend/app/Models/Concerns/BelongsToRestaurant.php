<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\DomainException;
use App\Support\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToRestaurant
{
    protected static function bootBelongsToRestaurant(): void
    {
        static::addGlobalScope('restaurant', function (Builder $builder): void {
            $id = app(TenantManager::class)->restaurantId();
            if ($id !== null) {
                $builder->where($builder->getModel()->getTable().'.restaurant_id', $id);
            }
        });

        static::creating(function (Model $model): void {
            $id = app(TenantManager::class)->restaurantId();
            if ($id === null) {
                return;
            }

            if (! empty($model->restaurant_id) && (int) $model->restaurant_id !== $id) {
                throw new DomainException('Cross-tenant write blocked.', 403);
            }

            $model->restaurant_id ??= $id;
        });
    }
}
