<?php

namespace App\Services;

use RuntimeException;

/**
 * The one answer to "which disk do uploads go to?".
 *
 * On the VPS the app container has no volume on `storage/app`: anything written
 * to a `local`-driver disk (`public`, `local`) lives in the container's writable
 * layer and is gone at the next `make prod-release`, which rebuilds and
 * recreates the container. Only SeaweedFS (its own named volume, backed up to
 * R2 nightly) survives. `config/filesystems.php` falls back to `public` when
 * FILESYSTEM_DISK is missing, so a lost env line used to mean uploads that
 * worked for days and then vanished. On a deployed environment an upload now
 * fails at once instead, and the health panel says why.
 */
class MediaDiskService
{
    /** Environments that run in Docker, where a local disk does not outlive a rebuild. */
    public const DEPLOYED_ENVIRONMENTS = ['production', 'staging'];

    /**
     * The disk to write an upload to.
     *
     * @throws RuntimeException on a deployed environment whose configured disk
     *                          is not persistent.
     */
    public function forUploads(): string
    {
        $disk = $this->configured();

        if ($this->mustBePersistent() && ! $this->isPersistent($disk)) {
            throw new RuntimeException(
                "Uploads refused: FILESYSTEM_DISK is \"{$disk}\", which writes inside the app container and is wiped by the next rebuild. Set FILESYSTEM_DISK=seaweedfs."
            );
        }

        return $disk;
    }

    public function configured(): string
    {
        return (string) config('filesystems.default');
    }

    /** Whether files on `$disk` live outside the app container. */
    public function isPersistent(?string $disk = null): bool
    {
        $driver = config('filesystems.disks.'.($disk ?? $this->configured()).'.driver');

        // Only object storage counts. A `local` disk sits in storage/app, which
        // no compose file mounts; an unknown disk would fail anyway.
        return $driver === 's3';
    }

    public function mustBePersistent(): bool
    {
        return app()->environment(self::DEPLOYED_ENVIRONMENTS);
    }
}
