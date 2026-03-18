<?php

namespace App\Console\Commands;

use App\Jobs\SyncOrdersJob;
use Illuminate\Console\Command;

class SyncOrdersCommand extends Command
{
    protected $signature = 'orders:sync';

    protected $description = 'Dispatch the order sync job to process all orders from the external API';

    public function handle(): int
    {
        SyncOrdersJob::dispatch();

        $this->info('Order sync job dispatched successfully.');

        return self::SUCCESS;
    }
}
