<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidTemplateException;
use App\Models\ChangeLog;
use App\Models\Project;
use App\Models\ScheduledProject;
use App\Services\DateParser;
use App\Services\ProjectTemplateArchive;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectTemplateController extends Controller
{
    public function __construct(private ProjectTemplateArchive $archive)
    {
    }

    /**
     * List templates: the current user's own templates, then public templates
     * created by others.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $templates = fn () => Project::where('project_type', Project::TYPE_TEMPLATE)
            ->where('status', '!=', 'archived');

        $myTemplates = $templates()->where('user_id', $user->id)
            ->orderBy('name')
            ->with('creator')
            ->get();

        $publicTemplates = $templates()->where('is_public', true)
            ->where('user_id', '!=', $user->id)
            ->orderBy('name')
            ->with('creator')
            ->get();

        return view('templates.index', compact('myTemplates', 'publicTemplates'));
    }

    /**
     * Form for starting a template from scratch (no source project).
     */
    public function create()
    {
        return view('templates.create');
    }

    /**
     * Create an empty template and open it, like creating a project.
     * Templates are projects with project_type "template"; owner-only,
     * so there are no assignees beyond the creator.
     */
    public function storeNew(Request $request)
    {
        $longTextMax = (int) config('taskfiend.long_text_max_chars');
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => "nullable|string|max:{$longTextMax}",
            'is_public'   => 'nullable|boolean',
        ]);

        $user = $request->user();

        $template = Project::create([
            'name'         => $validated['name'],
            'description'  => $validated['description'] ?? null,
            'user_id'      => $user->id,
            'status'       => 'incomplete',
            'project_type' => Project::TYPE_TEMPLATE,
            'is_public'    => $request->boolean('is_public', false),
        ]);

        $template->assignees()->sync([$user->id]);

        ChangeLog::create([
            'date'        => now(),
            'user_id'     => $user->id,
            'entity_type' => 'projects',
            'entity_id'   => $template->id,
            'description' => 'created template',
        ]);

        return redirect()->route('projects.show', $template)
            ->with('success', 'Template created. Add tasks to it below.');
    }

    /**
     * Save a project as a new template project. Goes through a template zip,
     * so it holds exactly what a downloaded template would: incomplete tasks
     * without dates or assignees, their tags, and the attached files.
     * Only the project creator may do this.
     */
    public function store(Request $request, Project $project)
    {
        $request->validate([
            'template_name'        => 'required|string|max:255',
            'template_description' => 'nullable|string|max:1000',
            'is_public'            => 'nullable|boolean',
        ]);

        $user = $request->user();

        if ($project->user_id !== $user->id) {
            abort(403, 'Only the project creator can save it as a template.');
        }

        // Every outcome lands on the templates page: it shows the result, and
        // the project page has nowhere to show a message.
        $zipPath = $this->archive->build($project);
        if ($zipPath === false) {
            return redirect()->route('templates.index')
                ->with('error', 'Failed to create template archive. Please ensure the zip utility is installed on the server.');
        }

        try {
            DB::transaction(function () use ($request, $project, $user, $zipPath) {
                $template = $this->archive->createProject(
                    $zipPath,
                    $request->template_name,
                    $user,
                    logDescription: 'saved project #' . $project->id . ' as a template',
                );

                $template->update([
                    'project_type' => Project::TYPE_TEMPLATE,
                    'description'  => $request->template_description ?? $project->description,
                    'is_public'    => $request->boolean('is_public', false),
                ]);
                $template->assignees()->sync([$user->id]);
            });
        } catch (\Throwable $e) {
            report($e);
            return redirect()->route('templates.index')
                ->with('error', 'Failed to save the template, so nothing was created.');
        } finally {
            @unlink($zipPath);
        }

        return redirect()->route('templates.index')
            ->with('status', 'Template "' . $request->template_name . '" saved successfully.');
    }

    /**
     * Create a new project from a stored template.
     */
    public function createFromTemplate(Request $request, Project $template)
    {
        abort_unless($template->isTemplate(), 404);

        $request->validate([
            'project_name' => 'required|string|max:255',
            'start_date'   => 'nullable|string|max:255',
        ]);

        $user = $request->user();

        if ($template->status === 'archived' || !$template->templateViewableBy($user->id)) {
            abort(403, 'You do not have access to this template.');
        }

        // Parse start_date (natural language or blank = today)
        $startDate = null;
        if ($request->filled('start_date')) {
            $parsed = (new DateParser())->parseTaskInput($request->start_date);
            $startDate = $parsed['date'] ?? null;
        }

        $today = now()->toDateString();

        // If start_date is in the future, schedule instead of creating immediately
        if ($startDate && $startDate > $today) {
            ScheduledProject::create([
                'template_id'  => $template->id,
                'user_id'      => $user->id,
                'project_name' => $request->project_name,
                'start_date'   => $startDate,
            ]);

            $formatted = Carbon::parse($startDate)->format('l, F j, Y');
            return redirect()->route('templates.index')
                ->with('status', 'Project "' . $request->project_name . '" scheduled to be created on ' . $formatted . '.');
        }

        // Create immediately
        try {
            $project = Project::createFromTemplate($template, $request->project_name, $user);
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'Failed to create project from template, so nothing was created.');
        }

        return redirect()->route('projects.show', $project)
            ->with('status', 'Project created from template "' . $template->name . '".');
    }

    /**
     * Save an uploaded project template zip directly as a stored template,
     * without going through the intermediate "import as project, then save
     * as template" round trip. The zip must be in the same format produced
     * by ProjectTemplateArchive::build() (a template.json with
     * template_type "project").
     */
    public function importZip(Request $request)
    {
        $request->validate([
            'template_file'         => 'required|file|mimes:zip|max:10240',
            'template_name'         => 'required|string|max:255',
            'template_description'  => 'nullable|string|max:1000',
            'is_public'             => 'nullable|boolean',
        ], [
            // PHP rejects files over upload_max_filesize before Laravel sees them,
            // and the stock "failed to upload" message doesn't say why.
            'template_file.uploaded' => 'The template file failed to upload. It may be larger than the server\'s upload limit (upload_max_filesize = ' . ini_get('upload_max_filesize') . ').',
        ]);

        $user = $request->user();

        $zipPath = $request->file('template_file')->path();

        try {
            $this->archive->readManifest($zipPath);
        } catch (InvalidTemplateException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Always a new template; never matches or replaces an existing one.
        try {
            $template = $this->archive->createProject($zipPath, $request->template_name, $user);
        } catch (InvalidTemplateException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);
            return back()->with('error', 'Failed to import template, so nothing was created.');
        }

        $template->update([
            'project_type' => Project::TYPE_TEMPLATE,
            'description'  => $request->template_description ?? $template->description,
            'is_public'    => $request->boolean('is_public', false),
        ]);

        return back()->with('status', 'Template "' . $request->template_name . '" imported successfully.');
    }

    /**
     * Download a template as a zip, generated on demand.
     */
    public function download(Request $request, Project $template)
    {
        abort_unless($template->isTemplate(), 404);
        abort_unless($template->templateViewableBy($request->user()->id), 403, 'You do not have access to this template.');

        $zipPath = $this->archive->build($template);
        if ($zipPath === false) {
            return back()->with('error', 'Failed to create template archive. Please ensure the zip utility is installed on the server.');
        }

        return response()->download($zipPath, 'taskfiend_template_' . str_replace(' ', '_', $template->name) . '_' . now()->format('Y-m-d') . '.zip')
            ->deleteFileAfterSend(true);
    }

    /**
     * Toggle a stored template's public/private visibility. Only the creator may change it.
     */
    public function toggleVisibility(Request $request, Project $template)
    {
        abort_unless($template->isTemplate(), 404);

        if ($template->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Only the template creator can change its visibility.'], 403);
        }

        $template->update(['is_public' => !$template->is_public]);

        return response()->json(['success' => true, 'is_public' => $template->is_public]);
    }

    /**
     * Delete a stored template (zip + DB record). Only the creator may delete.
     */
    public function destroy(Request $request, Project $template)
    {
        abort_unless($template->isTemplate(), 404);

        if ($template->user_id !== $request->user()->id) {
            abort(403, 'You can only delete your own templates.');
        }

        // Templates are archived, never deleted; instances keep their template_id.
        $template->update(['status' => 'archived']);

        return back()->with('status', 'Template deleted.');
    }
}
