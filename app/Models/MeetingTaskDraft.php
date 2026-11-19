<?php

namespace App\Models;

use App\Enums\TaskStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A task the model found in a meeting; becomes a real Task only after a person confirms it. */
class MeetingTaskDraft extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CREATED = 'created';

    public const STATUS_DISMISSED = 'dismissed';

    /** Ticked as done right in the meeting, no tracker task (task 480). */
    public const STATUS_DONE = 'done';

    /** Template: priority 6 unless it was said to be urgent (9). */
    public const PRIORITY_DEFAULT = 6;

    public const PRIORITY_URGENT = 9;

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'priority' => self::PRIORITY_DEFAULT,
    ];

    protected $fillable = [
        'meeting_id',
        'title',
        'description',
        'result',
        'priority',
        'assignee_id',
        'assignment_reason',
        'mentioned_name',
        'mentioned_user_id',
        'speaker_name',
        'speaker_user_id',
        'deadline',
        'deadline_phrase',
        'quote',
        'start_seconds',
        'status',
        'task_id',
        'created_by',
        'done_by',
        'done_at',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'start_seconds' => 'float',
            'priority' => 'integer',
            'done_at' => 'datetime',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(Meeting::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function mentionedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mentioned_user_id');
    }

    public function speakerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'speaker_user_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    /**
     * Whether the item is finished: ticked here, or its tracker task is completed.
     * The tracker task is the source of truth for created items.
     */
    public function isDone(): bool
    {
        if ($this->status === self::STATUS_DONE) {
            return true;
        }

        return $this->status === self::STATUS_CREATED
            && $this->task?->status === TaskStatus::Completed;
    }
}
