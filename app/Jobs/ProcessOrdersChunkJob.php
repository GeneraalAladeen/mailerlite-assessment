<?php

namespace App\Jobs;

use App\Mappers\OrderMapper;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SyncProgress;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessOrdersChunkJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Maximum attempts before the job is permanently failed */
    public int $tries = 5;

    /** How long (seconds) to hold the uniqueness lock */
    public int $uniqueFor = 600;

    public function __construct(
        public readonly int $syncProgressId,
        public readonly int $pageNumber,
        public readonly array $pageData,
    ) {}

    /**
     * Unique key scoped to a sync session + page number.
     * Prevents the same page being processed twice concurrently.
     */
    public function uniqueId(): string
    {
        return "sync-{$this->syncProgressId}-page-{$this->pageNumber}";
    }

    /**
     * Exponential backoff in seconds: 10, 30, 60, 120, 300.
     * Laravel uses the attempt number (1-indexed) to index into this array.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60, 120, 300];
    }

    public function handle(OrderMapper $mapper): void
    {
        if (empty($this->pageData)) {
            return;
        }

        ['orders' => $orders, 'items' => $items] = $mapper->mapMany($this->pageData);

        // Bulk upsert orders — created_at is intentionally excluded from the
        // update columns so re-syncing does not overwrite the first-seen timestamp
        Order::upsert(
            $orders,
            uniqueBy: ['order_id'],
            update: ['currency', 'customer_name', 'customer_email', 'customer_city', 'customer_phone', 'ordered_at', 'updated_at'],
        );

        // Bulk upsert order items — unique on (order_id, sku)
        if (! empty($items)) {
            OrderItem::upsert(
                $items,
                uniqueBy: ['order_id', 'sku'],
                update: ['name', 'price', 'quantity', 'updated_at'],
            );
        }

        // Atomically increment the synced count, then check for completion
        $syncProgress = SyncProgress::find($this->syncProgressId);

        if (! $syncProgress) {
            return;
        }

        $syncProgress->incrementSynced(count($this->pageData));

        // Re-fetch to get the latest synced_count after the atomic increment
        $syncProgress->refresh();

        if ($syncProgress->isComplete()) {
            $syncProgress->markCompleted();
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('ProcessOrdersChunkJob permanently failed.', [
            'sync_progress_id' => $this->syncProgressId,
            'page_number'      => $this->pageNumber,
            'error'            => $e->getMessage(),
        ]);

        $syncProgress = SyncProgress::find($this->syncProgressId);
        $syncProgress?->markFailed("Page {$this->pageNumber} failed: {$e->getMessage()}");
    }
}
