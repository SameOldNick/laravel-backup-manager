<?php

namespace SameOldNick\BackupManager\Testing\Responders;

use SameOldNick\BackupManager\Contracts\Responders\BackupsUiResponder as BackupsUiResponderContract;
use SameOldNick\BackupManager\DataTransferObjects\BackupFileMetadata;
use SameOldNick\BackupManager\DataTransferObjects\Responders\Backups\BackupsListViewData;
use SameOldNick\BackupManager\Models\Backup;
use SameOldNick\BackupManager\Models\Collections\BackupCollection;
use SameOldNick\BackupManager\Services\BackupFileMetadataService;
use SameOldNick\BackupManager\Testing\Concerns;

class BackupsUiResponder implements BackupsUiResponderContract
{
    use Concerns\CreatesTestResponses;

    public function __construct(
        protected readonly BackupFileMetadataService $fileMetadata,
    ) {
        //
    }

    /**
     * {@inheritDoc}
     */
    public function renderBackupsList(BackupsListViewData $data)
    {
        $backups = $data->backups;
        $metadata = $this->fileMetadata->forFiles(
            $backups->map(fn (Backup $backup) => $backup->file)->filter()
        );

        $presented = new BackupCollection(
            $backups->map(fn (Backup $backup) => $this->presentBackup($backup, $metadata))->all()
        );

        return $this->createTestResponse('list', [
            'backups' => $presented,
            'paginated' => $presented->paginate(request()->input('per_page', 15), request()->integer('page', 1))->toArray(),
        ]);
    }

    /**
     * Presents a backup in the shape used by the test response.
     *
     * @param  array<string, BackupFileMetadata>  $metadata
     * @return array<string, mixed>
     */
    protected function presentBackup(Backup $backup, array $metadata): array
    {
        $file = $backup->file;

        return [
            ...$backup->attributesToArray(),
            'status' => $backup->status,
            'file' => $file?->present($metadata[$file->getKey()] ?? null),
        ];
    }

    /**
     * {@inheritDoc}
     */
    protected function getSourceResponder(): string
    {
        return 'backups';
    }
}
