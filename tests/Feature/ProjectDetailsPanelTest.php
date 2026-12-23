<?php

namespace Tests\Feature;

use App\Models\ApiKey;
use App\Models\Assignment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * The project details panel: who sees it, who may change what, and what it
 * lists. "Member" means owner or project-level assignee; someone who only has
 * a task in the project gets none of it.
 */
class ProjectDetailsPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $member;
    private User $taskOnly;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner    = User::factory()->create(['name' => 'Olive Owner']);
        $this->member   = User::factory()->create(['name' => 'Milo Member']);
        $this->taskOnly = User::factory()->create(['name' => 'Tess Taskonly']);

        $this->project = Project::create([
            'name'        => 'Kitchen',
            'description' => 'The **secret** plan',
            'user_id'     => $this->owner->id,
        ]);
        $this->project->assignees()->sync([$this->owner->id, $this->member->id]);
        $this->task('Buy tiles', ['assignee' => $this->taskOnly]);
    }

    private function task(string $name, array $options = []): Task
    {
        $creator = $options['creator'] ?? $this->owner;
        $task = Task::create([
            'name'        => $name,
            'description' => $options['description'] ?? null,
            'status'      => $options['status'] ?? 'incomplete',
            'project_id'  => $options['project_id'] ?? $this->project->id,
            'creator_id'  => $creator->id,
        ]);
        $task->assignWithCreator(isset($options['assignee']) ? [$options['assignee']->id] : []);

        return $task;
    }

    private function updateField(User $user, array $data)
    {
        return $this->actingAs($user)->postJson(route('projects.updateField', $this->project), $data);
    }

    private function page(User $user)
    {
        return $this->actingAs($user)->get(route('projects.show', $this->project))->assertOk();
    }

    public function test_members_get_the_panel_with_the_rendered_description(): void
    {
        foreach ([$this->owner, $this->member] as $user) {
            $this->page($user)
                ->assertSee('id="project-details-panel"', false)
                ->assertSee('<strong>secret</strong>', false);
        }
    }

    public function test_task_only_user_gets_neither_the_panel_nor_the_description(): void
    {
        $this->page($this->taskOnly)
            ->assertDontSee('id="project-details-panel"', false)
            ->assertDontSee('secret');
    }

    public function test_member_may_change_the_description_but_nothing_else(): void
    {
        $this->updateField($this->member, ['field' => 'description', 'value' => 'New spec'])->assertOk();
        $this->assertSame('New spec', $this->project->fresh()->description);

        foreach (['name' => 'Mine', 'status' => 'done', 'end_date' => '2030-01-01'] as $field => $value) {
            $this->updateField($this->member, ['field' => $field, 'value' => $value])->assertForbidden();
        }
    }

    public function test_task_only_user_may_not_change_the_description(): void
    {
        $this->updateField($this->taskOnly, ['field' => 'description', 'value' => 'x'])->assertForbidden();
    }

    public function test_nobody_edits_the_description_of_an_inactive_project(): void
    {
        $this->project->update(['status' => 'archived']);

        foreach ([$this->owner, $this->member] as $user) {
            $this->updateField($user, ['field' => 'description', 'value' => 'x'])->assertForbidden();
        }
    }

    public function test_saving_over_a_changed_description_is_refused(): void
    {
        $this->project->update(['description' => "Line one\r\nTheirs"]);

        $this->updateField($this->member, ['field' => 'description', 'value' => 'Mine', 'original' => 'Stale'])
            ->assertStatus(409)
            ->assertJson(['conflict' => true, 'current' => "Line one\nTheirs"]);
        $this->assertSame("Line one\r\nTheirs", $this->project->fresh()->description);

        // Line endings alone aren't a change.
        $this->updateField($this->member, ['field' => 'description', 'value' => 'Mine', 'original' => "Line one\nTheirs"])
            ->assertOk();
        $this->assertSame('Mine', $this->project->fresh()->description);
    }

    public function test_change_log_does_not_quote_the_description(): void
    {
        $this->updateField($this->owner, ['field' => 'description', 'value' => 'Quiet words'])->assertOk();

        $log = $this->project->changeLogs()->latest('id')->first();
        $this->assertSame('updated the description', $log->description);
    }

    public function test_panel_lists_tasks_that_link_to_the_project(): void
    {
        $url   = route('projects.show', $this->project);
        $id    = $this->project->id;
        $other = Project::create(['name' => 'Elsewhere', 'user_id' => $this->owner->id])->id;
        $this->task('By url', ['project_id' => $other, 'description' => "See {$url} for more"]);
        $this->task('By token', ['project_id' => $other, 'description' => "See [project:{$id}]", 'status' => 'done']);
        $byComment = $this->task('By comment', ['project_id' => $other]);
        $byComment->comments()->create(['user_id' => $this->owner->id, 'comment' => "[here]({$url})"]);
        $this->task('Longer id', ['project_id' => $other, 'description' => $url . '9']);
        $this->task('Other site', ['project_id' => $other, 'description' => "https://example.org/projects/{$id}"]);
        $stranger = User::factory()->create();
        $theirs   = Project::create(['name' => 'Private', 'user_id' => $stranger->id])->id;
        $this->task('Not yours', ['project_id' => $theirs, 'description' => $url, 'creator' => $stranger]);

        $linked = $this->page($this->owner)->viewData('linkedTasks')->pluck('name')->all();

        $this->assertSame(['By comment', 'By url', 'By token'], $linked);
    }

    public function test_panel_lists_task_only_people_with_their_open_count(): void
    {
        $this->task('Done one', ['assignee' => $this->taskOnly, 'status' => 'done']);
        $this->task('Member task', ['assignee' => $this->member]);

        $people = $this->page($this->member)->viewData('taskOnlyPeople');

        $this->assertSame([$this->taskOnly->id], $people->pluck('id')->all());
        $this->assertSame(1, $people->first()->open_tasks_count);
    }

    public function test_only_members_can_duplicate(): void
    {
        $this->page($this->taskOnly)->assertDontSee('Duplicate Project');
        $this->actingAs($this->taskOnly)
            ->post(route('projects.duplicate', $this->project))
            ->assertForbidden();
        $this->assertSame(0, Project::where('user_id', $this->taskOnly->id)->count());

        $this->page($this->member)->assertSee('Duplicate Project');
        $this->actingAs($this->member)
            ->post(route('projects.duplicate', $this->project))
            ->assertRedirect();
        $copy = Project::where('user_id', $this->member->id)->sole();
        $this->assertSame('The **secret** plan', $copy->description);
    }

    public function test_api_hides_the_description_from_task_only_users(): void
    {
        Task::where('name', 'Buy tiles')->update(['date' => '2030-05-01']);

        foreach ([[$this->taskOnly, false], [$this->owner, true]] as [$user, $sees]) {
            $key = 'tfk_' . $user->id . 'abcdefghijklmnopqrstuvwxyz';
            ApiKey::create(['user_id' => $user->id, 'key_hash' => Hash::make($key), 'key_prefix' => substr($key, 0, 12)]);
            $response = $this->withToken($key)->getJson('/api/tasks/on/2030-05-01')->assertOk();
            $this->assertSame($sees, str_contains($response->getContent(), 'secret'));
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_background_can_be_removed_without_leaving_the_page(): void
    {
        $this->project->update(['background_image' => 'project-backgrounds/x.jpg']);

        $this->actingAs($this->owner)
            ->deleteJson(route('projects.background.remove', $this->project))
            ->assertOk()
            ->assertJson(['success' => true, 'url' => null]);
    }
}
