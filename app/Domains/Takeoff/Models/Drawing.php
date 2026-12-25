<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Models;

use App\Common\Traits\BelongsToTenant;
use App\Domains\CompanyManagement\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Drawing extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'takeoff_drawings';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_REVIEW_REQUIRED = 'review_required';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'company_id',
        'workspace_id',
        'uploaded_by',
        'drawing_group_uuid',
        'revision_number',
        'previous_revision_id',
        'title',
        'original_filename',
        'format',
        'format_version',
        'mime_type',
        'checksum',
        'file_size',
        'storage_disk',
        'storage_path',
        'metadata',
        'dependencies',
        'parse_status',
        'parse_progress',
        'parse_attempts',
        'parse_error',
        'idempotency_key',
    ];

    protected $hidden = [
        'company_id',
        'storage_disk',
        'storage_path',
        'idempotency_key',
    ];

    protected $attributes = [
        'parse_status' => self::STATUS_QUEUED,
        'parse_progress' => 0,
        'parse_attempts' => 0,
        'storage_disk' => 'local',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'dependencies' => 'array',
            'file_size' => 'integer',
            'revision_number' => 'integer',
            'parse_progress' => 'integer',
            'parse_attempts' => 'integer',
        ];
    }

    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<DrawingWorkspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(DrawingWorkspace::class, 'workspace_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return BelongsTo<Drawing, $this>
     */
    public function previousRevision(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_revision_id');
    }

    /**
     * @return HasMany<Drawing, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'drawing_group_uuid', 'drawing_group_uuid')
            ->where('workspace_id', $this->workspace_id);
    }
}
