<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\ProjectTemplateArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Files attached to a project: members add and remove them, someone who only
 * has a task in the project can't reach them, and every way of copying a
 * project carries its own copies of the files.
 */
class ProjectAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $member;
    private User $taskOnly;
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->owner    = User::factory()->create();
        $this->member   = User::factory()->create();
        $this->taskOnly = User::factory()->create();

        $this->project = Project::create(['name' => 'Kitchen', 'user_id' => $this->owner->id]);
        $this->project->assignees()->sync([$this->owner->id, $this->member->id]);

        $task = Task::create([
            'name' => 'Buy tiles', 'project_id' => $this->project->id,
            'creator_id' => $this->owner->id, 'status' => 'incomplete',
        ]);
        $task->assignWithCreator([$this->taskOnly->id]);
    }

    private function upload(User $user, ?UploadedFile $file = null)
    {
        return $this->actingAs($user)->postJson(route('projects.attachments.store', $this->project), [
            'attachments' => [$file ?? UploadedFile::fake()->createWithContent('plan.txt', 'the plan')],
        ]);
    }

    private function attachment(Project $project)
    {
        return $project->attachments()->firstOrFail();
    }

    public function test_member_can_upload_list_and_delete(): void
    {
        $this->upload($this->member)->assertOk()->assertJsonPath('attachments.0.name', 'plan.txt');
        $attachment = $this->attachment($this->project);
        Storage::disk('private')->assertExists($attachment->file_path);

        $this->actingAs($this->owner)
            ->deleteJson(route('projects.attachments.destroy', [$this->project, $attachment]))
            ->assertOk()->assertJsonPath('attachments', []);
        Storage::disk('private')->assertMissing($attachment->file_path);
    }

    public function test_task_only_user_cannot_touch_attachments(): void
    {
        $this->upload($this->taskOnly)->assertForbidden();

        $this->upload($this->owner);
        $attachment = $this->attachment($this->project);
        $params = [$this->project, $attachment];

        $this->actingAs($this->taskOnly)->get(route('projects.attachments.view', $params))->assertForbidden();
        $this->actingAs($this->taskOnly)->get(route('projects.attachments.download', $params))->assertForbidden();
        $this->actingAs($this->taskOnly)->deleteJson(route('projects.attachments.destroy', $params))->assertForbidden();
        $this->actingAs($this->taskOnly)->get(route('projects.show', $this->project))->assertDontSee('plan.txt');
    }

    public function test_inactive_project_is_view_and_download_only(): void
    {
        $this->upload($this->owner);
        $attachment = $this->attachment($this->project);
        $this->project->update(['status' => 'done']);

        $this->upload($this->owner)->assertForbidden();
        $this->actingAs($this->owner)
            ->deleteJson(route('projects.attachments.destroy', [$this->project, $attachment]))
            ->assertForbidden();
        $this->actingAs($this->member)
            ->get(route('projects.attachments.download', [$this->project, $attachment]))
            ->assertOk();
    }

    public function test_attachment_cannot_be_reached_through_another_project(): void
    {
        $this->upload($this->owner);
        $other = Project::create(['name' => 'Other', 'user_id' => $this->taskOnly->id]);

        $this->actingAs($this->taskOnly)
            ->get(route('projects.attachments.download', [$other, $this->attachment($this->project)]))
            ->assertNotFound();
    }

    public function test_disallowed_file_type_is_rejected(): void
    {
        $this->upload($this->owner, UploadedFile::fake()->createWithContent('page.html', '<html><body>x</body></html>'))
            ->assertStatus(422);
        $this->assertSame(0, $this->project->attachments()->count());
    }

    public function test_duplicate_gets_its_own_copy_of_the_file(): void
    {
        $this->upload($this->owner);
        $original = $this->attachment($this->project);

        $copy = $this->attachment($this->project->duplicate(actingUserId: $this->member->id));

        $this->assertNotSame($original->file_path, $copy->file_path);
        $this->assertSame('the plan', Storage::disk('private')->get($copy->file_path));
        $this->assertSame(0, $this->project->duplicate(actingUserId: $this->taskOnly->id)->attachments()->count());
    }

    public function test_project_from_template_gets_the_files(): void
    {
        $this->project->update(['project_type' => Project::TYPE_TEMPLATE]);
        $this->upload($this->owner)->assertOk();

        $project = Project::createFromTemplate($this->project, 'From template', $this->owner);

        $this->assertSame('plan.txt', $this->attachment($project)->original_filename);
    }

    public function test_template_zip_round_trip_keeps_the_files(): void
    {
        $this->upload($this->owner);
        $archive = new ProjectTemplateArchive();

        $zip = $archive->build($this->project);
        $imported = $archive->createProject($zip, 'Imported', $this->member);
        unlink($zip);

        $copy = $this->attachment($imported);
        $this->assertSame('plan.txt', $copy->original_filename);
        $this->assertSame('the plan', Storage::disk('private')->get($copy->file_path));
    }

    public function test_purging_the_owner_removes_the_files(): void
    {
        $this->upload($this->member);
        $path = $this->attachment($this->project)->file_path;

        $this->artisan('user:purge', ['email' => $this->owner->email, '--force' => true])->assertExitCode(0);

        Storage::disk('private')->assertMissing($path);
        $this->assertDatabaseCount('project_attachments', 0);
    }
}
