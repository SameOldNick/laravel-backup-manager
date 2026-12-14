<?php

namespace SameOldNick\BackupManager\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use SameOldNick\BackupManager\Services\BackupFileMetadataService;

/**
 * Refreshes the cached directory listing for a backup destination.
 */
class RefreshBackupFileListing implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly string $disk,
        public readonly string $directory,
    ) {
        $this->timeout = (int) config('backup-manager.file_metadata.job_timeout', 15);
    }

    /**
     * Execute the job.
     */
    public function handle(BackupFileMetadataService $metadata): void
    {
        $metadata->refresh($this->disk, $this->directory);
    }
}
