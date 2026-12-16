<?php

declare(strict_types=1);

namespace App\Support;

final class TenantManager
{
    private ?int $restaurantId = null;

    private ?int $branchId = null;

    public function set(?int $restaurantId, ?int $branchId = null): void
    {
        $this->restaurantId = $restaurantId;
        $this->branchId = $branchId;
    }

    public function clear(): void
    {
        $this->restaurantId = null;
        $this->branchId = null;
    }

    public function restaurantId(): ?int
    {
        return $this->restaurantId;
    }

    public function branchId(): ?int
    {
        return $this->branchId;
    }
}
