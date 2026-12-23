<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\StoresAttachments;
use App\Models\Project;
use App\Models\ProjectReminder;
use App\Models\ProjectStatusLog;
use App\Models\ScheduledProject;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use App\Services\DateParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProjectController extends Controller
{
    use StoresAttachments;

    /**
     * Scope for "top-level within this project's task list": a task with no parent, or whose
     * parent belongs to a different project. Without the second half, a task that belongs to
     * this project but whose parent belongs to a different project is neither shown here as
     * top-level (whereNull('parent_id') excludes it) nor nested under its parent (the parent
     * isn't in this project's tree) — it simply disappears from the project entirely.
     */
    private function topLevelForProjectScope(Project $project)
    {
        return function ($q) use ($project) {
            $q->whereNull('parent_id')
              ->orWhereHas('parent', function ($pq) use ($project) {
                  $pq->where('project_id', '!=', $project->id)
                     ->orWhereNull('project_id');
              });
        };
    }

    /**
     * One page of done/archived projects, natural-sorted by name. Names are
     * sorted in PHP (strnatcasecmp), so sort a light id/name list first and
     * only load the counts and relations for the requested page.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: int} [projects, total]
     */
    private function inactiveProjectsPage(int $page): array
    {
        $perPage = max(1, (int) config('taskfiend.pagination_per_page'));

        $sortedIds = Project::forMember(Auth::id())
            ->whereIn('status', ['done', 'archived'])
            ->get(['id', 'name'])
            ->sort(fn ($a, $b) => strnatcasecmp($a->name, $b->name))
            ->pluck('id');

        $pageIds = $sortedIds->slice(($page - 1) * $perPage, $perPage)->values();

        $projects = Project::whereIn('id', $pageIds)
            ->withCount([
                'tasks as open_tasks_count' => fn ($q) => $q->where('status', 'incomplete'),
                'tasks as done_tasks_count' => fn ($q) => $q->whereIn('status', ['done', 'archived']),
            ])
            ->get()
            ->sortBy(fn ($p) => $pageIds->search($p->id))
            ->values();

        return [$projects, $sortedIds->count()];
    }

    public function index(Request $request)
    {
        $projects = Project::forMember(Auth::id())
            ->where('status', 'incomplete')
            ->withCount([
                'tasks as open_tasks_count'      => fn ($q) => $q->where('status', 'incomplete'),
                'tasks as done_tasks_count'       => fn ($q) => $q->whereIn('status', ['done', 'archived']),
            ])
            ->with([
                'creator',
                'assignees',
                'latestStatusLog',
            ])
            ->get()
            ->sort(fn ($a, $b) => strnatcasecmp($a->name, $b->name))
            ->values();

        [$inactiveProjects, $inactiveTotal] = $this->inactiveProjectsPage(1);
        $inactiveHasMore = $inactiveTotal > $inactiveProjects->count();

        $scheduledCount = ScheduledProject::where('user_id', Auth::id())
            ->where('is_created', false)
            ->count();

        $remindersCount = ProjectReminder::where('p.user_id', Auth::id())
            ->join('projects as p', 'p.id', '=', 'project_reminders.project_id')
            ->where('status', 'incomplete')
            ->where('dismissed', false)
            ->count();

        return view('projects.index', compact('projects', 'inactiveProjects', 'inactiveTotal', 'inactiveHasMore', 'scheduledCount', 'remindersCount'));
    }

    public function inactive(Request $request)
    {
        $page = max(1, (int) $request->get('page', 1));
        [$inactiveProjects, $total] = $this->inactiveProjectsPage($page);
        $perPage = max(1, (int) config('taskfiend.pagination_per_page'));

        return response()->json([
            'html'     => view('projects._inactive-cards', ['projects' => $inactiveProjects])->render(),
            'hasMore'  => $total > $page * $perPage,
            'nextPage' => $page + 1,
        ]);
    }

    public function create()
    {
        $users = User::where('email_enabled_at', null)
            ->orderByRaw('LOWER(name)')
            ->get();

        return view('projects.create', compact('users'));
    }

    public function store(Request $request)
    {
        $longTextMax = (int) config('taskfiend.long_text_max_chars');
        $validated = $request->validate(array_merge([
            'name' => 'required|string|max:255',
            'description' => "nullable|string|max:{$longTextMax}",
            'end_date' => 'nullable|date',
            'auto_close_action' => 'nullable|in:done,archived',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => 'exists:users,id',
        ], $this->backgroundImageRules(required: false)));

        $project = Project::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'end_date' => $validated['end_date'] ?? null,
            'auto_close_action' => $validated['auto_close_action'] ?? 'archived',
            'user_id' => Auth::id(),
            'status' => 'incomplete',
        ]);

        // Sync assignees (include creator if no assignees specified)
        $assigneeIds = $validated['assignee_ids'] ?? [Auth::id()];
        $project->assignees()->sync($assigneeIds);

        if ($request->hasFile('background_image')) {
            $this->storeBackgroundImage($project, $request->file('background_image'));
        }

        $this->logChange($project, 'created project');

        return redirect()->route('projects.show', $project)
            ->with('success', 'Project created successfully.');
    }

    public function show(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project);

        $sort     = $request->input('sort', 'date');
        $reversed = $request->boolean('reversed');

        $isDirectMember = $project->user_id === Auth::id()
            || $project->assignees()->where('users.id', Auth::id())->exists()
            || $project->templateViewableBy(Auth::id());

        $visibleToUser = function ($q) use ($isDirectMember) {
            if (!$isDirectMember) {
                $q->visibleTo(Auth::id());
            }
        };

        $taskEagerLoad = [
            'creator',
            'tags',
            'assignees',
            'attachments',
            'comments',
            'completionLog.user',
            'parent.project',
        ];

        $tasks = $project->tasks()
            ->where($visibleToUser)
            ->where('status', '!=', 'archived')
            ->where('status', '!=', 'done')
            ->where($this->topLevelForProjectScope($project))
            ->with(array_merge($taskEagerLoad, [
                'children' => function ($query) {
                    $query->where('status', '!=', 'archived')
                          ->where('status', '!=', 'done')
                          ->with([
                              'tags',
                              'assignees',
                              'attachments',
                              'creator',
                              'children' => function ($q) {
                                  $q->where('status', '!=', 'archived')
                                    ->where('status', '!=', 'done')
                                    ->with(['tags', 'assignees', 'attachments', 'creator', 'children']);
                              }
                          ]);
                }
            ]))
            ->when($sort === 'created',  fn($q) => $q->orderBy('created_at', $reversed ? 'asc' : 'desc'))
            ->when($sort === 'name',     fn($q) => $q->orderByRaw($reversed ? 'LOWER(name) DESC' : 'LOWER(name) ASC'))
            ->when($sort === 'custom',   fn($q) => $q->orderByRaw('CASE WHEN project_sort_order IS NULL THEN 1 ELSE 0 END, project_sort_order ASC, date IS NULL, date ASC, time IS NULL, time ASC, created_at ASC'))
            ->when($sort === 'location', fn($q) => $q->orderByRaw($reversed ? '(location IS NULL OR location = \'\') ASC, LOWER(location) DESC' : '(location IS NULL OR location = \'\') ASC, LOWER(location) ASC'))
            ->when($sort === 'duration', fn($q) => $q->orderByRaw($reversed ? 'CASE WHEN duration_minutes IS NULL THEN 1 ELSE 0 END, duration_minutes DESC' : 'CASE WHEN duration_minutes IS NULL THEN 1 ELSE 0 END, duration_minutes ASC'))
            ->when(!in_array($sort, ['created', 'name', 'custom', 'location', 'duration']), fn($q) => $q->orderByRaw($reversed ? 'date IS NULL, date DESC, time IS NULL, time DESC, created_at DESC' : 'date IS NULL, date ASC, time IS NULL, time ASC, created_at ASC'))
//            ->orderBy('date')
//            ->orderBy('time')
            ->get();

        $perPage = (int) config('taskfiend.pagination_per_page');

        $completedTasksTotal = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'done')
            ->where($this->topLevelForProjectScope($project))
            ->count();

        $completedTasksRaw = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'done')
            ->where($this->topLevelForProjectScope($project))
            ->with(array_merge($taskEagerLoad, [
                'children' => function ($query) {
                    $query->where('status', 'done')
                          ->with([
                              'tags',
                              'assignees',
                              'attachments',
                              'creator',
                              'children' => function ($q) {
                                  $q->where('status', 'done')
                                    ->with(['tags', 'assignees', 'attachments', 'creator', 'children']);
                              }
                          ]);
                }
            ]))
            ->orderByDesc('updated_at')
            ->take($perPage + 1)
            ->get();

        $completedTasksHasMore = $completedTasksRaw->count() > $perPage;
        $completedTasks = $completedTasksHasMore ? $completedTasksRaw->slice(0, $perPage) : $completedTasksRaw;

        $archivedTasksTotal = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'archived')
            ->where($this->topLevelForProjectScope($project))
            ->count();

        $archivedTasksRaw = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'archived')
            ->where($this->topLevelForProjectScope($project))
            ->with(array_merge($taskEagerLoad, [
                'children' => function ($query) {
                    $query->where('status', 'archived')
                          ->with([
                              'tags', 'assignees', 'attachments', 'creator',
                              'children' => function ($q) {
                                  $q->where('status', 'archived')
                                    ->with(['tags', 'assignees', 'attachments', 'creator', 'children']);
                              }
                          ]);
                },
            ]))
            ->orderByDesc('updated_at')
            ->take($perPage + 1)
            ->get();

        $archivedTasksHasMore = $archivedTasksRaw->count() > $perPage;
        $archivedTasks = $archivedTasksHasMore ? $archivedTasksRaw->slice(0, $perPage) : $archivedTasksRaw;

        $project->load(['creator', 'assignees', 'changeLogs.user', 'statusLogs.user']);

        $activeReminder = $project->reminders()
            ->select('project_reminders.*')
            ->join('projects as p', 'p.id', '=', 'project_reminders.project_id')
            ->where('status', 'incomplete')
            ->where('p.user_id', Auth::id())
            ->where('dismissed', false)
            ->orderBy('date')
            ->first();

        $users = User::where('email_enabled_at', null)
            ->orderByRaw('LOWER(name)')
            ->get();

        $projects = Project::activeForUser(Auth::id())->get(['id', 'name', 'is_hearted'])
            ->sort(fn ($a, $b) => strnatcasecmp($a->name, $b->name))
            ->values();

        $tags = Tag::active()->orderByRaw('LOWER(tag_name)')->get(['id', 'tag_name', 'color']);

        $locations = Task::locationSuggestionsFor(Auth::id());

        // All tasks here belong to one project, so no breakdown tooltip is needed.
        $breakdown = [];

        $statusChangedAt = null;
        if (in_array($project->status, ['done', 'archived'])) {
            $statusChangedAt = \App\Models\ChangeLog::where('entity_type', 'projects')
                ->where('entity_id', $project->id)
                ->where('field', 'status')
                ->where('new_value', $project->status)
                ->orderByDesc('date')
                ->value('date');
        }

        $canViewDetails = $project->detailsViewableBy(Auth::id());
        $linkedTasks = $canViewDetails ? $this->linkedTasks($project) : collect();
        $taskOnlyPeople = $canViewDetails ? $this->taskOnlyPeople($project) : collect();
        $backgroundUrl = $this->backgroundUrl($project);
        $peopleRows = $this->peopleRows($taskOnlyPeople);
        $attachments = $canViewDetails ? $project->attachmentList() : [];

        return view('projects.show', compact(
            'canViewDetails', 'linkedTasks', 'taskOnlyPeople', 'backgroundUrl', 'attachments', 'peopleRows',
            'project', 'tasks', 'breakdown',
            'completedTasks', 'completedTasksHasMore', 'completedTasksTotal',
            'archivedTasks', 'archivedTasksHasMore', 'archivedTasksTotal',
            'users', 'projects', 'tags', 'locations', 'sort', 'activeReminder',
            'statusChangedAt'
        ));
    }

    /**
     * Tasks the user can see whose description or comments point at this
     * project, by app URL or [project:N].
     */
    private function linkedTasks(Project $project): \Illuminate\Support\Collection
    {
        $needles = ["%/projects/{$project->id}%", "%[project:{$project->id}]%"];
        $mentions = function ($q, string $column) use ($needles) {
            $q->where(fn ($q) => $q->where($column, 'like', $needles[0])->orWhere($column, 'like', $needles[1]));
        };

        // LIKE only narrows the field: it also matches /projects/12 for project 1
        // and other sites' URLs, so each candidate is checked properly below.
        $hosts = collect([request()->getHttpHost(), parse_url((string) config('app.url'), PHP_URL_HOST)])
            ->filter()
            ->map(fn ($host) => preg_quote($host, '~'))
            ->implode('|');
        $pattern = '~(?:(?:https?://(?:' . $hosts . ')(?::\d+)?(?:/[^\s)\]"\'<>?#]*)?|\]\()/projects/' . $project->id . '(?!\d)'
            . '|\[project:' . $project->id . '\])~i';

        return Task::visibleTo(Auth::id())
            ->when(!$project->isTemplate(), fn ($q) => $q->outsideTemplates())
            ->where(function ($q) use ($mentions) {
                $q->where(fn ($q) => $mentions($q, 'description'))
                  ->orWhereHas('comments', fn ($c) => $mentions($c, 'comment'));
            })
            ->with('comments')
            ->get()
            ->filter(fn (Task $task) => preg_match($pattern, (string) $task->description)
                || $task->comments->contains(fn ($c) => preg_match($pattern, (string) $c->comment)))
            ->sortBy([
                fn ($a, $b) => ($a->status !== 'incomplete') <=> ($b->status !== 'incomplete'),
                fn ($a, $b) => strnatcasecmp($a->name, $b->name),
            ])
            ->values();
    }

    /**
     * People assigned to tasks in this project who aren't the owner or a
     * project-level assignee, each with an open_tasks_count.
     */
    private function taskOnlyPeople(Project $project): \Illuminate\Support\Collection
    {
        $memberIds = $project->assignees->pluck('id')->push($project->user_id);

        return $project->tasks()
            ->with('assignees')
            ->get()
            ->flatMap(fn (Task $task) => $task->assignees->map(fn ($user) => [$user, $task->status]))
            ->reject(fn ($pair) => $memberIds->contains($pair[0]->id))
            ->groupBy(fn ($pair) => $pair[0]->id)
            ->map(function ($pairs) {
                $user = $pairs->first()[0];
                $user->open_tasks_count = $pairs->where(1, 'incomplete')->count();

                return $user;
            })
            ->sort(fn ($a, $b) => strnatcasecmp($a->name, $b->name))
            ->values();
    }

    /** taskOnlyPeople() as the details panel lists them. */
    private function peopleRows(\Illuminate\Support\Collection $people): array
    {
        return $people->map(fn (User $person) => [
            'id'    => $person->id,
            'name'  => $person->name,
            'tasks' => $person->open_tasks_count . ' open ' . \Illuminate\Support\Str::plural('task', $person->open_tasks_count),
        ])->all();
    }

    public function completedTasks(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project);

        $perPage = (int) config('taskfiend.pagination_per_page');
        $page    = max(1, (int) $request->get('page', 1));
        $offset  = ($page - 1) * $perPage;

        $readOnly = in_array($project->status, ['done', 'archived']);

        $isDirectMember = $project->user_id === Auth::id()
            || $project->assignees()->where('users.id', Auth::id())->exists()
            || $project->templateViewableBy(Auth::id());

        $visibleToUser = function ($q) use ($isDirectMember) {
            if (!$isDirectMember) {
                $q->visibleTo(Auth::id());
            }
        };

        $tasks = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'done')
            ->where($this->topLevelForProjectScope($project))
            ->with([
                'creator', 'tags', 'assignees', 'attachments', 'comments', 'completionLog.user', 'parent.project',
                'children' => function ($query) {
                    $query->where('status', 'done')
                          ->with([
                              'tags', 'assignees', 'attachments', 'creator',
                              'children' => function ($q) {
                                  $q->where('status', 'done')
                                    ->with(['tags', 'assignees', 'attachments', 'creator', 'children']);
                              }
                          ]);
                },
            ])
            ->orderByDesc('updated_at')
            ->skip($offset)->take($perPage + 1)
            ->get();

        $hasMore = $tasks->count() > $perPage;
        if ($hasMore) {
            $tasks = $tasks->slice(0, $perPage);
        }

        return response()->json([
            'html'     => view('tasks.partials.completed-list', compact('tasks', 'readOnly'))->render(),
            'hasMore'  => $hasMore,
            'nextPage' => $page + 1,
        ]);
    }

    public function archivedTasks(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project);

        $perPage = (int) config('taskfiend.pagination_per_page');
        $page    = max(1, (int) $request->get('page', 1));
        $offset  = ($page - 1) * $perPage;

        $isDirectMember = $project->user_id === Auth::id()
            || $project->assignees()->where('users.id', Auth::id())->exists()
            || $project->templateViewableBy(Auth::id());

        $visibleToUser = function ($q) use ($isDirectMember) {
            if (!$isDirectMember) {
                $q->visibleTo(Auth::id());
            }
        };

        $tasks = $project->tasks()
            ->where($visibleToUser)
            ->where('status', 'archived')
            ->where($this->topLevelForProjectScope($project))
            ->with([
                'creator', 'tags', 'assignees', 'attachments', 'comments', 'completionLog.user', 'parent.project',
                'children' => function ($query) {
                    $query->where('status', 'archived')
                          ->with([
                              'tags', 'assignees', 'attachments', 'creator',
                              'children' => function ($q) {
                                  $q->where('status', 'archived')
                                    ->with(['tags', 'assignees', 'attachments', 'creator', 'children']);
                              }
                          ]);
                },
            ])
            ->orderByDesc('updated_at')
            ->skip($offset)->take($perPage + 1)
            ->get();

        $hasMore = $tasks->count() > $perPage;
        if ($hasMore) {
            $tasks = $tasks->slice(0, $perPage);
        }

        $readOnly = true;
        $showAsArchived = true;

        return response()->json([
            'html'     => view('tasks.partials.completed-list', compact('tasks', 'readOnly', 'showAsArchived'))->render(),
            'hasMore'  => $hasMore,
            'nextPage' => $page + 1,
        ]);
    }

    public function updateField(Request $request, Project $project)
    {
        $field = $request->input('field');

        // Members may rewrite the description; everything else is the owner's.
        $mayEdit = $project->user_id === Auth::id()
            || ($field === 'description' && !$project->isTemplate() && $project->isMember(Auth::id()));

        if (!$mayEdit) {
            return response()->json(['success' => false, 'message' => 'Only the project creator can edit it.'], 403);
        }

        $allowedFields = ['name', 'description', 'status', 'end_date', 'auto_close_action', 'assignee_ids'];

        if (!in_array($field, $allowedFields)) {
            return response()->json(['success' => false, 'message' => 'Invalid field'], 400);
        }

        if (in_array($project->status, ['done', 'archived']) && $field !== 'status') {
            return response()->json(['success' => false, 'message' => 'This project is inactive. Only the status can be changed.'], 403);
        }

        try {
            if ($field === 'assignee_ids') {
                $assigneeIds = $request->input('assignee_ids', []);
                if (!in_array($project->user_id, $assigneeIds)) {
                    $assigneeIds[] = $project->user_id;
                }
                $project->assignees()->sync($assigneeIds);
                $this->logChange($project, 'updated assignees');

                // The panel stays open, so it needs the list that depends on this.
                $project->load('assignees');

                return response()->json([
                    'success' => true,
                    'people'  => $this->peopleRows($this->taskOnlyPeople($project)),
                ]);
            } else {
                $value = $request->input('value');

                if ($field === 'status' && !in_array($value, ['incomplete', 'done', 'archived'])) {
                    return response()->json(['success' => false, 'message' => 'Invalid status'], 400);
                }

                if ($field === 'status' && in_array($value, ['done', 'archived'])) {
                    if ($project->is_default) {
                        return response()->json(['success' => false, 'message' => 'This is your default project. Pin a different project as default before archiving it.'], 422);
                    }
                }

                if ($field === 'name' && empty(trim($value))) {
                    return response()->json(['success' => false, 'message' => 'Name cannot be empty'], 400);
                }
                if ($field === 'name' && strlen((string) $value) > 255) {
                    return response()->json(['success' => false, 'message' => 'Name cannot exceed 255 characters.'], 422);
                }
                $longTextMax = (int) config('taskfiend.long_text_max_chars');
                if ($field === 'description' && strlen((string) $value) > $longTextMax) {
                    return response()->json(['success' => false, 'message' => "Description cannot exceed {$longTextMax} characters."], 422);
                }

                if ($field === 'end_date') {
                    $value = $value ? \Carbon\Carbon::parse($value)->toDateString() : null;
                }

                if ($field === 'auto_close_action' && !in_array($value, ['done', 'archived'])) {
                    return response()->json(['success' => false, 'message' => 'Invalid auto close action.'], 422);
                }

                // Several people can edit the description, so refuse to save over
                // a version the editor never saw. "original" is what they started from.
                if ($field === 'description' && $request->has('original')) {
                    $current = $this->normalizeText($project->description);
                    if ($current !== $this->normalizeText($request->input('original'))
                        && $current !== $this->normalizeText($value)) {
                        return response()->json([
                            'success'  => false,
                            'conflict' => true,
                            'current'  => $current,
                            'message'  => 'Someone else changed the description while you were editing it. Their version is shown below yours. Copy over anything you want to keep, then save again.',
                        ], 409);
                    }
                }

                $old = $project->$field;
                $project->$field = $value;
                $project->save();

                // The change log is open to people who can't read the description,
                // so it records that it changed without quoting it.
                $summary = $field === 'description'
                    ? 'updated the description'
                    : "changed {$field} from {$old} to {$value}";
                $this->logChange($project, $summary, $field, $old, $value);

                if ($field === 'description') {
                    return response()->json(['success' => true, 'html' => render_body($project->description)]);
                }
            }

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            Log::error('ProjectController::updateField failed', [
                'project_id' => $project->id,
                'field'      => $field,
                'error'      => $e->getMessage(),
            ]);
            return response()->json(['success' => false, 'message' => 'An error occurred: ' . $e->getMessage()], 500);
        }
    }

    /** Comparable form of a stored or submitted description. */
    private function normalizeText(?string $text): string
    {
        return trim(str_replace("\r\n", "\n", (string) $text));
    }

    public function reorderTasks(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project, write: true);

        $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer',
        ]);

        $userId = Auth::id();

        // Only update tasks within this project that the user can access
        $accessibleIds = Task::where('project_id', $project->id)
            ->visibleTo($userId)
            ->whereIn('id', $request->ids)
            ->pluck('id')
            ->flip();

        foreach ($request->ids as $position => $id) {
            if ($accessibleIds->has($id)) {
                Task::where('id', $id)->update(['project_sort_order' => $position]);
            }
        }

        return response()->json(['ok' => true]);
    }

    public function duplicate(Project $project)
    {
        // A copy takes every task, the description and the files, so it needs
        // more than the access that one assigned task gives. For a template,
        // whoever can view it may still create a project from it.
        abort_unless($project->detailsViewableBy(Auth::id()), 403, 'Only project members can duplicate it.');

        $newProject = $project->duplicate();

        $this->logChange($newProject, 'duplicated from project #' . $project->id);

        return redirect()->route('projects.show', $newProject)
            ->with('success', 'Project duplicated successfully.');
    }

    public function destroy(Project $project)
    {
        if ($project->is_default) {
            abort(403, 'Your default project cannot be deleted or archived. Pin a different project as default first.');
        }

        abort(403, 'Projects cannot be deleted. Please archive instead.');
    }

    public function toggleHeart(Project $project)
    {
        if ($project->user_id !== Auth::id()) {
            abort(403);
        }

        if ($project->isTemplate()) {
            return response()->json(['success' => false, 'message' => 'Templates cannot be hearted.'], 422);
        }

        $project->update(['is_hearted' => !$project->is_hearted]);

        return response()->json(['success' => true, 'is_hearted' => $project->is_hearted]);
    }

    public function setDefault(Project $project)
    {
        if ($project->user_id !== Auth::id()) {
            abort(403);
        }

        if ($project->isTemplate()) {
            return response()->json(['success' => false, 'message' => 'A template cannot be the default project.'], 422);
        }

        if ($project->status !== 'incomplete') {
            return response()->json(['success' => false, 'message' => 'Only active projects can be set as default.'], 422);
        }

        // Unpin the current default, then pin this one.
        Project::where('user_id', Auth::id())->where('is_default', true)->update(['is_default' => false]);
        $project->update(['is_default' => true]);

        return response()->json(['success' => true]);
    }

    public function uploadBackground(Request $request, Project $project)
    {
        if ($project->user_id !== Auth::id()) {
            abort(403);
        }

        $request->validate($this->backgroundImageRules(required: true));

        $this->storeBackgroundImage($project, $request->file('background_image'));

        $this->logChange($project, 'updated background image');

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'url' => $this->backgroundUrl($project)]);
        }

        return back()->with('success', 'Background image updated.');
    }

    /**
     * Validation rules for the background_image input, shared between project
     * creation and the existing per-project upload endpoint.
     */
    private function backgroundImageRules(bool $required): array
    {
        return [
            'background_image' => [
                $required ? 'required' : 'nullable',
                'file',
                'mimetypes:' . self::IMAGE_MIMETYPES,
                'max:20480',
            ],
        ];
    }

    /**
     * Resizes (when possible) and stores an uploaded background image for the
     * given project, replacing any existing one. The project must already
     * exist, since the storage path is keyed by its id.
     */
    private function storeBackgroundImage(Project $project, \Illuminate\Http\UploadedFile $file): void
    {
        if ($project->background_image) {
            Storage::disk('private')->delete($project->background_image);
        }

        [$path] = $this->storeScaled($file, "project-backgrounds/{$project->id}");

        $project->background_image = $path;
        $project->save();
    }

    /** Versioned, so a replaced image isn't served from the browser cache. */
    private function backgroundUrl(Project $project): ?string
    {
        return $project->background_image
            ? route('projects.background', ['project' => $project, 'v' => md5($project->background_image)])
            : null;
    }

    public function removeBackground(Request $request, Project $project)
    {
        if ($project->user_id !== Auth::id()) {
            abort(403);
        }

        if ($project->background_image) {
            Storage::disk('private')->delete($project->background_image);
            $project->background_image = null;
            $project->save();
            $this->logChange($project, 'removed background image');
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'url' => null]);
        }

        return back()->with('success', 'Background image removed.');
    }

    public function showBackground(Project $project)
    {
        $this->authorizeProjectAccess($project);

        if (!$project->background_image) {
            abort(404);
        }

        $disk = Storage::disk('private');
        $path = $project->background_image;

        if (!$disk->exists($path)) {
            abort(404);
        }

        $contents = $disk->get($path);
        if ($contents === null) {
            abort(404);
        }

        $mimeType = $disk->mimeType($path) ?: match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png'         => 'image/png',
            'gif'         => 'image/gif',
            'webp'        => 'image/webp',
            'avif'        => 'image/avif',
            'heic', 'heif' => 'image/heic',
            default       => 'application/octet-stream',
        };

        return response($contents)
            ->header('Content-Type', $mimeType)
            ->header('Cache-Control', 'private, max-age=86400');
    }

    public function remindersIndex(Request $request)
    {
        $reminders = ProjectReminder::select('project_reminders.*')
            ->where('p.user_id', Auth::id())
            ->join('projects as p', 'p.id', '=', 'project_reminders.project_id')
            ->where('p.status', 'incomplete')
            ->where('dismissed', false)
            ->with('project')
            ->orderBy('date')
            ->get();

        return view('projects.reminders-index', compact('reminders'));
    }

    public function storeReminder(Request $request, Project $project)
    {
        $this->authorizeProjectAccess($project, write: true);

        $request->validate([
            'date'                => 'required|date',
            'recurrence_pattern'  => 'nullable|string|max:100',
            'recurrence_floating' => 'nullable|boolean',
            'note'                => 'nullable|string|max:255',
        ]);

        $pattern = $request->input('recurrence_pattern') ?: null;

        if ($pattern) {
            $normalized = (new DateParser)->normalizeRecurrencePattern($pattern);
            if ($normalized === null) {
                return back()->withErrors(['recurrence_pattern' => 'Unrecognized recurrence pattern.'])->withInput();
            }
            $pattern = $normalized;
        }

        // Update any existing undismissed reminder for this user on this project in place
        // (rather than delete + recreate) so an already-rendered dismiss link doesn't 404.
        $existing = ProjectReminder::where('project_id', $project->id)
            ->where('user_id', Auth::id())
            ->where('dismissed', false)
            ->first();

        $attributes = [
            'date'                => $request->input('date'),
            'recurrence_pattern'  => $pattern,
            'recurrence_floating' => $request->boolean('recurrence_floating'),
            'note'                => $request->input('note') ?: null,
        ];

        if ($existing) {
            $existing->update($attributes);
        } else {
            $project->reminders()->create($attributes + ['user_id' => Auth::id()]);
        }

        $this->logChange($project, 'set a project reminder for ' . $request->input('date'));

        return back()->with('success', 'Reminder set.');
    }

    public function dismissReminder(Request $request, Project $project, ProjectReminder $reminder)
    {
        $this->authorizeProjectAccess($project, write: true);

        if ($reminder->user_id !== Auth::id()) {
            abort(403);
        }

        $reminder->update(['dismissed' => true]);

        if ($reminder->recurrence_pattern) {
            $dateParser = new DateParser;
            $base = $reminder->recurrence_floating ? now() : \Carbon\Carbon::parse($reminder->getRawOriginal('date'));
            $next = $dateParser->getNextOccurrence($reminder->recurrence_pattern, $base);

            if ($next) {
                $project->reminders()->create([
                    'user_id'             => Auth::id(),
                    'date'                => $next->toDateString(),
                    'recurrence_pattern'  => $reminder->recurrence_pattern,
                    'recurrence_floating' => $reminder->recurrence_floating,
                    'note'                => $reminder->note,
                ]);
            }
        }

        return back()->with('success', 'Reminder dismissed.');
    }

    public function destroyReminder(Request $request, Project $project, ProjectReminder $reminder)
    {
        $this->authorizeProjectAccess($project, write: true);

        if ($reminder->user_id !== Auth::id()) {
            abort(403);
        }

        $reminder->delete();
        $this->logChange($project, 'removed project reminder');

        return back()->with('success', 'Reminder removed.');
    }

    public function storeStatusLog(Request $request, Project $project)
    {
        $this->authorizeProjectMember($project);

        $request->validate(['body' => 'required|string|max:10000']);

        $log = $project->statusLogs()->create([
            'user_id' => Auth::id(),
            'body'    => $request->input('body'),
        ]);

        $this->logChange($project, 'posted a status update');

        return back()->with('success', 'Status posted.');
    }

    public function destroyStatusLog(Request $request, Project $project, ProjectStatusLog $statusLog)
    {
        $this->authorizeProjectMember($project);

        if ($statusLog->project_id !== $project->id) {
            abort(404);
        }

        if ($statusLog->user_id !== Auth::id() && $project->user_id !== Auth::id()) {
            abort(403, 'You can only delete your own status updates, unless you are the project creator.');
        }

        $statusLog->delete();
        $this->logChange($project, 'deleted a status update');

        return back()->with('success', 'Status update deleted.');
    }

    protected function authorizeProjectAccess(Project $project, bool $write = false)
    {
        if ($project->isTemplate()) {
            // Templates: creator only, or read-only for others when public.
            if ($project->user_id === Auth::id() || (!$write && $project->templateViewableBy(Auth::id()))) {
                return;
            }
            abort(403, 'You do not have access to this template.');
        }

        $isCreator = $project->user_id === Auth::id();
        $isAssignee = $project->assignees()->where('users.id', Auth::id())->exists();
        $hasTaskInProject = $project->tasks()
            ->whereHas('assignees', function ($query) {
                $query->where('users.id', Auth::id());
            })
            ->exists();

        if (!$isCreator && !$isAssignee && !$hasTaskInProject) {
            abort(403, 'You do not have access to this project.');
        }
    }

    protected function authorizeProjectMember(Project $project)
    {
        $isMember = $project->user_id === Auth::id()
            || $project->assignees()->where('users.id', Auth::id())->exists();

        if (!$isMember) {
            abort(403, 'You must be a project member to do this.');
        }
    }

    protected function logChange(Project $project, string $description, ?string $field = null, $oldValue = null, $newValue = null)
    {
        $project->changeLogs()->create([
            'date'       => now(),
            'user_id'    => Auth::id(),
            'entity_type' => 'projects',
            'entity_id'  => $project->id,
            'description' => $description,
            'field'      => $field,
            'old_value'  => $oldValue,
            'new_value'  => $newValue,
        ]);
    }
}
