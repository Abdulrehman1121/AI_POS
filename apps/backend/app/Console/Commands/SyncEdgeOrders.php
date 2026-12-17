<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Restaurant;
use App\Services\EdgeOrderArchive;
use App\Support\DomainException;
use Illuminate\Console\Command;

class SyncEdgeOrders extends Command
{
    protected $signature = 'edge-sync:send {restaurant : Restaurant slug on this edge}';

    protected $description = 'Send a batch of order summaries to the configured HTTPS archive';

    public function handle(EdgeOrderArchive $archive): int
    {
        $restaurant = Restaurant::query()->where('slug', $this->argument('restaurant'))->first();
        if (! $restaurant) {
            $this->error('The restaurant slug was not found.');

            return self::FAILURE;
        }
        try {
            $count = $archive->send($restaurant);
        } catch (DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $this->info('Archived '.$count.' queued order summaries.');

        return self::SUCCESS;
    }
}
