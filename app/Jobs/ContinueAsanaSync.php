<?php

namespace App\Jobs;

use App\Models\AsanaSync;
use App\Services\AsanaClient;
use App\Services\AsanaImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Moves an Asana sync on for a short while, then queues itself again. Short steps keep every job well
 * inside the queue's time limits, and each step saves its place so a failed run can be resumed.
 */
class ContinueAsanaSync implements ShouldQueue
{
    use Queueable;

    /** Seconds of work per step. */
    public const STEP_SECONDS = 40;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $syncId) {}

    public function handle(): void
    {
        $sync = AsanaSync::query()->find($this->syncId);

        if (! $sync?->isActive()) {
            return;
        }

        // Another step is still working on this sync: that one queues the next.
        $lock = $sync->lock($this->timeout);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($sync->status === 'cancelling') {
                $sync->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();

                return;
            }

            $finished = (new AsanaImporter(AsanaClient::fromConfig()))->advance($sync, self::STEP_SECONDS);

            if (! $finished && $sync->fresh()->status === 'running') {
                self::dispatch($sync->id);
            }
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        AsanaSync::query()->whereKey($this->syncId)->whereIn('status', AsanaSync::UNFINISHED)->update([
            'status' => 'failed',
            'error' => $exception ? mb_substr($exception->getMessage(), 0, 1000) : 'The import stopped unexpectedly.',
            'finished_at' => now(),
        ]);
    }
}
