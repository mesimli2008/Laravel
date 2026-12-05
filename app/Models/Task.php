<?php

namespace App\Models;

use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory; // Keep factory support without soft-delete behavior.

    protected $appends = ['creator_name'];

    protected $fillable = [
        'title',
        'priority',
        'status',
        'due_date',
        'notes',
        'attachments',
        'is_notification_read',
        'user_id',
        'project_id',
        'created_by',
        'created_by_name',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'datetime',
            'is_notification_read' => 'boolean',
            'notes' => 'array', // Decode notes JSON into arrays and encode appended notes on save.
            'attachments' => 'array', // Decode attachments JSON into arrays and encode appended files on save.
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function creatorName(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->created_by_name ?? $this->creator?->name);
    }
}
