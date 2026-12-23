<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StoresAttachments;
use App\Models\Project;
use App\Models\ProjectAttachment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * Files attached to a project itself. Members may add and remove them (see
 * Project::contentEditableBy); whoever can see the details panel may open
 * them. Called from that panel, so writes answer with the updated list.
 */
class ProjectAttachmentController extends Controller
{
    use StoresAttachments;

    public function store(Request $request, Project $project)
    {
        $this->authorizeChange($project);

        if ($message = $this->attachmentSizeError()) {
            return response()->json(['message' => $message], 422);
        }

        $request->validate($this->attachmentRules(), $this->attachmentMessages());

        $files = $request->file('attachments');
        foreach ($files as $file) {
            [$path, $fileSize, $mimeType] = $this->storeScaled($file, 'project_attachments');

            $project->attachments()->create([
                'user_id'           => Auth::id(),
                'file_path'         => $path,
                'original_filename' => basename($file->getClientOriginalName()),
                'mime_type'         => $mimeType,
                'file_size'         => $fileSize,
            ]);
        }

        $this->log($project, count($files) === 1 ? 'added an attachment' : 'added ' . count($files) . ' attachments');

        return $this->listResponse($project);
    }

    public function destroy(Project $project, ProjectAttachment $attachment)
    {
        $this->authorizeChange($project);
        abort_unless($attachment->project_id === $project->id, 404);

        Storage::disk('private')->delete($attachment->file_path);
        $attachment->delete();

        $this->log($project, 'deleted an attachment');

        return $this->listResponse($project);
    }

    public function view(Project $project, ProjectAttachment $attachment)
    {
        $this->authorizeRead($project, $attachment);

        // Anything a browser might run as a page is only ever downloaded.
        if (!$attachment->viewableInline()) {
            return $this->download($project, $attachment);
        }

        return Storage::disk('private')->response(
            $attachment->file_path,
            $attachment->original_filename,
            ['Content-Type' => $attachment->mime_type]
        );
    }

    public function download(Project $project, ProjectAttachment $attachment)
    {
        $this->authorizeRead($project, $attachment);

        return Storage::disk('private')->download($attachment->file_path, $attachment->original_filename);
    }

    private function authorizeChange(Project $project): void
    {
        abort_unless($project->contentEditableBy(Auth::id()), 403, 'You cannot change the attachments on this project.');
    }

    private function authorizeRead(Project $project, ProjectAttachment $attachment): void
    {
        abort_unless($attachment->project_id === $project->id, 404);
        abort_unless($project->detailsViewableBy(Auth::id()), 403, 'You do not have access to this attachment.');
    }

    private function listResponse(Project $project)
    {
        return response()->json([
            'success'     => true,
            'attachments' => $project->attachmentList(),
        ]);
    }

    private function log(Project $project, string $description): void
    {
        $project->changeLogs()->create([
            'date'        => now(),
            'user_id'     => Auth::id(),
            'entity_type' => 'projects',
            'entity_id'   => $project->id,
            'description' => $description,
        ]);
    }
}
