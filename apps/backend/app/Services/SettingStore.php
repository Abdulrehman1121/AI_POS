<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

final class SettingStore
{
    public function get(string $key, ?int $restaurantId = null, ?int $branchId = null): mixed
    {
        foreach ($this->lookupScopes($restaurantId, $branchId) as $scope) {
            $row = Setting::query()->where('scope', $scope)->where('key', $key)->first();
            if ($row) {
                return $this->unwrap($row);
            }
        }

        return config('restaurant.defaults.'.$key);
    }

    public function put(string $key, mixed $data, ?int $restaurantId, ?int $branchId = null, bool $secret = false): void
    {
        $scope = $this->primaryScope($restaurantId, $branchId);
        Setting::query()->updateOrCreate(
            ['scope' => $scope, 'key' => $key],
            [
                'restaurant_id' => $restaurantId,
                'branch_id' => $branchId,
                'is_secret' => $secret,
                'value' => $secret
                    ? ['cipher' => Crypt::encryptString(is_string($data) ? $data : (string) json_encode($data))]
                    : ['data' => $data],
            ],
        );
    }

    /** @return array<string, mixed> */
    public function many(array $keys, ?int $restaurantId, ?int $branchId = null): array
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->get($key, $restaurantId, $branchId);
        }

        return $out;
    }

    private function unwrap(Setting $row): mixed
    {
        $value = $row->value ?? [];
        if ($row->is_secret) {
            $cipher = is_array($value) ? ($value['cipher'] ?? '') : '';
            if ($cipher === '') {
                return null;
            }
            $plain = Crypt::decryptString($cipher);
            $decoded = json_decode($plain, true);

            return json_last_error() === JSON_ERROR_NONE && ! is_int($decoded) ? $decoded : $plain;
        }

        return is_array($value) && array_key_exists('data', $value) ? $value['data'] : $value;
    }

    /** @return list<string> */
    private function lookupScopes(?int $restaurantId, ?int $branchId): array
    {
        $scopes = [];
        if ($branchId) {
            $scopes[] = 'b'.$branchId;
        }
        if ($restaurantId) {
            $scopes[] = 'r'.$restaurantId;
        }
        $scopes[] = 'platform';

        return $scopes;
    }

    private function primaryScope(?int $restaurantId, ?int $branchId): string
    {
        if ($branchId) {
            return 'b'.$branchId;
        }
        if ($restaurantId) {
            return 'r'.$restaurantId;
        }

        return 'platform';
    }
}
