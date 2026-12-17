<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\InventoryLocation;
use App\Models\KitchenStation;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\SystemRoleSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ProvisionRestaurant extends Command
{
    protected $signature = 'restaurant:provision
        {restaurant : Restaurant name} {owner_email : Owner email}
        {--owner-name=Owner} {--branch=Main branch} {--timezone=Asia/Karachi} {--currency=PKR}
        {--password-file= : Read the initial password from an operator-protected file}';

    protected $description = 'Create a restaurant, its first branch and its owner without demo data';

    public function handle(): int
    {
        $passwordFile = $this->option('password-file');
        if ($passwordFile && (! is_file($passwordFile) || ! is_readable($passwordFile) || filesize($passwordFile) > 1024)) {
            $this->error('The password file must be a readable file no larger than 1 KiB.');

            return self::FAILURE;
        }
        if (! $passwordFile && ! $this->input->isInteractive()) {
            $this->error('Use an interactive prompt or provide --password-file.');

            return self::FAILURE;
        }
        $password = $passwordFile ? rtrim((string) file_get_contents($passwordFile), "\r\n") : $this->secret('Initial owner password');
        $data = [
            'name' => trim((string) $this->argument('restaurant')),
            'email' => Str::lower(trim((string) $this->argument('owner_email'))),
            'owner' => trim((string) $this->option('owner-name')),
            'branch' => trim((string) $this->option('branch')),
            'timezone' => $this->option('timezone'),
            'currency' => Str::upper((string) $this->option('currency')),
            'password' => $password,
        ];
        $data['slug'] = Str::slug($data['name']);
        $validator = Validator::make($data, [
            'name' => 'required|string|max:120',
            'slug' => 'required|string|max:150|unique:restaurants,slug',
            'email' => 'required|email|max:255|unique:users,email',
            'owner' => 'required|string|max:120',
            'branch' => 'required|string|max:120',
            'timezone' => 'required|timezone',
            'currency' => 'required|in:PKR,USD,GBP,EUR,AED,SAR',
            'password' => ['required', 'string', 'min:12', function ($attribute, $value, $fail) {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('The owner password must contain at most 72 bytes and no null bytes.');
                }
            }],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($data) {
            app(SystemRoleSeeder::class)->run();
            $restaurant = Restaurant::query()->create([
                'name' => $data['name'], 'slug' => $data['slug'], 'currency' => $data['currency'],
                'timezone' => $data['timezone'], 'public_id' => Str::uuid(), 'is_demo' => false,
            ]);
            $branch = Branch::query()->create([
                'restaurant_id' => $restaurant->id, 'name' => $data['branch'], 'code' => 'MAIN',
                'public_id' => Str::uuid(), 'accepts_remote_orders' => false,
            ]);
            $scope = ['restaurant_id' => $restaurant->id, 'branch_id' => $branch->id];
            User::query()->create($scope + [
                'name' => $data['owner'], 'email' => $data['email'], 'password' => $data['password'],
                'public_id' => Str::uuid(), 'role_id' => Role::query()->where('slug', 'owner')->firstOrFail()->id,
            ]);
            $floor = Floor::query()->create($scope + ['name' => 'Main floor']);
            DiningTable::query()->create($scope + [
                'floor_id' => $floor->id, 'public_id' => Str::random(48),
                'name' => 'Table 1', 'number' => '1', 'capacity' => 4,
            ]);
            KitchenStation::query()->create($scope + ['name' => 'Main kitchen', 'code' => 'MAIN']);
            InventoryLocation::query()->create($scope + ['name' => 'Kitchen store', 'is_default' => true]);
            CashRegister::query()->create($scope + ['name' => 'Main register']);
        }, 3);

        $this->info('Restaurant and first owner created.');

        return self::SUCCESS;
    }
}
