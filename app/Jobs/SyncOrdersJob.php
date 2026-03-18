<?php

namespace App\Jobs;

use App\Models\SyncProgress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncOrdersJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const PAGE_SIZE = 10;

    public int $tries   = 3;
    public int $backoff = 60;

    public function handle(): void
    {
        $baseUrl  = config('services.orders_api.base_url');
        $allPages = [];
        $page     = 1;

        // Paginate until the API returns an empty page
        while (true) {
            $response = Http::timeout(30)
                ->get($baseUrl, [
                    'page'  => $page,
                    'limit' => self::PAGE_SIZE,
                ])
                ->throw();

            $pageData = $response->json();

            if (empty($pageData)) {
                break;
            }

            $allPages[] = $pageData;
            $page++;
        }

        if (empty($allPages)) {
            Log::info('SyncOrdersJob: no orders found, nothing to sync.');

            return;
        }

        $totalPages   = count($allPages);
        $totalRecords = array_sum(array_map('count', $allPages));

        $syncProgress = SyncProgress::create([
            'status'        => 'running',
            'total_records' => $totalRecords,
            'total_pages'   => $totalPages,
            'started_at'    => now(),
        ]);

        foreach ($allPages as $index => $pageData) {
            ProcessOrdersChunkJob::dispatch(
                $syncProgress->id,
                $index + 1,
                $pageData,
            );
        }

        Log::info('SyncOrdersJob: dispatched chunk jobs.', [
            'sync_progress_id' => $syncProgress->id,
            'total_pages'      => $totalPages,
            'total_records'    => $totalRecords,
        ]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SyncOrdersJob permanently failed.', [
            'error' => $e->getMessage(),
        ]);
    }
}
