<?php

namespace Tests\Feature;

use App\Enums\SystemType;
use App\Enums\TaskStatus;
use App\Jobs\AnalyzeMeeting;
use App\Models\AuditLog;
use App\Models\Meeting;
use App\Models\MeetingTaskDraft;
use App\Models\Task;
use App\Models\User;
use App\Services\Meetings\FirefliesClient;
use App\Services\Meetings\MeetingImporter;
use App\Services\Meetings\MeetingPeople;
use App\Services\Meetings\MeetingTaskCreator;
use App\Services\Meetings\MeetingTaskExtractor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Support\CreatesTaskTrackerFixtures;
use Tests\TestCase;

class MeetingsTest extends TestCase
{
    use CreatesTaskTrackerFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        // Real keys in a developer's .env must never reach the tests.
        config(['services.fireflies.api_key' => null, 'services.fireflies.extra_api_keys' => null, 'services.openai.api_key' => null]);
    }

    private function meeting(array $overrides = []): Meeting
    {
        return Meeting::query()->create(array_merge([
            'fireflies_id' => 'ff-'.uniqid(),
            'title' => 'Weekly',
            'started_at' => '2026-11-05 12:30:00',
            'duration_minutes' => 60,
            'organizer_email' => 'organizer@tcsavant.com',
            'attendees' => [
                ['email' => 'organizer@tcsavant.com', 'name' => null],
                ['email' => 'sergey.salamaha@tcsavant.com', 'name' => null],
            ],
            'sentences' => [
                ['start' => 10, 'end' => 12, 'speaker' => 'Natalia Svitenko', 'text' => 'Сергей, подготовьте отчёт.'],
                ['start' => 20, 'end' => 22, 'speaker' => 'Сергій Саламаха', 'text' => 'Сделаю до пятницы.'],
                ['start' => 30, 'end' => 32, 'speaker' => 'Борис Буянов', 'text' => 'Добавьте ветку без проверки.'],
            ],
        ], $overrides));
    }

    public function test_names_match_across_scripts_and_spellings(): void
    {
        $dept = $this->createDepartment();
        $natalia = $this->createUserInDepartment($dept, 'Свитенко Наталья');
        $yulia = $this->createUserInDepartment($dept, 'Юлия Станиславовна Васильева');
        $sergey = $this->createUserInDepartment($dept, 'Саламаха Сергей Васильевич');
        $pavel = $this->createUserInDepartment($dept, 'Павел Бондарчук');

        $people = app(MeetingPeople::class);

        $this->assertSame($natalia->id, $people->resolve(null, 'Natalia Svitenko')['user']?->id);
        $this->assertSame($yulia->id, $people->resolve(null, 'Yuliia Vasylieva')['user']?->id);
        $this->assertSame($sergey->id, $people->resolve(null, 'Сергій Саламаха')['user']?->id);
        $this->assertSame($pavel->id, $people->resolve(null, 'Pavlo Bondarchuk')['user']?->id);
        $this->assertNull($people->resolve(null, 'Борис Буянов')['user']);
        // A bare first name is not enough to guess.
        $this->assertNull($people->resolve(null, 'Наталья')['user']);
    }

    public function test_alias_set_by_hand_wins_and_can_mark_external(): void
    {
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $alina = $this->createUserInDepartment($dept, 'Алина Бондар');
        $people = app(MeetingPeople::class);

        $this->assertNull($people->resolve('bondar.alina22@gmail.com', null)['user']);

        $people->remember('Bondar.Alina22@gmail.com', $alina->id, false, $admin);
        $people->remember('Борис Буянов', null, true, $admin);

        $this->assertSame($alina->id, $people->resolve('bondar.alina22@gmail.com', null)['user']?->id);
        $this->assertTrue($people->resolve(null, 'Буянов Борис')['external']);
    }

    public function test_assignment_rule(): void
    {
        $dept = $this->createDepartment();
        $named = $this->createUserInDepartment($dept, 'Named');
        $speaker = $this->createUserInDepartment($dept, 'Speaker');
        $organizer = $this->createUserInDepartment($dept, 'Organizer');
        $extractor = app(MeetingTaskExtractor::class);

        // Named and present → named.
        $this->assertSame([$named->id, 'named'], $this->ids($extractor->decide($named, 'Named', $speaker, $organizer, [$named->id, $speaker->id])));
        // Named but absent → whoever said it.
        $this->assertSame([$speaker->id, 'absent_speaker'], $this->ids($extractor->decide($named, 'Named', $speaker, $organizer, [$speaker->id])));
        // Named somebody we do not know → whoever said it.
        $this->assertSame([$speaker->id, 'absent_speaker'], $this->ids($extractor->decide(null, 'Максим', $speaker, $organizer, [$speaker->id])));
        // Nobody named → whoever said it.
        $this->assertSame([$speaker->id, 'speaker'], $this->ids($extractor->decide(null, null, $speaker, $organizer, [$speaker->id])));
        // Said by an outsider → organizer.
        $this->assertSame([$organizer->id, 'organizer'], $this->ids($extractor->decide(null, 'Максим', null, $organizer, [])));
        $this->assertSame([null, 'unassigned'], $this->ids($extractor->decide(null, null, null, null, [])));
    }

    public function test_analysis_turns_model_answer_into_drafts_with_the_rule_applied(): void
    {
        config(['services.openai.api_key' => 'test', 'services.openai.meeting_model' => 'test-model']);
        $dept = $this->createDepartment();
        $organizer = $this->createUserInDepartment($dept, 'Свитенко Наталья');
        $organizer->update(['email' => 'organizer@tcsavant.com']);
        $sergey = $this->createUserInDepartment($dept, 'Саламаха Сергей');
        $sergey->update(['email' => 'sergey.salamaha@tcsavant.com']);
        $absent = $this->createUserInDepartment($dept, 'Absent Person');
        $meeting = $this->meeting();

        $answer = [
            'speakers' => [
                ['speaker' => 'Борис Буянов', 'user_id' => null, 'external' => true],
                ['speaker' => 'Сергій Саламаха', 'user_id' => $sergey->id, 'external' => false],
            ],
            'tasks' => [
                ['title' => 'Подготовить отчёт', 'details' => 'Отчёт по продажам.', 'assignee_name' => 'Сергей', 'assignee_user_id' => $sergey->id, 'speaker' => 'Natalia Svitenko', 'deadline' => '2026-11-06', 'deadline_phrase' => 'до пятницы', 'quote' => 'Сергей, подготовьте отчёт.', 'start_seconds' => 10],
                ['title' => 'Позвонить партнёру', 'details' => '', 'assignee_name' => 'Absent', 'assignee_user_id' => $absent->id, 'speaker' => 'Сергій Саламаха', 'deadline' => 'не дата', 'deadline_phrase' => null, 'quote' => 'Сделаю.', 'start_seconds' => 20],
                ['title' => 'Добавить ветку', 'details' => '', 'assignee_name' => 'Максим', 'assignee_user_id' => 999999, 'speaker' => 'Борис Буянов', 'deadline' => null, 'deadline_phrase' => null, 'quote' => 'Добавьте ветку без проверки.', 'start_seconds' => 30],
            ],
        ];
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]])]);

        $this->assertSame(3, app(MeetingTaskExtractor::class)->analyze($meeting));

        $drafts = $meeting->drafts()->get();
        $this->assertSame([$sergey->id, 'named', '2026-11-06'], [$drafts[0]->assignee_id, $drafts[0]->assignment_reason, $drafts[0]->deadline->toDateString()]);
        $this->assertSame([$sergey->id, 'absent_speaker', null], [$drafts[1]->assignee_id, $drafts[1]->assignment_reason, $drafts[1]->deadline]);
        $this->assertSame($absent->id, $drafts[1]->mentioned_user_id);
        $this->assertSame([$organizer->id, 'organizer'], [$drafts[2]->assignee_id, $drafts[2]->assignment_reason]);
        $this->assertSame('test-model', $meeting->fresh()->analysis_model);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/chat/completions')
            && $request['response_format']['type'] === 'json_schema'
            && str_contains($request['messages'][1]['content'], '[20] Сергій Саламаха: Сделаю до пятницы.'));
    }

    public function test_template_rules_are_applied_in_code(): void
    {
        config(['services.openai.api_key' => 'test']);
        $dept = $this->createDepartment();
        $speaker = $this->createUserInDepartment($dept, 'Васильева Юлия');
        $meeting = $this->meeting();
        $answer = [
            'speakers' => [['speaker' => 'Natalia Svitenko', 'user_id' => $speaker->id, 'external' => false]],
            'tasks' => [
                // Urgent → 9; a date without a phrase said in the meeting is dropped; title tidied up.
                ['title' => ' «оценить сроки клона edu для Auvenda.» ', 'action' => 'Посчитать сроки и бюджет.', 'result' => 'Результат: письменная оценка.', 'urgent' => true, 'assignee_name' => null, 'assignee_user_id' => null, 'speaker' => 'Natalia Svitenko', 'deadline' => '2026-11-23', 'deadline_phrase' => null, 'quote' => '«Павел, посмотрите технически»', 'start_seconds' => 1498],
                // Not urgent → 6; the said date stays.
                ['title' => 'Проверить цены на карточках курсов', 'action' => 'Сверить цены.', 'result' => 'Цены совпадают с прайсом.', 'urgent' => false, 'assignee_name' => null, 'assignee_user_id' => null, 'speaker' => 'Natalia Svitenko', 'deadline' => '2026-11-20', 'deadline_phrase' => 'до пятницы', 'quote' => 'Проверю цены', 'start_seconds' => 5],
            ],
        ];
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]]])]);

        app(MeetingTaskExtractor::class)->analyze($meeting);

        [$first, $second] = $meeting->drafts()->orderBy('sort_order')->get()->all();
        $this->assertSame(['Оценить сроки клона edu для Auvenda', 'Посчитать сроки и бюджет.', 'Письменная оценка.', 9, null, 'Павел, посмотрите технически'],
            [$first->title, $first->description, $first->result, $first->priority, $first->deadline, $first->quote]);
        $this->assertSame([6, '2026-11-20'], [$second->priority, $second->deadline->toDateString()]);

        Http::assertSent(fn ($request) => in_array('urgent', $request['response_format']['json_schema']['schema']['properties']['tasks']['items']['required'], true)
            && str_contains($request['messages'][0]['content'], 'Не хватает хотя бы одного условия'));
    }

    public function test_task_from_a_draft_follows_the_three_line_template(): void
    {
        $dept = $this->createDepartment('Sales');
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $speaker = $this->createUserInDepartment($dept, 'Юлия Васильева');
        $assignee = $this->createUserInDepartment($dept, 'Павел Бондарчук');
        $category = $this->createCategory();
        $meeting = $this->meeting();
        $draft = MeetingTaskDraft::query()->create([
            'meeting_id' => $meeting->id,
            'title' => 'Оценить сроки и стоимость клона edu для Auvenda',
            'description' => 'Посмотреть, как технически сделать копию edu.tcsavant.com, и посчитать сроки и бюджет.',
            'result' => 'Письменная оценка — способ реализации, сроки, стоимость.',
            'priority' => 9,
            'assignee_id' => $assignee->id,
            'assignment_reason' => 'named',
            'speaker_name' => 'Yuliia Vasylieva',
            'speaker_user_id' => $speaker->id,
            'quote' => 'Павел, посмотрите технически, по времени, по деньгам',
            'start_seconds' => 1498,
        ]);

        $task = app(MeetingTaskCreator::class)->create($admin, $draft, $category->id);

        $this->assertSame(9, (int) $task->priority);
        $this->assertNull($task->deadline);
        $this->assertStringContainsString('<p>Посмотреть, как технически', $task->description);
        $this->assertStringContainsString('<strong>Результат:</strong> Письменная оценка', $task->description);
        $this->assertStringContainsString('«Павел, посмотрите технически, по времени, по деньгам» — Юлия Васильева, 24:58', $task->description);
        $this->assertSame(6, (int) MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'x', 'assignment_reason' => 'named'])->fresh()->priority);
    }

    public function test_side_window_edits_and_creates_one_draft(): void
    {
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $doer = $this->createUserInDepartment($dept, 'Doer');
        $meeting = $this->meeting(['analyzed_at' => now()]);
        $one = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Первая', 'assignment_reason' => 'named', 'assignee_id' => $doer->id]);
        $two = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Вторая', 'assignment_reason' => 'named', 'assignee_id' => $doer->id]);

        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->set('categoryId', $this->createCategory()->id)
            ->call('peek', $one->id)
            ->assertSee('data-ui="draft-sheet"', false)
            ->call('setDescription', $one->id, '  Сделать отчёт.  ')
            ->call('setResult', $one->id, 'Отчёт у руководителя.')
            ->call('setPriority', $one->id, '9')
            ->call('createOne', $one->id)
            ->assertSet('selected', [$two->id])
            ->call('closePeek')
            ->assertDontSee('data-ui="draft-sheet"', false);

        $task = Task::query()->sole();
        $this->assertSame([9, 'Первая'], [(int) $task->priority, $task->title]);
        $this->assertStringContainsString('Отчёт у руководителя.', $task->description);
        $this->assertSame(MeetingTaskDraft::STATUS_DRAFT, $two->fresh()->status);
    }

    public function test_reanalysis_keeps_drafts_that_already_became_tasks(): void
    {
        config(['services.openai.api_key' => 'test']);
        $meeting = $this->meeting();
        $kept = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Done', 'assignment_reason' => 'named', 'status' => 'created']);
        MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Old', 'assignment_reason' => 'named']);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['speakers' => [], 'tasks' => []])]]]])]);

        app(MeetingTaskExtractor::class)->analyze($meeting);

        $this->assertSame([$kept->id], $meeting->drafts()->pluck('id')->all());
    }

    public function test_failed_analysis_is_recorded(): void
    {
        config(['services.openai.api_key' => 'test']);
        $meeting = $this->meeting();
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'You have no credits remaining.']], 429)]);

        try {
            app(MeetingTaskExtractor::class)->analyze($meeting);
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no credits', $e->getMessage());
        }

        $this->assertStringContainsString('no credits', (string) $meeting->fresh()->analysis_error);
        $this->assertNull($meeting->fresh()->analyzed_at);
    }

    public function test_confirmed_draft_becomes_a_task_with_quote_links_and_absent_person_as_watcher(): void
    {
        $dept = $this->createDepartment('Sales');
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $speaker = $this->createUserInDepartment($dept, 'Speaker');
        $absent = $this->createUserInDepartment($dept, 'Absent');
        $category = $this->createCategory();
        $meeting = $this->meeting();
        $draft = MeetingTaskDraft::query()->create([
            'meeting_id' => $meeting->id,
            'title' => 'Позвонить партнёру',
            'description' => 'Контекст <b>с тегом</b>',
            'assignee_id' => $speaker->id,
            'assignment_reason' => 'absent_speaker',
            'mentioned_name' => 'Absent',
            'mentioned_user_id' => $absent->id,
            'speaker_name' => 'Speaker',
            'deadline' => '2026-11-12',
            'deadline_phrase' => 'в четверг',
            'quote' => 'Позвоню партнёру.',
            'start_seconds' => 441.29,
        ]);

        $task = app(MeetingTaskCreator::class)->create($admin, $draft, $category->id);

        $this->assertSame($speaker->id, $task->assignee_id);
        $this->assertSame('2026-11-12', $task->deadline->toDateString());
        $this->assertStringContainsString('Позвоню партнёру.', $task->description);
        $this->assertStringContainsString('&lt;b&gt;', $task->description);
        $this->assertStringContainsString('app.fireflies.ai/view/'.$meeting->fireflies_id.'?t=441.29', $task->description);
        $this->assertStringContainsString(route('meetings.show', $meeting), $task->description);
        $this->assertTrue($task->watchers()->whereKey($absent->id)->exists());
        $this->assertSame(['created', $task->id], [$draft->fresh()->status, $draft->fresh()->task_id]);

        // A second confirmation does not make a second task.
        $refused = false;
        try {
            app(MeetingTaskCreator::class)->create($admin, $draft->fresh(), $category->id);
        } catch (ValidationException) {
            $refused = true;
        }
        $this->assertTrue($refused);
        $this->assertSame(1, Task::query()->count());
    }

    public function test_meetings_are_visible_only_to_participants_and_admins(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $role);
        $stranger = $this->createUserInDepartment($dept, 'Stranger', role: $role);
        $meeting = $this->meeting(['title' => 'Секретная встреча']);

        $this->actingAs($admin)->get('/meetings')->assertOk()->assertSee('Секретная встреча');
        $this->actingAs($participant)->get('/meetings')->assertOk()->assertSee('Секретная встреча');
        $this->actingAs($stranger)->get('/meetings')->assertOk()->assertDontSee('Секретная встреча');

        $this->actingAs($participant)->get('/meetings/'.$meeting->id.'?tab=transcript')->assertOk()->assertSee('Сделаю до пятницы.', false);
        $this->actingAs($stranger)->get('/meetings/'.$meeting->id)->assertForbidden();
    }

    public function test_meetings_tab_needs_the_view_meetings_permission(): void
    {
        $dept = $this->createDepartment();
        $without = $this->createRoleWithPermissions($this->defaultPermissions(), [$dept->id]);
        $with = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        // Took part in the meeting, but the role does not open the tab.
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $without);
        $allowed = $this->createUserInDepartment($dept, 'Allowed', role: $with);
        $noRole = $this->createUserInDepartment($dept, 'No Role');
        $meeting = $this->meeting();

        $this->actingAs($participant)->get('/meetings')->assertForbidden();
        $this->actingAs($participant)->get('/meetings/'.$meeting->id)->assertForbidden();
        $this->actingAs($participant)->get('/tasks')->assertOk()->assertDontSee(route('meetings.index'), false);
        $this->actingAs($noRole)->get('/meetings')->assertForbidden();

        $this->actingAs($admin)->get('/tasks')->assertOk()->assertSee(route('meetings.index'), false);
        $this->actingAs($allowed)->get('/tasks')->assertOk()->assertSee(route('meetings.index'), false);
        $this->actingAs($allowed)->get('/meetings')->assertOk();
        // The tab is open, but this meeting is not theirs.
        $this->actingAs($allowed)->get('/meetings/'.$meeting->id)->assertForbidden();

        // Granting the permission to the role opens the participant's own meeting.
        $without->syncPermissions([...$this->defaultPermissions(), 'view_meetings']);
        $this->actingAs($participant->fresh())->get('/meetings/'.$meeting->id)->assertOk();
    }

    public function test_admin_restricts_access_per_meeting(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $role);
        $guest = $this->createUserInDepartment($dept, 'Guest', role: $role);
        $meeting = $this->meeting(['title' => 'Секретная встреча']);
        $url = '/meetings/'.$meeting->id;

        // Default: participants see it, others do not.
        $this->actingAs($participant)->get($url)->assertOk();
        $this->actingAs($guest)->get($url)->assertForbidden();

        $page = Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting]);

        // Letting a person in by hand.
        $this->actingAs($admin);
        $page->call('addViewer', (string) $guest->id);
        $this->actingAs($guest)->get($url)->assertOk();
        $this->actingAs($guest)->get('/meetings')->assertSee('Секретная встреча');

        // Only the selected: the participant loses access, the guest keeps it.
        $this->actingAs($admin);
        $page->call('setAccessMode', 'selected');
        $this->actingAs($participant)->get($url)->assertForbidden();
        $this->actingAs($participant)->get('/meetings')->assertDontSee('Секретная встреча');
        $this->actingAs($guest)->get($url)->assertOk();

        // Admins only: nobody else, the admin still does.
        $this->actingAs($admin);
        $page->call('setAccessMode', 'admins');
        $this->actingAs($guest)->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('data-ui="meeting-access"', false);

        // Back to participants, guest removed.
        $this->actingAs($admin);
        $page->call('setAccessMode', 'participants')->call('removeViewer', $guest->id);
        $this->actingAs($participant)->get($url)->assertOk();
        $this->actingAs($guest)->get($url)->assertForbidden();

        $this->assertSame(3, AuditLog::query()->where('action', 'meeting.access_changed')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'meeting.viewer_added')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'meeting.viewer_removed')->count());

        // Unknown mode is ignored.
        $this->actingAs($admin);
        $page->call('setAccessMode', 'everyone');
        $this->assertSame('participants', $meeting->fresh()->access_mode);
    }

    public function test_only_admin_changes_access_and_others_do_not_see_the_access_card(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $role);
        $guest = $this->createUserInDepartment($dept, 'Guest', role: $role);
        $meeting = $this->meeting();

        $this->actingAs($participant)->get('/meetings/'.$meeting->id)->assertOk()->assertDontSee('data-ui="meeting-access"', false);

        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])->call('setAccessMode', 'admins')->assertForbidden();
        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])->call('addViewer', (string) $guest->id)->assertForbidden();

        $this->assertSame('participants', $meeting->fresh()->access_mode);
        $this->assertSame(0, $meeting->viewers()->count());
    }

    public function test_only_admin_maps_people_and_mapping_reassigns_open_drafts(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $role);
        $boris = $this->createUserInDepartment($dept, 'Somebody Else');
        $meeting = $this->meeting();
        $draft = MeetingTaskDraft::query()->create([
            'meeting_id' => $meeting->id, 'title' => 'Ветка', 'assignment_reason' => 'unassigned', 'speaker_name' => 'Борис Буянов',
        ]);
        $index = collect(app(MeetingPeople::class)->participants($meeting))->search(fn ($p) => $p['speaker'] === 'Борис Буянов');

        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])
            ->call('mapPerson', $index, (string) $boris->id)
            ->assertForbidden();

        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->call('mapPerson', $index, (string) $boris->id);

        $this->assertSame([$boris->id, 'speaker'], [$draft->fresh()->assignee_id, $draft->fresh()->assignment_reason]);
    }

    public function test_analysis_runs_after_the_response_and_the_page_picks_up_the_result(): void
    {
        config(['services.openai.api_key' => 'test']);
        Bus::fake();
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $meeting = $this->meeting();

        $page = Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])->call('analyze');

        Bus::assertDispatchedAfterResponse(AnalyzeMeeting::class, fn ($job) => $job->meetingId === $meeting->id);
        $this->assertTrue($meeting->fresh()->isBeingAnalyzed());
        $page->assertSee(__('meetings.analyzing'));

        // A second press while it runs does not start another run.
        $page->call('analyze');
        Bus::assertDispatchedAfterResponseTimes(AnalyzeMeeting::class, 1);

        // The job does the work and clears the flag; the poll shows the result.
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['speakers' => [], 'tasks' => [
            ['title' => 'Сделать отчёт', 'details' => '', 'assignee_name' => null, 'assignee_user_id' => null, 'speaker' => 'Natalia Svitenko', 'deadline' => null, 'deadline_phrase' => null, 'quote' => 'q', 'start_seconds' => 1],
        ]])]]]])]);
        (new AnalyzeMeeting($meeting->id))->handle(app(MeetingTaskExtractor::class));
        $this->assertNull($meeting->fresh()->analysis_started_at);

        $page->call('checkAnalysis')->assertSee('Сделать отчёт');
    }

    public function test_failed_background_analysis_clears_the_flag_and_shows_the_error(): void
    {
        config(['services.openai.api_key' => 'test']);
        $meeting = $this->meeting(['analysis_started_at' => now()]);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'no credits']], 429)]);

        (new AnalyzeMeeting($meeting->id))->handle(app(MeetingTaskExtractor::class));

        $this->assertNull($meeting->fresh()->analysis_started_at);
        $this->assertStringContainsString('no credits', (string) $meeting->fresh()->analysis_error);
        // A run that hung for more than 10 minutes no longer blocks the button.
        $this->assertFalse(Meeting::query()->create(['fireflies_id' => 'old', 'title' => 'x', 'started_at' => now(), 'analysis_started_at' => now()->subMinutes(11)])->isBeingAnalyzed());
    }

    /** Fireflies GraphQL stub: the list call and one-transcript calls, counted. */
    private function fakeFireflies(array $ids, array &$fetched, ?string &$summary = 'Коротко'): void
    {
        config(['services.fireflies.api_key' => 'test']);
        Http::fake(['api.fireflies.ai/*' => function ($request) use ($ids, &$fetched, &$summary) {
            if (str_contains($request['query'], 'transcripts(')) {
                return Http::response(['data' => ['transcripts' => array_map(fn ($id) => ['id' => $id, 'title' => $id, 'date' => 1], $ids)]]);
            }
            $id = $request['variables']['id'];
            $fetched[] = $id;
            // One hour apart: different meetings of the same organizer are not copies of each other.
            $hoursAgo = 1 + (int) array_search($id, $ids, true);

            return Http::response(['data' => ['transcript' => [
                'id' => $id, 'title' => 'Meeting '.$id, 'date' => now()->subHours($hoursAgo)->getTimestampMs(), 'duration' => 30,
                'organizer_email' => 'assistant@tcsavant.com', 'meeting_link' => null,
                'meeting_attendees' => [], 'sentences' => [['speaker_name' => 'A', 'text' => 'Привет', 'start_time' => 1, 'end_time' => 2]],
                'summary' => ['keywords' => [], 'action_items' => null, 'overview' => null, 'short_summary' => $summary],
            ]]]);
        }]);
    }

    public function test_scheduled_import_fetches_only_new_meetings(): void
    {
        $fetched = [];
        $this->meeting(['fireflies_id' => 'old', 'summary' => 'Готово']);
        $this->fakeFireflies(['new-1', 'old', 'new-2'], $fetched);

        $this->artisan('meetings:import --limit=10 --new-only')
            ->expectsOutput('New meetings: 2')
            ->assertSuccessful();

        $this->assertSame(['new-1', 'new-2'], $fetched);
        $this->assertSame(3, Meeting::query()->count());

        // Next run: nothing new, nothing fetched, nothing printed.
        $fetched = [];
        $this->artisan('meetings:import --limit=10 --new-only')->doesntExpectOutputToContain('New meetings')->assertSuccessful();
        $this->assertSame([], $fetched);
    }

    public function test_fresh_meeting_without_summary_is_fetched_again_until_fireflies_finishes(): void
    {
        $fetched = [];
        $summary = null;
        $this->fakeFireflies(['fresh'], $fetched, $summary);
        $this->artisan('meetings:import --new-only')->assertSuccessful();
        $this->assertNull(Meeting::query()->where('fireflies_id', 'fresh')->value('summary'));

        $summary = 'Теперь готово';
        $this->artisan('meetings:import --new-only')->assertSuccessful();
        $this->assertSame('Теперь готово', Meeting::query()->where('fireflies_id', 'fresh')->value('summary'));
        $this->assertSame(['fresh', 'fresh'], $fetched);

        // An old meeting with no summary is not fetched forever.
        Meeting::query()->where('fireflies_id', 'fresh')->update(['summary' => null, 'started_at' => now()->subDays(5)]);
        $fetched = [];
        $this->artisan('meetings:import --new-only')->assertSuccessful();
        $this->assertSame([], $fetched);
    }

    public function test_scheduled_import_without_a_key_does_nothing(): void
    {
        config(['services.fireflies.api_key' => null]);
        Http::fake();

        $this->artisan('meetings:import --new-only')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_scheduled_import_fails_loudly_when_fireflies_is_down(): void
    {
        config(['services.fireflies.api_key' => 'test']);
        Http::fake(['api.fireflies.ai/*' => Http::response(['errors' => [['message' => 'Too many requests']]], 429)]);

        $this->artisan('meetings:import --new-only')->expectsOutputToContain('Too many requests')->assertFailed();
    }

    public function test_meetings_are_collected_over_several_keys_without_duplicates(): void
    {
        config(['services.fireflies.api_key' => 'max', 'services.fireflies.extra_api_keys' => ' natalia , max ,']);
        $calls = [];
        Http::fake(['api.fireflies.ai/*' => function ($request) use (&$calls) {
            $key = substr($request->header('Authorization')[0], 7);
            if (str_contains($request['query'], 'transcripts(')) {
                $calls[] = "list:{$key}";
                $ids = $key === 'max' ? [['shared', 2]] : [['shared', 2], ['only-natalia', 3]];

                return Http::response(['data' => ['transcripts' => array_map(fn ($r) => ['id' => $r[0], 'title' => $r[0], 'date' => $r[1]], $ids)]]);
            }
            $id = $request['variables']['id'];
            $calls[] = "get:{$id}:{$key}";

            return Http::response(['data' => ['transcript' => [
                'id' => $id, 'title' => $id, 'date' => now()->getTimestampMs(), 'duration' => 10, 'organizer_email' => null, 'meeting_link' => null,
                'meeting_attendees' => [], 'sentences' => [], 'summary' => ['short_summary' => 'ok'],
            ]]]);
        }]);

        $this->assertSame(['max', 'natalia'], app(FirefliesClient::class)->keys());
        $this->artisan('meetings:import --new-only')->expectsOutput('New meetings: 2')->assertSuccessful();

        // Newest first, each meeting fetched once, with the key that listed it.
        $this->assertSame(['list:max', 'list:natalia', 'get:only-natalia:natalia', 'get:shared:max'], $calls);
        $this->assertSame(2, Meeting::query()->count());
    }

    public function test_one_failing_key_does_not_stop_the_others(): void
    {
        config(['services.fireflies.api_key' => 'revoked', 'services.fireflies.extra_api_keys' => 'natalia']);
        Http::fake(['api.fireflies.ai/*' => function ($request) {
            $key = substr($request->header('Authorization')[0], 7);
            if ($key === 'revoked') {
                return Http::response(['errors' => [['message' => 'Invalid API key']]], 401);
            }
            if (str_contains($request['query'], 'transcripts(')) {
                return Http::response(['data' => ['transcripts' => [['id' => 'n1', 'title' => 'n1', 'date' => 1]]]]);
            }

            return Http::response(['data' => ['transcript' => [
                'id' => 'n1', 'title' => 'n1', 'date' => now()->getTimestampMs(), 'duration' => 10, 'organizer_email' => null, 'meeting_link' => null,
                'meeting_attendees' => [], 'sentences' => [], 'summary' => ['short_summary' => 'ok'],
            ]]]);
        }]);

        $this->artisan('meetings:import --new-only')->expectsOutput('New meetings: 1')->assertSuccessful();
    }

    public function test_new_meetings_are_drafted_automatically_but_old_ones_are_left_to_the_button(): void
    {
        config(['services.openai.api_key' => 'test']);
        $fetched = [];
        $summary = 'ok';
        $this->fakeFireflies(['fresh'], $fetched, $summary);
        // Imported yesterday and never analysed: stays on the button.
        $old = $this->meeting(['fireflies_id' => 'old', 'summary' => 'ok']);
        Meeting::query()->whereKey($old->id)->update(['created_at' => now()->subDay()]);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['speakers' => [], 'tasks' => [
            ['title' => 'Сделать отчёт', 'details' => '', 'assignee_name' => null, 'assignee_user_id' => null, 'speaker' => 'A', 'deadline' => null, 'deadline_phrase' => null, 'quote' => 'q', 'start_seconds' => 1],
        ]])]]]])]);

        $this->artisan('meetings:import --new-only --analyze-new')
            ->expectsOutput('New meetings: 1')
            ->expectsOutputToContain('Analysed: Meeting fresh → 1 drafts')
            ->assertSuccessful();

        $fresh = Meeting::query()->where('fireflies_id', 'fresh')->first();
        $this->assertNotNull($fresh->analyzed_at);
        $this->assertNull($fresh->analysis_started_at);
        $this->assertSame(1, $fresh->drafts()->count());
        $this->assertNull($old->fresh()->analyzed_at);
        // Drafts only: nothing becomes a task by itself.
        $this->assertSame(0, Task::query()->count());
        Http::assertSentCount(3); // Fireflies list + transcript + one OpenAI call

        // The next run does not analyse it again.
        $this->artisan('meetings:import --new-only --analyze-new')->doesntExpectOutputToContain('Analysed')->assertSuccessful();
    }

    public function test_failed_automatic_analysis_is_retried_only_while_the_meeting_is_fresh(): void
    {
        config(['services.openai.api_key' => 'test']);
        $fetched = [];
        $summary = 'ok';
        $this->fakeFireflies(['fresh'], $fetched, $summary);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'no credits']], 429)]);

        $this->artisan('meetings:import --new-only --analyze-new')->expectsOutputToContain('Analysis failed: Meeting fresh: OpenAI: no credits')->assertSuccessful();
        $this->artisan('meetings:import --new-only --analyze-new')->expectsOutputToContain('Analysis failed')->assertSuccessful();

        Meeting::query()->where('fireflies_id', 'fresh')->update(['created_at' => now()->subHours(4)]);
        $this->artisan('meetings:import --new-only --analyze-new')->doesntExpectOutputToContain('Analysis')->assertSuccessful();
        $this->assertNull(Meeting::query()->where('fireflies_id', 'fresh')->value('analysis_started_at'));
    }

    public function test_import_is_scheduled_hourly_on_weekdays(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'meetings:import'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('--new-only', $event->command);
        $this->assertStringContainsString('--analyze-new', $event->command);
        $this->assertSame('5 * * * 1-5', $event->expression);
        $this->assertTrue($event->runInBackground);
    }

    public function test_import_copies_a_fireflies_meeting_and_is_idempotent(): void
    {
        config(['services.fireflies.api_key' => 'test']);
        Http::fake(['api.fireflies.ai/*' => Http::response(['data' => ['transcript' => [
            'id' => 'ff-1', 'title' => 'Weekly', 'date' => 1762338600000, 'duration' => 107.06,
            'organizer_email' => 'assistant@tcsavant.com', 'meeting_link' => 'https://meet.google.com/x',
            'meeting_attendees' => [['displayName' => null, 'email' => 'rop@tcsavant.com', 'name' => null]],
            'sentences' => [['speaker_name' => 'Сергій Саламаха', 'text' => 'Добрый день', 'start_time' => 1.5, 'end_time' => 2.5], ['speaker_name' => 'X', 'text' => ' ', 'start_time' => 3, 'end_time' => 4]],
            'summary' => ['keywords' => ['Продажи'], 'action_items' => '**Сергій**', 'overview' => '- **x**', 'short_summary' => 'Коротко'],
        ]]])]);

        $importer = app(MeetingImporter::class);
        $importer->import('ff-1');
        $meeting = $importer->import('ff-1');

        $this->assertSame(1, Meeting::query()->count());
        $this->assertSame('Коротко', $meeting->summary);
        $this->assertSame(107, $meeting->duration_minutes);
        $this->assertCount(1, $meeting->sentences);
        // 2025-11-05 10:30 UTC is 12:30 in Kyiv.
        $this->assertSame('12:30', $meeting->fresh()->started_at->timezone('Europe/Kyiv')->format('H:i'));
    }

    /** @param array{0: ?User, 1: string} $pair */
    private function ids(array $pair): array
    {
        return [$pair[0]?->id, $pair[1]];
    }

    public function test_item_is_ticked_done_without_a_task_and_can_be_unticked(): void
    {
        $dept = $this->createDepartment();
        $role = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $role);
        $meeting = $this->meeting(['analyzed_at' => now()]);
        $draft = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Поправить подпись в письме', 'assignment_reason' => 'named']);

        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertDontSee('data-ui="draft-sheet"', false)
            ->call('peek', $draft->id)
            ->assertSee('data-ui="draft-mark-done"', false)
            ->call('markDone', $draft->id)
            ->assertSet('selected', [])
            ->assertSee('Сделано — Sergey Salamaha', false)
            ->assertSee('Сделано 1 из 1');

        $draft->refresh();
        $this->assertSame([MeetingTaskDraft::STATUS_DONE, $participant->id, null], [$draft->status, $draft->done_by, $draft->task_id]);
        $this->assertNotNull($draft->done_at);
        $this->assertTrue(AuditLog::query()->where('action', 'meeting.item_done')->where('actor_id', $participant->id)->exists());
        $this->assertSame(0, Task::query()->count());

        $this->actingAs($participant)->get('/meetings')->assertSee('сделано: 1');

        // A done item can no longer become a tracker task.
        $refused = false;
        try {
            app(MeetingTaskCreator::class)->create($participant, $draft, $this->createCategory()->id);
        } catch (ValidationException) {
            $refused = true;
        }
        $this->assertTrue($refused);

        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])
            ->call('undoDone', $draft->id);
        $draft->refresh();
        $this->assertSame([MeetingTaskDraft::STATUS_DRAFT, null, null], [$draft->status, $draft->done_by, $draft->done_at]);
        $this->assertTrue(AuditLog::query()->where('action', 'meeting.item_undone')->exists());
    }

    public function test_created_item_shows_the_live_status_of_its_tracker_task(): void
    {
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $doer = $this->createUserInDepartment($dept, 'Doer');
        $category = $this->createCategory();
        $meeting = $this->meeting(['analyzed_at' => now()]);
        $draft = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Сделать отчёт', 'assignment_reason' => 'named', 'assignee_id' => $doer->id]);
        $task = app(MeetingTaskCreator::class)->create($admin, $draft, $category->id);

        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertSee('№'.$task->number.' · '.TaskStatus::New->label())
            ->assertSee('Сделано 0 из 1')
            ->call('peek', $draft->id)
            ->assertSee('data-ui="draft-sheet"', false)
            ->assertDontSee('data-ui="draft-mark-done"', false);

        $task->forceFill(['status' => TaskStatus::Completed, 'completed_at' => now(), 'closed_by' => $doer->id])->save();

        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertSee('№'.$task->number.' · '.TaskStatus::Completed->label())
            ->call('peek', $draft->id)
            ->assertSee('Сделано — Doer', false)
            ->assertSee('Сделано 1 из 1');
        $this->actingAs($admin)->get('/meetings')->assertSee('сделано: 1');

        // Reopened in the tracker → no longer counted as done.
        $task->forceFill(['status' => TaskStatus::InProgress, 'completed_at' => null])->save();
        $this->assertFalse($draft->fresh()->isDone());
        $this->actingAs($admin)->get('/meetings')->assertDontSee('сделано: 1');
    }

    public function test_only_open_items_can_be_ticked_and_only_done_items_unticked(): void
    {
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $meeting = $this->meeting();
        $dismissed = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'X', 'assignment_reason' => 'named', 'status' => 'dismissed']);
        $open = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Y', 'assignment_reason' => 'named']);

        foreach ([['undoDone', $open], ['markDone', $dismissed]] as [$method, $draft]) {
            $missing = false;
            try {
                Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])->call($method, $draft->id);
            } catch (ModelNotFoundException) {
                $missing = true;
            }
            $this->assertTrue($missing, $method);
        }
        $this->assertSame(['draft', 'dismissed'], [$open->fresh()->status, $dismissed->fresh()->status]);
    }

    /**
     * Fireflies answers for the given transcripts; the list call returns them all.
     *
     * @param  array<string, array<string, mixed>>  $transcripts  id → fields over the defaults
     * @param  list<string>  $fetched
     */
    private function fakeFirefliesTranscripts(array $transcripts, array &$fetched): void
    {
        config(['services.fireflies.api_key' => 'test']);
        Http::fake(['api.fireflies.ai/*' => function ($request) use ($transcripts, &$fetched) {
            if (str_contains($request['query'], 'transcripts(')) {
                return Http::response(['data' => ['transcripts' => array_map(fn ($id) => ['id' => $id, 'title' => $id, 'date' => 1], array_keys($transcripts))]]);
            }
            $id = $request['variables']['id'];
            $fetched[] = $id;
            if (! isset($transcripts[$id])) {
                return Http::response(['data' => ['transcript' => null]]);
            }

            return Http::response(['data' => ['transcript' => array_merge([
                'id' => $id, 'title' => 'Meeting '.$id, 'date' => now()->subHour()->getTimestampMs(), 'duration' => 30,
                'organizer_email' => 'assistant@tcsavant.com', 'meeting_link' => null, 'meeting_attendees' => [],
                'sentences' => [['speaker_name' => 'A', 'text' => 'Привет', 'start_time' => 1, 'end_time' => 2]],
                'summary' => ['keywords' => [], 'action_items' => null, 'overview' => null, 'short_summary' => 'Коротко'],
            ], $transcripts[$id])]]);
        }]);
    }

    public function test_copy_recorded_by_another_account_is_not_imported_and_not_fetched_again(): void
    {
        $fetched = [];
        $start = now()->subHour()->startOfMinute();
        $this->fakeFirefliesTranscripts([
            'ours' => ['date' => $start->getTimestampMs(), 'meeting_attendees' => [['email' => 'rop@tcsavant.com', 'name' => null, 'displayName' => null]]],
            // The same meeting from Natalia's account: started a minute later, no attendees, another title.
            'hers' => ['date' => $start->copy()->addMinute()->getTimestampMs(), 'title' => 'Обновление процессов'],
            'other' => ['date' => $start->copy()->subHours(3)->getTimestampMs()],
        ], $fetched);

        $this->artisan('meetings:import --new-only')->expectsOutput('New meetings: 2')->assertSuccessful();

        $ours = Meeting::query()->where('fireflies_id', 'ours')->firstOrFail();
        $this->assertSame(['hers'], $ours->twin_fireflies_ids);
        $this->assertFalse(Meeting::withTrashed()->where('fireflies_id', 'hers')->exists());

        // Next run: the copy is known and not fetched again.
        $fetched = [];
        $this->artisan('meetings:import --new-only')->assertSuccessful();
        $this->assertSame([], $fetched);
    }

    public function test_copy_is_recognised_by_organizer_attendee_or_two_speakers_not_by_time_alone(): void
    {
        $start = now()->subDay()->setTime(15, 0);
        $existing = $this->meeting(['fireflies_id' => 'first', 'started_at' => $start]);
        $fetched = [];
        $speakers = [
            ['speaker_name' => 'Natalia Svitenko', 'text' => 'Да', 'start_time' => 1, 'end_time' => 2],
            ['speaker_name' => 'Сергій Саламаха', 'text' => 'Нет', 'start_time' => 3, 'end_time' => 4],
        ];
        $at = fn (int $minutes) => $start->copy()->addMinutes($minutes)->getTimestampMs();
        $this->fakeFirefliesTranscripts([
            'by-organizer' => ['date' => $at(2), 'organizer_email' => ' Organizer@tcsavant.com'],
            'by-attendee' => ['date' => $at(-3), 'organizer_email' => null, 'meeting_attendees' => [['email' => 'SERGEY.SALAMAHA@tcsavant.com']]],
            'by-speakers' => ['date' => $at(4), 'organizer_email' => null, 'sentences' => $speakers],
            'same-time-other-people' => ['date' => $at(0), 'organizer_email' => 'someone@else.com'],
            'too-late' => ['date' => $at(6), 'organizer_email' => 'organizer@tcsavant.com'],
        ], $fetched);
        $importer = app(MeetingImporter::class);

        foreach (['by-organizer', 'by-attendee', 'by-speakers'] as $id) {
            $this->assertSame($existing->id, $importer->import($id)->id, $id);
        }
        $this->assertNotSame($existing->id, $importer->import('same-time-other-people')->id);
        $this->assertNotSame($existing->id, $importer->import('too-late')->id);
        $this->assertSame(['by-organizer', 'by-attendee', 'by-speakers'], $existing->fresh()->twin_fireflies_ids);
        $this->assertSame(3, Meeting::query()->count());
    }

    public function test_deleted_meeting_leaves_the_list_stays_deleted_on_import_and_can_be_restored(): void
    {
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $meeting = $this->meeting(['fireflies_id' => 'dup', 'title' => 'Дубль встречи', 'summary' => 'Готово']);
        $kept = $this->meeting(['title' => 'Оставить', 'started_at' => '2026-11-01 10:00:00']);
        $draft = MeetingTaskDraft::query()->create(['meeting_id' => $meeting->id, 'title' => 'Пункт', 'status' => MeetingTaskDraft::STATUS_DRAFT, 'assignment_reason' => 'speaker', 'sort_order' => 1]);

        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertSee(__('meetings.delete'))
            ->call('deleteMeeting')
            ->assertRedirect(route('meetings.index'));

        $meeting = Meeting::withTrashed()->findOrFail($meeting->id);
        $this->assertTrue($meeting->trashed());
        $this->assertSame($admin->id, $meeting->deleted_by);
        $this->assertTrue(MeetingTaskDraft::query()->whereKey($draft->id)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'meeting.deleted')->where('entity_id', $meeting->id)->exists());
        $this->actingAs($admin)->get('/meetings')->assertOk()->assertSee('Оставить')->assertDontSee(route('meetings.show', $meeting), false);

        // The schedule does not bring it back, and does not even fetch it.
        $fetched = [];
        $this->fakeFireflies(['dup'], $fetched);
        $this->artisan('meetings:import --new-only')->assertSuccessful();
        $this->assertSame([], $fetched);
        $this->assertTrue($meeting->fresh()->trashed());

        // Links from tasks still open it, with a note; restoring puts it back.
        $this->actingAs($admin)->get('/meetings/'.$meeting->id)->assertOk()->assertSee('Дубль встречи')->assertSee(__('meetings.restore_meeting'));
        Volt::actingAs($admin)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertDontSee(__('meetings.delete'))
            ->call('restoreMeeting')
            ->assertSee(__('meetings.restored_ok'));
        $this->assertFalse($meeting->fresh()->trashed());
        $this->assertNull($meeting->fresh()->deleted_by);
        $this->actingAs($admin)->get('/meetings')->assertSee(route('meetings.show', $meeting), false);
    }

    public function test_deleting_and_loading_meetings_needs_the_manage_meetings_permission(): void
    {
        $dept = $this->createDepartment();
        $viewer = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings'], [$dept->id]);
        $manager = $this->createRoleWithPermissions([...$this->defaultPermissions(), 'view_meetings', 'manage_meetings'], [$dept->id]);
        $participant = $this->createUserInDepartment($dept, 'Sergey Salamaha', role: $viewer);
        $meeting = $this->meeting();

        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])
            ->assertDontSee(__('meetings.delete'))
            ->call('deleteMeeting')
            ->assertForbidden();
        Volt::actingAs($participant)->test('pages.meetings.index')
            ->assertDontSee(__('meetings.import_link'))
            ->set('link', 'abcdefghijkl')
            ->call('importLink')
            ->assertForbidden();
        $this->assertFalse($meeting->fresh()->trashed());

        // Not an admin, but the role lets them clean up and load meetings.
        $viewer->syncPermissions([...$this->defaultPermissions(), 'view_meetings', 'manage_meetings']);
        $participant = $participant->fresh();
        Volt::actingAs($participant)->test('pages.meetings.index')->assertSee(__('meetings.import_link'))->assertSee(__('meetings.import'));
        Volt::actingAs($participant)->test('pages.meetings.show', ['meeting' => $meeting])->call('deleteMeeting')->assertRedirect(route('meetings.index'));
        $this->assertTrue($meeting->fresh()->trashed());
        $this->assertNotNull($manager);
    }

    public function test_meeting_is_loaded_by_link_and_drafted_at_once(): void
    {
        config(['services.openai.api_key' => 'test']);
        Bus::fake();
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $fetched = [];
        $this->fakeFirefliesTranscripts(['01M83TN6RVB8YEVDR55JH9N3KX' => ['title' => 'Пропущенная встреча']], $fetched);

        Volt::actingAs($admin)->test('pages.meetings.index')
            ->set('link', 'https://app.fireflies.ai/view/Propushchennaya-vstrecha::01M83TN6RVB8YEVDR55JH9N3KX?ref=share')
            ->call('importLink')
            ->assertHasNoErrors();

        $meeting = Meeting::query()->where('fireflies_id', '01M83TN6RVB8YEVDR55JH9N3KX')->firstOrFail();
        $this->assertSame('Пропущенная встреча', $meeting->title);
        $this->assertTrue($meeting->isBeingAnalyzed());
        Bus::assertDispatchedAfterResponse(AnalyzeMeeting::class, fn ($job) => $job->meetingId === $meeting->id);
        $this->assertTrue(AuditLog::query()->where('action', 'meeting.imported_by_hand')->where('entity_id', $meeting->id)->exists());
    }

    public function test_link_import_answers_for_bad_links_copies_and_deleted_meetings(): void
    {
        Bus::fake();
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $start = now()->subDay()->setTime(15, 0);
        $existing = $this->meeting(['fireflies_id' => 'kept', 'started_at' => $start]);
        $deleted = $this->meeting(['fireflies_id' => 'goneMeeting', 'title' => 'Удалённая', 'started_at' => $start->copy()->subDays(2)]);
        $deleted->delete();
        $fetched = [];
        $this->fakeFirefliesTranscripts([
            'twinOfKept' => ['date' => $start->getTimestampMs(), 'organizer_email' => 'organizer@tcsavant.com'],
            'goneMeeting' => ['date' => $start->copy()->subDays(2)->getTimestampMs(), 'title' => 'Удалённая', 'organizer_email' => 'organizer@tcsavant.com'],
        ], $fetched);
        $page = fn () => Volt::actingAs($admin)->test('pages.meetings.index');

        $page()->set('link', 'https://evil.example.com/view/abcdefghijkl')->call('importLink')->assertHasErrors('link');
        $page()->set('link', 'не ссылка')->call('importLink')->assertHasErrors('link');
        $this->assertSame([], $fetched);

        // A copy of a meeting that is here opens that meeting instead of adding another.
        $page()->set('link', 'twinOfKept')->call('importLink')->assertRedirect(route('meetings.show', $existing));
        $this->assertSame(2, Meeting::withTrashed()->count());
        $this->assertSame(__('meetings.import_link_twin'), session('meeting_status'));

        // Loading a deleted meeting by hand brings it back.
        $page()->set('link', 'https://app.fireflies.ai/view/goneMeeting')->call('importLink')->assertRedirect(route('meetings.show', $deleted));
        $this->assertFalse($deleted->fresh()->trashed());
        $this->assertSame(__('meetings.import_link_restored'), session('meeting_status'));
    }

    public function test_deleted_copy_does_not_stop_loading_the_other_one_by_hand(): void
    {
        Bus::fake();
        $dept = $this->createDepartment();
        $admin = $this->createUserInDepartment($dept, 'Admin', SystemType::Admin);
        $start = now()->subDay()->setTime(15, 0);
        $this->meeting(['fireflies_id' => 'empty-copy', 'started_at' => $start])->delete();
        $fetched = [];
        $this->fakeFirefliesTranscripts(['fullCopy01' => ['date' => $start->getTimestampMs(), 'organizer_email' => 'organizer@tcsavant.com']], $fetched);

        // The schedule takes it for a copy of the deleted one and leaves it out.
        $this->artisan('meetings:import --new-only')->doesntExpectOutputToContain('New meetings')->assertSuccessful();
        $this->assertSame(0, Meeting::query()->count());

        // By hand it is loaded: the person deleted the other copy on purpose.
        Volt::actingAs($admin)->test('pages.meetings.index')->set('link', 'fullCopy01')->call('importLink');
        $this->assertTrue(Meeting::query()->where('fireflies_id', 'fullCopy01')->exists());
    }

    public function test_fireflies_id_is_taken_from_a_pasted_link(): void
    {
        $id = '01M83TN6RVB8YEVDR55JH9N3KX';
        $this->assertSame($id, MeetingImporter::idFromLink("https://app.fireflies.ai/view/Status-podgotovki::{$id}"));
        $this->assertSame($id, MeetingImporter::idFromLink("  https://app.fireflies.ai/view/{$id}?t=12.5#x "));
        $this->assertSame($id, MeetingImporter::idFromLink("https://app.fireflies.ai/view/%D0%A1%D1%82%D0%B0%D1%82%D1%83%D1%81::{$id}"));
        $this->assertSame($id, MeetingImporter::idFromLink($id));
        $this->assertNull(MeetingImporter::idFromLink("https://fireflies.ai.evil.com/view/{$id}"));
        $this->assertNull(MeetingImporter::idFromLink(''));
        $this->assertNull(MeetingImporter::idFromLink('short'));
    }
}
