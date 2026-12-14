<?php

namespace SameOldNick\BackupManager\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;
use SameOldNick\BackupManager\DataTransferObjects\BackupFileMetadata;
use SameOldNick\BackupManager\Enums\BackupStatus;
use SameOldNick\BackupManager\Models\Backup;
use SameOldNick\BackupManager\Models\Collections\BackupCollection;

class BackupsService
{
    protected readonly BackupFileMetadataService $fileMetadata;

    /**
     * Initializes BackupsService instance.
     */
    public function __construct(?BackupFileMetadataService $fileMetadata = null)
    {
        $this->fileMetadata = $fileMetadata ?? app(BackupFileMetadataService::class);
    }

    /**
     * Filters backups based on status and search query.
     *
     * @param  BackupStatus|null  $status  Filter by backup status (e.g. "successful", "failed", "deleted", "file_not_found")
     * @param  string|null  $query  Search query to filter by backup name or description
     * @return BackupCollection Filtered collection of backups
     */
    public function getBackups(?BackupStatus $status = null, ?string $query = null): BackupCollection
    {
        /** @var Builder $backupsQuery */
        $backupsQuery =
            Backup::query()->withTrashed()->with('file', function ($query) {
                $query->withTrashed();
            });

        $this->applyStatusFilter($backupsQuery, $status);
        $this->applySearchFilter($backupsQuery, $query);

        /** @var BackupCollection $backups */
        $backups = new BackupCollection($backupsQuery->latest()->get());

        if ($status === BackupStatus::Failed || $status === BackupStatus::Deleted) {
            return $backups;
        }

        $metadata = $this->fileMetadata->forFiles(
            $backups->map(fn (Backup $backup) => $backup->file)->filter()
        );

        if ($status === null) {
            return $backups;
        }

        return $backups->filter(
            fn (Backup $backup) => $this->matchesStatus($backup, $status, $metadata)
        );
    }

    /**
     * Applies statuses that can be determined from database columns.
     */
    protected function applyStatusFilter(Builder $query, ?BackupStatus $status): void
    {
        if ($status === null) {
            return;
        }

        if ($status === BackupStatus::Deleted) {
            $query->whereNotNull('deleted_at');

            return;
        }

        $query->whereNull('deleted_at');

        if ($status === BackupStatus::Failed) {
            $query->whereNotNull('error_message')->where('error_message', '<>', '');
        } else {
            $query->where(function (Builder $query) {
                $query->whereNull('error_message')->orWhere('error_message', '');
            });
        }
    }

    /**
     * Applies the search query filter.
     */
    protected function applySearchFilter(Builder $query, ?string $search): void
    {
        if (! $search) {
            return;
        }

        $query->where(function (Builder $query) use ($search) {
            $query->where('uuid', 'like', "%{$search}%")
                ->orWhere('error_message', 'like', "%{$search}%")
                ->orWhereHas('file', function (Builder $query) use ($search) {
                    $query->where('path', 'like', "%{$search}%");
                });

            $this->applyStatusSearch($query, strtolower($search));
        });
    }

    /**
     * Applies a status value search to the query.
     */
    protected function applyStatusSearch(Builder $query, string $search): void
    {
        $status = BackupStatus::tryFrom($search);

        match ($status) {
            BackupStatus::Deleted => $query->orWhereNotNull('deleted_at'),
            BackupStatus::Failed => $query->orWhere(
                fn (Builder $query) => $query->whereNull('deleted_at')
                    ->whereNotNull('error_message')
                    ->where('error_message', '<>', '')
            ),
            BackupStatus::Successful => $query->orWhere(
                fn (Builder $query) => $query->whereNull('deleted_at')
                    ->where(fn (Builder $query) => $query->whereNull('error_message')->orWhere('error_message', ''))
            ),
            default => null,
        };
    }

    /**
     * Determines whether a backup matches the requested status.
     *
     * @param  array<string, BackupFileMetadata>  $metadata
     */
    protected function matchesStatus(Backup $backup, BackupStatus $status, array $metadata): bool
    {
        if ($backup->trashed()) {
            return $status === BackupStatus::Deleted;
        }

        if (! empty($backup->error_message)) {
            return $status === BackupStatus::Failed;
        }

        $file = $backup->file;

        if ($file === null) {
            return $status === BackupStatus::FileNotFound;
        }

        $exists = ($metadata[$file->getKey()] ?? $this->fileMetadata->for($file))->exists;

        return match ($status) {
            BackupStatus::Successful => $exists,
            BackupStatus::FileNotFound => ! $exists,
            default => false,
        };
    }

    /**
     * Creates a temporary signed URL for downloading the backup file.
     *
     * @param  Backup  $backup  The backup instance for which to create the download link
     * @param  int  $expiresIn  The number of seconds until the link expires (default: 300 seconds)
     * @param  string|null  $routeName  The name of the route to use for the download link
     * @return string A temporary signed URL for downloading the backup file
     */
    public function createBackupDownloadLink(Backup $backup, int $expiresIn = 300, ?string $routeName = null): string
    {
        $routeName ??= $this->backupFileRouteName();

        return $expiresIn > 0 ? URL::temporarySignedRoute(
            $routeName,
            $expiresIn,
            ['file' => $backup->file]
        ) : URL::signedRoute($routeName, ['file' => $backup->file]);
    }

    /**
     * Gets the route name for the signed backup file download route.
     *
     * The route is registered inside the `routes.all`, `routes.download` and
     * `routes.files` groups, so the name is the concatenation of their `as`
     * prefixes and the route's own `file` name.
     */
    protected function backupFileRouteName(): string
    {
        return implode('', [
            config('backup-manager.routes.all.as', 'backup.'),
            config('backup-manager.routes.download.as', ''),
            config('backup-manager.routes.files.as', ''),
            'file',
        ]);
    }
}
