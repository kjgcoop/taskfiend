<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectAttachment extends Model
{
    protected $fillable = [
        'project_id',
        'user_id',
        'file_path',
        'original_filename',
        'mime_type',
        'file_size',
    ];

    protected $casts = [
        'file_size' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Whether a browser can show it in place; everything else is downloaded. */
    public function viewableInline(): bool
    {
        return $this->mime_type === 'application/pdf'
            || str_starts_with((string) $this->mime_type, 'image/');
    }

    /** One row of the details panel's attachment list. */
    public function toPanelArray(): array
    {
        $route = $this->viewableInline() ? 'projects.attachments.view' : 'projects.attachments.download';
        $kb    = max(1, (int) round($this->file_size / 1024));

        return [
            'id'      => $this->id,
            'name'    => $this->original_filename,
            'url'     => route($route, [$this->project_id, $this->id]),
            'details' => ($kb < 1024 ? $kb . ' KB' : round($kb / 1024, 1) . ' MB')
                . ' · ' . $this->user->name
                . ' · ' . $this->created_at->format('l, F j, Y'),
        ];
    }
}
