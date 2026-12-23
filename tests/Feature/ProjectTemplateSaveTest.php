<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Feature tests for POST /projects/{project}/save-as-template
 * (ProjectTemplateController::store)
 *
 * "Save a project as a template" — not downloaded; stored server-side in
 * the user's internal template repository for later reuse via
 * templates.createFromTemplate.
 */
class ProjectTemplateSaveTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');

        $this->owner = User::factory()->create();
        $this->project = Project::create([
            'name'    => 'Kitchen Remodel',
            'user_id' => $this->owner->id,
            'status'  => 'incomplete',
        ]);
    }

    private function saveAsTemplate(array $data = [])
    {
        return $this->actingAs($this->owner)->post(
            route('templates.store', $this->project),
            array_merge(['template_name' => 'My Template'], $data)
        );
    }

    // =========================================================================
    // Authorization
    // =========================================================================

    public function test_unauthenticated_user_is_redirected_to_login(): void
    {
        $response = $this->post(route('templates.store', $this->project), ['template_name' => 'X']);

        $response->assertRedirect('/login');
    }

    public function test_only_the_project_creator_can_save_it_as_a_template(): void
    {
        $assignee = User::factory()->create();
        $task = Task::create([
            'name' => 'Task', 'description' => '', 'creator_id' => $this->owner->id,
            'project_id' => $this->project->id, 'status' => 'incomplete',
        ]);
        Assignment::create(['task_id' => $task->id, 'assignee_id' => $assignee->id, 'assigned_by_id' => $this->owner->id]);

        $response = $this->actingAs($assignee)->post(route('templates.store', $this->project), [
            'template_name' => 'X',
        ]);

        $response->assertForbidden();
        $this->assertSame(0, $this->templates()->count());
    }

    // =========================================================================
    // Validation
    // =========================================================================

    public function test_template_name_is_required(): void
    {
        $response = $this->saveAsTemplate(['template_name' => '']);

        $response->assertSessionHasErrors('template_name');
        $this->assertSame(0, $this->templates()->count());
    }

    // =========================================================================
    // Successful save
    // =========================================================================

    private function templates()
    {
        return Project::where('project_type', Project::TYPE_TEMPLATE);
    }

    private function addTask(array $attributes = []): Task
    {
        $task = Task::create(array_merge([
            'name' => 'Buy tile', 'creator_id' => $this->owner->id,
            'project_id' => $this->project->id, 'status' => 'incomplete',
        ], $attributes));
        $task->assignWithCreator([]);

        return $task;
    }

    public function test_saved_template_is_listed_on_the_templates_page(): void
    {
        $response = $this->saveAsTemplate([
            'template_name'        => 'Kitchen Template',
            'template_description' => 'Reusable kitchen remodel checklist',
        ]);

        $response->assertRedirect(route('templates.index'));
        $response->assertSessionHas('status');

        $template = $this->templates()->sole();
        $this->assertSame('Kitchen Template', $template->name);
        $this->assertSame('Reusable kitchen remodel checklist', $template->description);
        $this->assertFalse($template->is_public);
        $this->assertSame([$this->owner->id], $template->assignees->pluck('id')->all());

        $this->actingAs($this->owner)->get(route('templates.index'))->assertSee('Kitchen Template');
    }

    public function test_blank_description_keeps_the_projects_description(): void
    {
        $this->project->update(['description' => 'The full spec']);

        $this->saveAsTemplate(['template_description' => '']);

        $this->assertSame('The full spec', $this->templates()->sole()->description);
    }

    public function test_is_public_flag_is_stored(): void
    {
        $this->saveAsTemplate(['is_public' => true]);

        $this->assertTrue($this->templates()->sole()->is_public);
    }

    public function test_template_holds_incomplete_tasks_without_dates_and_their_tags(): void
    {
        $tag = Tag::create(['tag_name' => 'urgent', 'color' => '#ff0000']);
        $this->addTask(['date' => '2030-01-01'])->tags()->attach($tag->id);
        $this->addTask(['name' => 'Already done', 'status' => 'done']);

        $this->saveAsTemplate();

        $task = $this->templates()->sole()->tasks()->sole();
        $this->assertSame('Buy tile', $task->name);
        $this->assertNull($task->date);
        $this->assertSame(['urgent'], $task->tags->pluck('tag_name')->all());
    }

    public function test_template_gets_its_own_copies_of_the_files(): void
    {
        Storage::disk('private')->put('project_attachments/plan.txt', 'the plan');
        $this->project->attachments()->create([
            'user_id' => $this->owner->id, 'file_path' => 'project_attachments/plan.txt',
            'original_filename' => 'plan.txt',
        ]);
        Storage::disk('private')->put('task_attachments/tile.txt', 'blue');
        $this->addTask()->attachments()->create([
            'user_id' => $this->owner->id, 'file_path' => 'task_attachments/tile.txt',
            'original_filename' => 'tile.txt',
        ]);

        $this->saveAsTemplate();

        $template = $this->templates()->sole();
        $projectFile = $template->attachments()->sole();
        $taskFile = $template->tasks()->sole()->attachments()->sole();

        $this->assertNotSame('project_attachments/plan.txt', $projectFile->file_path);
        Storage::disk('private')->assertExists([$projectFile->file_path, $taskFile->file_path]);
        $this->assertSame('text/plain', $taskFile->mime_type);
    }

    public function test_saving_twice_makes_two_templates(): void
    {
        $this->saveAsTemplate(['template_name' => 'Template One']);
        $this->saveAsTemplate(['template_name' => 'Template Two']);

        $this->assertSame(2, $this->templates()->count());
    }
}
