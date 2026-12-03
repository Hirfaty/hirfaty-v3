<?php

namespace App\Health\Checks;

use App\Services\MediaDiskService;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Fails when uploads would land somewhere a container rebuild wipes — see
 * MediaDiskService. Uploads are already refused in that case; this makes the
 * cause visible on the dashboard before anyone tries one.
 */
class MediaStorageCheck extends Check
{
    public function run(): Result
    {
        $media = app(MediaDiskService::class);
        $disk = $media->configured();

        $result = Result::make()->meta(['disk' => $disk])->shortSummary($disk);

        if ($media->isPersistent($disk)) {
            return $result->ok();
        }

        if ($media->mustBePersistent()) {
            return $result->failed("Uploads are refused: FILESYSTEM_DISK is \"{$disk}\", which is wiped on every rebuild. Set FILESYSTEM_DISK=seaweedfs.");
        }

        return $result->ok();
    }
}
