<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SyncProgress extends Model
{
    protected $table = 'sync_progress';

    protected $fillable = [
        'status',
        'total_records',
        'synced_count',
        'total_pages',
        'error_message',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at'   => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function incrementSynced(int $count): void
    {
        $this->increment('synced_count', $count);
    }

    public function markCompleted(): void
    {
        // whereStatus guard prevents double-completion from concurrent chunk jobs
        SyncProgress::where('id', $this->id)
            ->where('status', 'running')
            ->update(['status' => 'completed', 'completed_at' => now()]);
    }

    public function markFailed(string $message): void
    {
        $this->update(['status' => 'failed', 'error_message' => $message]);
    }

    public function isComplete(): bool
    {
        return $this->total_records > 0 && $this->synced_count >= $this->total_records;
    }
}
