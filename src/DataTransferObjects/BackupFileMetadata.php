<?php

namespace SameOldNick\BackupManager\DataTransferObjects;

use Illuminate\Support\Carbon;

/**
 * Metadata for a backup file resolved without touching a remote disk on the request path.
 *
 * When {@see self::$known} is false the listing could not be resolved yet. In that
 * case the file is assumed to exist so an unreachable destination never makes a
 * backup look missing.
 */
final readonly class BackupFileMetadata
{
    public function __construct(
        public bool $known,
        public bool $exists,
        public ?int $size = null,
        public ?Carbon $lastModified = null,
        public ?string $mimeType = null,
    ) {
        //
    }

    /**
     * Creates metadata for a file that exists and was returned by a directory listing.
     */
    public static function fromListing(?int $size, ?int $lastModified, ?string $mimeType = null): self
    {
        return new self(
            known: true,
            exists: true,
            size: $size,
            lastModified: $lastModified !== null ? Carbon::createFromTimestamp($lastModified) : null,
            mimeType: $mimeType,
        );
    }

    /**
     * Creates metadata for a file that was not found in a directory listing.
     */
    public static function missing(): self
    {
        return new self(known: true, exists: false);
    }

    /**
     * Creates metadata for a file whose listing has not been resolved yet.
     */
    public static function unknown(bool $assumeExists = true): self
    {
        return new self(known: false, exists: $assumeExists);
    }

    /**
     * Gets the metadata in the shape used by the serialized `meta` attribute.
     *
     * @return array{size: int, last_modified: ?Carbon, mime_type: ?string}|array{}
     */
    public function toMeta(): array
    {
        if (! $this->known || ! $this->exists) {
            return [];
        }

        return [
            'size' => $this->size ?? 0,
            'last_modified' => $this->lastModified,
            'mime_type' => $this->mimeType,
        ];
    }
}
