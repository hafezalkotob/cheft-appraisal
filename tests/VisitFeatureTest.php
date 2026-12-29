<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Role;
use App\Models\User;
use App\Support\DatePresenter;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\Visit;
use Cheft\Appraisal\Models\Next\VisitQuote;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class VisitFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $applicant;

    private CaseFile $case;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->travelTo(now()->startOfSecond());
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now(), 'name' => 'Private Applicant']);
        $category = CategoryRecord::create(['name' => 'Visit painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number', 'unit' => 'cm']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'visit_form', [$category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $version = app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 50000, 'currency' => 'IRR', 'label' => 'Test appraisal', 'version' => 'test-1'],
            ['base_rial' => 100000, 'currency' => 'IRR', 'label' => 'Test visit', 'version' => 'test-1']);
        $publisher->publishWorkflow($version->id, $this->manager->id, true);
        $cases = app(CaseService::class);
        $case = $cases->create($this->applicant->id, $category->id, (string) Str::uuid());
        $case = $cases->saveDraft($case->id, $this->applicant->id, 0, (string) Str::uuid(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Visit test artwork', 'capacity' => 'owner', 'declared_price_known' => true, 'declared_value_rial' => 1000000, 'answers' => ['width' => 40]]);
        $this->case = $cases->submit($case->id, $this->applicant->id, $case->lock_version, (string) Str::uuid());
        $cases->qualify($category->id, $this->manager->id, $this->manager->id, true);
        foreach ([['ready_intake', []], ['assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Assigned intake']], ['approve', []], ['assign_technical', ['assignee_id' => $this->manager->id, 'reason' => 'Assigned technical review']]] as [$action, $input]) {
            $this->case->refresh();
            $run = $this->case->mainRun;
            $cases->act($this->case->id, $this->manager->id, $action, $input, $run->lock_version, $run->primaryStep->lock_version, (string) Str::uuid());
        }
        $this->actingAs($this->manager);
    }

    private function command(string $action, array $input = []): array
    {
        $this->case->refresh();
        $run = $this->case->mainRun;

        return $input + ['action' => $action, 'run_version' => $run->lock_version, 'step_version' => $run->primaryStep->lock_version, 'operation_key' => (string) Str::uuid()];
    }

    private function postAction(string $action, array $input = [])
    {
        return $this->post(route('appraisal.operations.visit.act', $this->case->id), $this->command($action, $input));
    }

    private function includedOffer(): VisitQuote
    {
        $this->postAction('request_visit', ['reason' => 'The object needs direct inspection'])->assertSessionHasNoErrors();
        $this->actingAs($this->applicant);
        $this->postAction('choose_onsite')->assertSessionHasNoErrors();
        $this->actingAs($this->manager);
        $this->postAction('offer_quote', ['base_rial' => '100000', 'adjustment_rial' => '-100000', 'adjustment_reason' => 'Original service coverage',
            'billing_kind' => 'included', 'feasibility_note' => 'Location and access confirmed', 'terms' => 'Exact current terms <script>unsafe()</script>'])->assertSessionHasNoErrors();

        return VisitQuote::firstOrFail();
    }

    public function test_owner_selects_method_and_accepts_exact_escaped_offer_without_fake_payment(): void
    {
        $quote = $this->includedOffer();
        $this->actingAs($this->applicant);
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()
            ->assertSee(__('appraisal::visits-next.actions.accept_quote'))
            ->assertSee('Exact current terms &lt;script&gt;unsafe()&lt;/script&gt;', false)
            ->assertDontSee('<script>unsafe()</script>', false)
            ->assertDontSee('appraisal::visits-next', false);
        $data = $this->command('accept_quote', ['quote_id' => $quote->id]);
        $this->post(route('appraisal.operations.visit.act', $this->case->id), $data)->assertRedirect(route('appraisal.intake.show', $this->case->id))->assertSessionHasNoErrors();
        $this->post(route('appraisal.operations.visit.act', $this->case->id), $data)->assertSessionHasNoErrors();
        self::assertSame('ready_to_schedule', Visit::firstOrFail()->state);
        self::assertSame($this->applicant->id, (int) $quote->refresh()->accepted_by);
        self::assertSame(0, Charge::count());
        self::assertSame(0, DB::table('payment_orders')->count());
        $this->actingAs($this->manager);
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(__('appraisal::visits-next.actions.schedule_visit'));
    }

    public function test_actual_inspection_transitions_to_report_boundary_with_timezone_preserved(): void
    {
        $quote = $this->includedOffer();
        $this->actingAs($this->applicant);
        $this->postAction('accept_quote', ['quote_id' => $quote->id])->assertSessionHasNoErrors();
        $this->actingAs($this->manager);
        $timezone = app(DatePresenter::class)->timezone();
        $local = now()->addDay()->timezone($timezone)->format('Y-m-d\TH:i:s');
        $this->postAction('schedule_visit', ['scheduled_at' => $local])->assertSessionHasNoErrors();
        self::assertSame(now()->addDay()->utc()->format('Y-m-d H:i:s'), Visit::firstOrFail()->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->postAction('perform_visit', ['performed_at' => now()->timezone($timezone)->format('Y-m-d\TH:i:s'), 'evidence_note' => 'Materials and dimensions inspected'])->assertSessionHasNoErrors();
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(__('appraisal::visits-next.report_pending'));
        self::assertSame('report.draft', $this->case->refresh()->mainRun->primaryStep->definition->code);
        self::assertSame(0, DB::table('appraisal_report_versions')->count());
    }

    public function test_unrelated_user_cannot_choose_method_and_stale_owner_submission_is_rejected(): void
    {
        $this->postAction('request_visit', ['reason' => 'Direct review required'])->assertSessionHasNoErrors();
        $other = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->actingAs($other);
        $this->postAction('choose_ravi')->assertNotFound();
        $this->actingAs($this->applicant);
        $command = $this->command('choose_ravi');
        $command['run_version'] = 0;
        $this->post(route('appraisal.operations.visit.act', $this->case->id), $command)->assertSessionHasErrors('version');
        self::assertSame('requested', Visit::firstOrFail()->state);
        $this->postAction('choose_ravi')->assertSessionHasNoErrors();
        $this->get(route('appraisal.intake.show', $this->case->id))->assertOk()->assertSee(__('appraisal::visits-next.receipt_hint'));
    }

    public function test_customer_cannot_submit_coordinator_or_expert_operation_even_with_valid_versions(): void
    {
        $this->postAction('request_visit', ['reason' => 'Direct review required'])->assertSessionHasNoErrors();
        $this->actingAs($this->applicant);
        $this->postAction('choose_onsite')->assertSessionHasNoErrors();
        $this->postAction('offer_quote', ['base_rial' => 100000, 'billing_kind' => 'payable', 'feasibility_note' => 'Claimed access', 'terms' => 'Fake offer'])->assertForbidden();
        self::assertSame(0, VisitQuote::count());
    }
}
