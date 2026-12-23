<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class Project extends Model
{
    protected $fillable = [
        'name',
        'description',
        'background_image',
        'user_id',
        'status',
        'end_date',
        'auto_close_action',
        'is_default',
        'is_hearted',
        'template_id',
        'project_type',
        'is_public',
    ];

    public const TYPE_NORMAL = 'normal';
    public const TYPE_TEMPLATE = 'template';

    protected $casts = [
        'is_public'  => 'boolean',
        'is_default' => 'boolean',
        'is_hearted' => 'boolean',
        'end_date'   => 'date',
    ];

    protected $attributes = [
        'status' => 'incomplete',
    ];

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return route('projects.show', $this->id);
    }

    public function isTemplate(): bool
    {
        return $this->project_type === self::TYPE_TEMPLATE;
    }

    /**
     * Template access rule (the single place it lives): a template is visible
     * to its creator, and to everyone else only when public. Only the creator
     * may write. Always false for normal projects, whose rules are untouched
     * (is_public means nothing there).
     */
    public function templateViewableBy(int $userId): bool
    {
        return $this->isTemplate() && ($this->user_id === $userId || $this->is_public);
    }

    /** Owner or project-level assignee. Being assigned one task here isn't membership. */
    public function isMember(int $userId): bool
    {
        return $this->user_id === $userId
            || $this->assignees()->where('users.id', $userId)->exists();
    }

    /**
     * Who may read the project's details panel (description, attachments,
     * linked tasks, people): members, or for a template whoever can view it.
     * Users who only have a task in the project may not.
     */
    public function detailsViewableBy(int $userId): bool
    {
        return $this->isTemplate() ? $this->templateViewableBy($userId) : $this->isMember($userId);
    }

    /**
     * Who may change the description and attachments: any member (a template's
     * creator only), and nobody once the project is done or archived.
     * Everything else about a project is its owner's to change.
     */
    public function contentEditableBy(int $userId): bool
    {
        if (in_array($this->status, ['done', 'archived'])) {
            return false;
        }

        return $this->isTemplate() ? $this->user_id === $userId : $this->isMember($userId);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ProjectAttachment::class);
    }

    /** The attachments as the details panel lists them, oldest first. */
    public function attachmentList(): array
    {
        return $this->attachments()->with('user')->orderBy('id')->get()
            ->map(fn (ProjectAttachment $attachment) => $attachment->toPanelArray())
            ->all();
    }

    public function changeLogs(): HasMany
    {
        return $this->hasMany(ChangeLog::class, 'entity_id')
            ->where('entity_type', 'projects');
    }

    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_user')
            ->withTimestamps();
    }

    /** The template this project was created from (itself a Project row). */
    public function template(): BelongsTo
    {
        return $this->belongsTo(self::class, 'template_id');
    }

    /** Projects created from this template. */
    public function instances(): HasMany
    {
        return $this->hasMany(self::class, 'template_id');
    }

    /** Most recent time this template was used to create a project, or null. */
    public function getLastUsedAtAttribute(): ?string
    {
        return $this->instances()->max('created_at');
    }

    /**
     * Instantiate a template for a user (the one path behind create-from-template,
     * the scheduled command and "create now"), change-logging the result.
     */
    public static function createFromTemplate(self $template, string $name, User $user): self
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($template, $name, $user) {
            $project = $template->duplicate($name, $user->id);

            ChangeLog::create([
                'date'        => now(),
                'user_id'     => $user->id,
                'entity_type' => 'projects',
                'entity_id'   => $project->id,
                'description' => 'created project from template "' . $template->name . '"',
            ]);

            return $project;
        });
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(ProjectStatusLog::class)->latest();
    }

    public function latestStatusLog(): HasMany
    {
        return $this->hasMany(ProjectStatusLog::class)->latest()->limit(1);
    }

    public function reminders(): HasMany
    {
        return $this->hasMany(ProjectReminder::class);
    }

    /**
     * Scope to incomplete projects the given user can interact with:
     * projects they own, are assigned to at the project level, or have
     * at least one task assigned to them within.
     */
    public function duplicate(?string $name = null, ?int $actingUserId = null): self
    {
        $actorId = $actingUserId ?? auth()->id();
        $fromTemplate = $this->isTemplate();

        // Someone who only has a task here may duplicate the project, but not
        // read its description or attachments, so the copy doesn't carry them.
        $copyDetails = $fromTemplate || $this->isMember($actorId);

        $new = self::create([
            'name'         => $name ?? (config('app.duplicate_name_prefix', true) ? 'Copy of ' . $this->name : $this->name),
            'description'  => $copyDetails ? $this->description : null,
            'end_date'     => $this->end_date,
            'user_id'      => $actorId,
            'status'       => 'incomplete',
            'project_type' => self::TYPE_NORMAL,
            'is_public'    => false,
            'template_id'  => $fromTemplate ? $this->id : null,
        ]);

        // Instances of a template belong only to whoever instantiated it.
        $new->assignees()->sync(
            $fromTemplate ? [$actorId] : ($this->assignees->pluck('id')->toArray() ?: [$actorId])
        );

        // Each copy gets its own file, so removing one never breaks another.
        foreach ($copyDetails ? $this->attachments : [] as $attachment) {
            $extension = pathinfo($attachment->file_path, PATHINFO_EXTENSION);
            $newPath = 'project_attachments/' . Str::random(40) . ($extension ? '.' . $extension : '');
            if (!Storage::disk('private')->copy($attachment->file_path, $newPath)) {
                continue;
            }
            $new->attachments()->create([
                'user_id'           => $actorId,
                'file_path'         => $newPath,
                'original_filename' => $attachment->original_filename,
                'mime_type'         => $attachment->mime_type,
                'file_size'         => $attachment->file_size,
            ]);
        }

        // Templates are date-less: copies never carry dates, at any depth.
        $dateless = $fromTemplate ? ['date' => null, 'time' => null] : [];

        $this->tasks()
            ->where('status', 'incomplete')
            ->whereNull('parent_id')
            ->get()
            ->each(function (Task $task) use ($new, $actorId, $fromTemplate, $dateless) {
                // Every task (at every depth) moves into the new project, and
                // only incomplete subtasks come along for the ride.
                $task->duplicate(
                    overrides: ['project_id' => $new->id] + $dateless,
                    withChildren: true,
                    childFilter: fn (Task $child) => $child->status === 'incomplete',
                    childOverrides: ['project_id' => $new->id] + $dateless,
                    actingUserId: $actorId,
                    assignToActorOnly: $fromTemplate,
                );
            });

        return $new;
    }

    /**
     * Scope: projects where the given user is a member — the owner or a
     * project-level assignee. This is the access rule for acting on a
     * project (e.g. creating or moving tasks into it), which is stricter
     * than activeForUser (that also grants visibility via assigned tasks).
     */
    public function scopeForMember(Builder $query, int $userId): Builder
    {
        // Templates are never a place to act on (pickers, move targets, lists).
        return $query->where('project_type', '!=', self::TYPE_TEMPLATE)->where(function ($q) use ($userId) {
            $q->where('user_id', $userId)
              ->orWhereHas('assignees', fn ($q2) => $q2->where('users.id', $userId));
        });
    }

    /**
     * Scope: where a task currently in $from may be moved. Templates mirror
     * normal projects: a template's task can only go to another template of
     * the same creator, and everything else keeps the usual forMember() rule
     * (which excludes templates). Status is checked by the caller.
     */
    public function scopeMoveTargetFor(Builder $query, int $userId, ?self $from): Builder
    {
        if ($from?->isTemplate()) {
            return $query->where('project_type', self::TYPE_TEMPLATE)->where('user_id', $userId);
        }

        return $query->forMember($userId);
    }

    /** Scope: the projects a picker offers for a task currently in $from (see scopeMoveTargetFor). */
    public function scopePickableFor(Builder $query, int $userId, ?self $from): Builder
    {
        if ($from?->isTemplate()) {
            return $query->moveTargetFor($userId, $from)->where('status', 'incomplete');
        }

        return $query->activeForUser($userId);
    }

    public function scopeActiveForUser(Builder $query, int $userId): Builder
    {
        return $query->where('status', 'incomplete')
                     ->where('project_type', '!=', self::TYPE_TEMPLATE)
                     ->where(function ($q) use ($userId) {
                         $q->where('user_id', $userId)
                           ->orWhereHas('assignees', fn($q2) => $q2->where('users.id', $userId))
                           ->orWhereHas('tasks.assignees', fn($q2) => $q2->where('users.id', $userId));
                     });
    }
}
