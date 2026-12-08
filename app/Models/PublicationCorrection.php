<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\FileUploadService;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublicationCorrection extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'school_id', 'report_id', 'result_id', 'requested_by', 'reviewed_by',
        'status', 'reason', 'proposal', 'impact', 'fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'proposal' => 'array', 'impact' => 'array', 'school_id' => 'integer',
            'requested_by' => 'integer', 'reviewed_by' => 'integer',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(StudentTermReport::class, 'report_id');
    }

    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class);
    }

    public function needsAnotherReviewer(User $user): bool
    {
        return $this->requested_by === $user->id && $this->periodIsClosed() && $this->otherReviewers()->exists();
    }

    public function otherReviewers(): Builder
    {
        return User::withoutGlobalScopes()->where('school_id', $this->school_id)
            ->where('role', 'school_admin')->where('is_active', true)
            ->where('id', '!=', $this->requested_by);
    }

    public function periodIsClosed(): bool
    {
        $record = $this->report ?? $this->result;
        if (! $record) {
            return false;
        }
        $closed = $record->term?->status === 'completed' || $record->session?->status === 'completed';
        if (! $closed && isset($this->proposal['term_id'])) {
            $closed = Term::whereKey($this->proposal['term_id'])->where('status', 'completed')->exists();
        }

        return $closed;
    }

    public function fileUrl(string $version): string
    {
        $file = $this->proposal[$version];
        try {
            return $file['public_id'] ? FileUploadService::signedRawUrl($file['public_id']) : $file['url'];
        } catch (\Throwable) {
            return $file['url'];
        }
    }
}
