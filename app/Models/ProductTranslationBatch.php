<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Message Batch of product translations sent to Claude by
 * `products:translate`, kept until `products:translate-collect` has written
 * its results back (ProductTranslationBatchService).
 *
 * @property int $id
 * @property string $batch_id Anthropic's id, msgbatch_…
 * @property string $status submitted | collected
 * @property int $requested
 * @property int $applied
 * @property int $skipped
 * @property Carbon|null $collected_at
 */
class ProductTranslationBatch extends Model
{
    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_COLLECTED = 'collected';

    protected $fillable = ['batch_id', 'status', 'requested', 'applied', 'skipped', 'collected_at'];

    protected function casts(): array
    {
        return [
            'requested' => 'integer',
            'applied' => 'integer',
            'skipped' => 'integer',
            'collected_at' => 'datetime',
        ];
    }
}
