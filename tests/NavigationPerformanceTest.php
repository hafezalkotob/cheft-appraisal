<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class NavigationPerformanceTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $owner;

    private CategoryRecord $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->owner = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->category = CategoryRecord::create(['name' => 'Performance category']);
        $editor = app(DefinitionEditor::class);
        $form = $editor->createForm($this->manager->id, 'applicant', 'Performance form', [$this->category->id]);
        $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), [
            'title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id],
        ], []);
        $workflow = app(OperationsDefinitionFactory::class)->draft(
            $this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 1000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test'],
            ['base_rial' => 1000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => 'test'],
        );
        app(DefinitionPublisher::class)->publishWorkflow($workflow->id, $this->manager->id, true);
        $this->actingAs($this->manager);
    }

    private function addCustomers(): void
    {
        $role = Role::where('name', Role::USER)->value('id');
        foreach (array_chunk(range(1, 3000), 250) as $chunk) {
            DB::table('users')->insert(array_map(fn ($n) => [
                'name' => 'Performance customer '.$n, 'username' => 'performance_'.$n,
                'mobile' => '+98935'.str_pad((string) (1000000 + $n), 7, '0', STR_PAD_LEFT),
                'role_id' => $role, 'created_at' => now(), 'updated_at' => now(),
            ], $chunk));
        }
    }

    private function awaitingAssignment(): CaseFile
    {
        $service = app(CaseService::class);
        $case = $service->create($this->owner->id, $this->category->id, (string) Str::uuid());
        $case = $service->saveDraft($case->id, $this->owner->id, 0, (string) Str::uuid(), [
            'title' => 'Performance request', 'capacity' => 'owner', 'declared_price_known' => true,
            'declared_value_rial' => 1000, 'answers' => [],
            'form_token' => FormSchema::token($case->currentSubmission->answer_schema),
        ]);
        $case = $service->submit($case->id, $this->owner->id, $case->lock_version, (string) Str::uuid());
        $run = $case->mainRun;

        return $service->act($case->id, $this->manager->id, 'ready_intake', [], $run->lock_version, $run->primaryStep->lock_version, (string) Str::uuid());
    }

    public function test_list_and_detail_do_not_load_or_query_each_of_three_thousand_customers(): void
    {
        $case = $this->awaitingAssignment();
        $this->addCustomers();
        $retrieved = 0;
        User::retrieved(function () use (&$retrieved): void {
            $retrieved++;
        });
        foreach ([route('appraisal.intake.index'), route('appraisal.intake.show', $case->id)] as $url) {
            $retrieved = 0;
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get($url)->assertOk()->assertSee($case->tracking);
                $userQueries = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], '"users"'));
            } finally {
                DB::disableQueryLog();
            }
            self::assertLessThan(200, $retrieved, 'Unrelated customer accounts were hydrated.');
            self::assertLessThan(200, count($userQueries), 'Eligibility checks issued per-customer queries.');
            if ($url === route('appraisal.intake.index')) {
                $row = $response->viewData('records')->first();
                self::assertArrayNotHasKey('schema', $row);
                self::assertArrayNotHasKey('operations', $row);
                self::assertArrayNotHasKey('candidates', $row);
                self::assertSame('intake.assignment', $row['stage']['code']);
            } else {
                $record = $response->viewData('record');
                self::assertSame([$this->manager->id], array_column($record['candidates']['intake'], 'id'));
                // Receiving custody can be offered before a session exists; this selector caused the original N+1.
                self::assertSame([$this->manager->id], array_column($record['operations']['custody']['reviewers'], 'id'));
            }
        }
        Http::assertNothingSent();
    }

    public function test_category_expert_selector_only_hydrates_eligible_staff_with_three_thousand_customers(): void
    {
        $this->addCustomers();
        $retrieved = 0;
        User::retrieved(function () use (&$retrieved): void {
            $retrieved++;
        });
        $response = $this->get(route('panel.appraisal.categories'))->assertOk();
        self::assertSame([$this->manager->id], $response->viewData('experts')->pluck('id')->all());
        self::assertLessThan(20, $retrieved, 'Category selection hydrated unrelated customer accounts.');
    }

    public function test_candidate_eligibility_and_fresh_command_authorization_survive_bulk_selection(): void
    {
        $role = Role::where('name', Role::ADMIN)->firstOrFail();
        $role->permissions()->sync(Permission::whereIn('name', [
            'appraisal.cases.view', 'appraisal.technical.review', 'appraisal.workflow.advance',
        ])->pluck('id'));
        $reviewer = $this->makeUser(Role::ADMIN);
        $restricted = $this->makeUser(Role::ADMIN, ['restricted_at' => now()]);
        $deleted = $this->makeUser(Role::ADMIN);
        $outsider = $this->makeUser(Role::ADMIN);
        $case = app(CaseService::class)->create($this->owner->id, $this->category->id, (string) Str::uuid());
        $this->owner->forceFill(['role_id' => $role->id])->save();
        foreach ([$reviewer, $restricted, $deleted, $this->owner] as $user) {
            CategoryExpert::create(['category_id' => $this->category->id, 'user_id' => $user->id, 'active' => true, 'added_by' => $this->manager->id]);
        }
        $deleted->delete();
        $access = app(CaseAccess::class);
        self::assertSame([$reviewer->id], array_column($access->candidates($case, 'technical'), 'id'));
        self::assertNotContains($outsider->id, array_column($access->candidates($case, 'technical'), 'id'));
        self::assertTrue($access->isAllowed($reviewer->id, 'appraisal.technical.review', $case));
        $role->permissions()->sync([]);
        self::assertFalse($access->isAllowed($reviewer->id, 'appraisal.technical.review', $case));
        self::assertSame([], $access->candidates($case, 'technical'));
    }
}
