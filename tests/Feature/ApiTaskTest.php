<?php

namespace Tests\Feature;

use App\Enums\SystemType;
use App\Enums\TaskStatus;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Services\TaskAttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CreatesTaskTrackerFixtures;
use Tests\TestCase;

class ApiTaskTest extends TestCase
{
    use CreatesTaskTrackerFixtures;

    public function test_guest_cannot_list_tasks(): void
    {
        $this->getJson('/api/v1/tasks')->assertUnauthorized();
    }

    public function test_token_login_returns_bearer_token(): void
    {
        $dept = $this->createDepartment();
        $user = $this->createUserInDepartment($dept, 'Api Owner');

        $response = $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'password',
            'name' => 'test',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonStructure(['token', 'token_type', 'user']);

        $this->withToken($response->json('token'))
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', $user->email);
    }

    public function test_invalid_password_is_rejected(): void
    {
        $dept = $this->createDepartment();
        $user = $this->createUserInDepartment($dept, 'Api Owner');

        $this->postJson('/api/v1/auth/token', [
            'email' => $user->email,
            'password' => 'wrong',
        ])->assertUnprocessable();
    }

    public function test_deactivated_user_token_is_rejected(): void
    {
        $dept = $this->createDepartment();
        $user = $this->createUserInDepartment($dept, 'Api Owner');
        Sanctum::actingAs($user);
        $user->update(['is_active' => false]);

        $this->getJson('/api/v1/me')->assertForbidden();
    }

    public function test_list_and_show_respect_visibility_and_use_public_number(): void
    {
        $dept = $this->createDepartment();
        $other = $this->createDepartment('Other');
        $role = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $initiator = $this->createUserInDepartment($dept, 'Initiator', role: $role);
        $assignee = $this->createUserInDepartment($dept, 'Assignee', role: $role);
        $outsider = $this->createUserInDepartment($other, 'Outsider', role: $this->createRoleWithPermissions($this->defaultPermissions(), [$other->id]));
        $category = $this->createCategory();
        $task = $this->createTask($initiator, $assignee, $category, ['title' => 'Visible API task']);

        Sanctum::actingAs($assignee);
        $this->getJson('/api/v1/tasks')
            ->assertOk()
            ->assertJsonPath('data.0.number', $task->number)
            ->assertJsonPath('data.0.title', 'Visible API task');

        $this->getJson('/api/v1/tasks/'.$task->number)
            ->assertOk()
            ->assertJsonPath('data.number', $task->number)
            ->assertJsonPath('data.title', 'Visible API task');

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/tasks/'.$task->number)->assertNotFound();
    }

    public function test_create_comment_and_transition(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $initiator = $this->createUserInDepartment($dept, 'Initiator', role: $role);
        $assignee = $this->createUserInDepartment($dept, 'Assignee', role: $role);
        $category = $this->createCategory();

        Sanctum::actingAs($initiator);
        $created = $this->postJson('/api/v1/tasks', [
            'title' => 'API created task',
            'description' => 'Plain description',
            'department_id' => $dept->id,
            'category_id' => $category->id,
            'assignee_id' => $assignee->id,
            'priority' => 6,
        ])->assertCreated();

        $number = $created->json('data.number');
        $this->assertIsInt($number);

        Sanctum::actingAs($assignee);
        $this->postJson('/api/v1/tasks/'.$number.'/comments', [
            'body' => 'Working on it',
        ])->assertCreated()->assertJsonPath('data.body', 'Working on it');

        $this->postJson('/api/v1/tasks/'.$number.'/transition', [
            'status' => 'in_progress',
        ])->assertOk()->assertJsonPath('data.status', TaskStatus::InProgress->value);
    }

    public function test_upload_attachment_via_api(): void
    {
        Storage::fake('attachments');

        $dept = $this->createDepartment();
        $other = $this->createDepartment('Other');
        $role = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $initiator = $this->createUserInDepartment($dept, 'Initiator', role: $role);
        $assignee = $this->createUserInDepartment($dept, 'Assignee', role: $role);
        $outsider = $this->createUserInDepartment($other, 'Outsider', role: $this->createRoleWithPermissions($this->defaultPermissions(), [$other->id]));
        $task = $this->createTask($initiator, $assignee, $this->createCategory());
        $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        $this->postJson('/api/v1/tasks/'.$task->number.'/attachments', [
            'file' => UploadedFile::fake()->create('report.xlsx', 20, $xlsx),
        ])->assertUnauthorized();

        Sanctum::actingAs($assignee);
        $response = $this->post('/api/v1/tasks/'.$task->number.'/attachments', [
            'file' => UploadedFile::fake()->create('report.xlsx', 20, $xlsx),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.filename', 'report.xlsx')
            ->assertJsonPath('data.mime', $xlsx)
            ->assertJsonPath('data.comment_id', null);
        $id = $response->json('data.id');
        $this->assertStringEndsWith('/tasks/attachments/'.$id.'/download', $response->json('data.download_url'));

        $stored = TaskAttachment::query()->findOrFail($id);
        $this->assertSame($task->id, $stored->task_id);
        $this->assertSame($assignee->id, $stored->uploaded_by);
        Storage::disk('attachments')->assertExists($stored->path);

        $this->getJson('/api/v1/tasks/'.$task->number)
            ->assertOk()
            ->assertJsonPath('data.attachments.0.filename', 'report.xlsx')
            ->assertJsonPath('data.history.0.new', 'report.xlsx');

        $this->post('/api/v1/tasks/'.$task->number.'/attachments', [
            'file' => UploadedFile::fake()->create('run.sh', 1, 'application/x-sh'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->postJson('/api/v1/tasks/'.$task->number.'/attachments', [])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        Sanctum::actingAs($outsider);
        $this->post('/api/v1/tasks/'.$task->number.'/attachments', [
            'file' => UploadedFile::fake()->create('report.xlsx', 20, $xlsx),
        ], ['Accept' => 'application/json'])->assertNotFound();

        $this->assertSame(1, TaskAttachment::query()->where('task_id', $task->id)->count());
    }

    public function test_admin_can_filter_by_search(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $initiator = $this->createUserInDepartment($dept, 'Initiator', role: $role);
        $assignee = $this->createUserInDepartment($dept, 'Assignee', role: $role);
        $category = $this->createCategory();
        $this->createTask($initiator, $assignee, $category, ['title' => 'Alpha needle']);
        $this->createTask($initiator, $assignee, $category, ['title' => 'Other task']);

        $admin = User::factory()->create([
            'system_type' => SystemType::Admin,
            'email_verified_at' => now(),
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/tasks?q=needle')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Alpha needle');
    }

    public function test_artisan_issues_api_token(): void
    {
        $dept = $this->createDepartment();
        $user = $this->createUserInDepartment($dept, 'Token User');

        $this->artisan('tasktracker:issue-api-token', ['email' => $user->email, '--name' => 'test'])
            ->expectsOutputToContain('Token created')
            ->assertSuccessful();

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }

    public function test_attachment_download_returns_image_and_hides_from_outsider(): void
    {
        Storage::fake('attachments');

        $dept = $this->createDepartment();
        $other = $this->createDepartment('Other');
        $role = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $initiator = $this->createUserInDepartment($dept, 'Initiator', role: $role);
        $assignee = $this->createUserInDepartment($dept, 'Assignee', role: $role);
        $outsider = $this->createUserInDepartment(
            $other,
            'Outsider',
            role: $this->createRoleWithPermissions($this->defaultPermissions(), [$other->id]),
        );
        $task = $this->createTask($initiator, $assignee, $this->createCategory());
        $attachment = app(TaskAttachmentService::class)->store(
            $task,
            $initiator,
            UploadedFile::fake()->image('shot.png', 10, 10),
        );

        Sanctum::actingAs($assignee);
        $this->getJson('/api/v1/tasks/'.$task->number)
            ->assertOk()
            ->assertJsonPath('data.attachments.0.id', $attachment->id)
            ->assertJsonPath('data.attachments.0.is_image', true);

        $this->get('/api/v1/tasks/'.$task->number.'/attachments/'.$attachment->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        Sanctum::actingAs($outsider);
        $this->get('/api/v1/tasks/'.$task->number.'/attachments/'.$attachment->id)
            ->assertNotFound();
    }
}
