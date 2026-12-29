<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\DatePresenter;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\CustodyDiscrepancy;
use Cheft\Appraisal\Models\Next\CustodyMovement;
use Cheft\Appraisal\Models\Next\ReleaseAuthorization;
use Cheft\Appraisal\Operations\OperationsDefinitionFactory;
use Cheft\Appraisal\Operations\WithdrawalService;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class CustodyFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private User $applicant;

    private CategoryRecord $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        Storage::fake('appraisal');
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->applicant = $this->makeUser(Role::USER, ['mobile_verified_at' => now(), 'name' => 'Private Applicant']);
        $this->category = CategoryRecord::create(['name' => 'Painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'painting', [$this->category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $version = app(OperationsDefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48, $this->manager->id, $this->manager->id,
            ['amount_rial' => 100000, 'currency' => 'IRR', 'label' => 'Appraisal', 'version' => 'test'],
            ['base_rial' => 200000, 'currency' => 'IRR', 'label' => 'Visit', 'version' => 'test']);
        $publisher->publishWorkflow($version->id, $this->manager->id, true);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function submitted(): CaseFile
    {
        $service = app(CaseService::class);
        $case = $service->create($this->applicant->id, $this->category->id, $this->key());
        $case = $service->saveDraft($case->id, $this->applicant->id, 0, $this->key(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Artwork', 'capacity' => 'owner', 'declared_price_known' => true, 'declared_value_rial' => 1000000, 'answers' => ['width' => 50]]);

        return $service->submit($case->id, $this->applicant->id, $case->lock_version, $this->key());
    }

    private function command(CaseFile $case): array
    {
        return ['run_version' => $case->fresh()->mainRun->lock_version, 'operation_key' => $this->key()];
    }

    private function facts(bool $outgoing = false): array
    {
        $time = now()->setTimezone(app(DatePresenter::class)->timezone())->format('Y-m-d\TH:i:s');

        return ['occurred_at' => $time, 'location' => $outgoing ? 'Applicant handover desk' : 'Ravi safe room',
            'giver' => $outgoing ? ['name' => 'Warehouse staff', 'reference' => 'STAFF'] : ['name' => 'Sensitive Actual Giver', 'reference' => 'GIVER-PRIVATE'],
            'receiver' => $outgoing ? ['name' => 'Authorized Delegate', 'reference' => 'DELEGATE-REF'] : ['name' => 'Warehouse staff', 'reference' => 'STAFF'],
            'confirmation' => ['method' => 'signed_receipt', 'reference' => 'Archive shelf 4', 'statement' => 'Physical receipt in the condition described here.', 'confirmed_at' => $time],
            'condition' => ['description' => 'Observed packaging and worn frame recorded.', 'has_discrepancy' => false]];
    }

    private function receive(CaseFile $case, ?User $actor = null): CustodyMovement
    {
        $this->actingAs($actor ?? $this->manager)->post(route('appraisal.operations.custody.receive', $case->id), $this->command($case) + $this->facts())->assertSessionHasNoErrors()->assertRedirect(route('appraisal.intake.show', $case->id));

        return CustodyMovement::where('kind', 'receipt')->latest('id')->firstOrFail();
    }

    public function test_receipt_form_saves_actual_facts_and_get_receipt_is_read_only(): void
    {
        $case = $this->submitted();
        $this->actingAs($this->manager)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('ثبت دریافت واقعی اثر')->assertDontSee('Sensitive Actual Giver');
        $primary = $case->mainRun->primary_step_instance_id;
        $facts = $this->facts();
        $payload = $this->command($case) + $facts;
        foreach ([1, 2] as $retry) {
            $this->post(route('appraisal.operations.custody.receive', $case->id), $payload)->assertSessionHasNoErrors()->assertRedirect();
        }
        $receipt = CustodyMovement::sole();
        self::assertSame('Sensitive Actual Giver', $receipt->giver_snapshot['name']);
        self::assertSame($primary, $case->fresh()->mainRun->primary_step_instance_id);
        $version = $case->fresh()->mainRun->lock_version;
        $this->get(route('appraisal.operations.custody.receipt', ['case' => $case->id, 'session' => $receipt->custody_session_id, 'movement' => $receipt->id]))
            ->assertOk()->assertSee($receipt->receipt_no)->assertSee('Sensitive Actual Giver');
        self::assertSame($version, $case->fresh()->mainRun->lock_version);
        self::assertSame(1, CustodyMovement::count());
    }

    public function test_child_binding_denies_receipt_or_authorization_using_another_case_path(): void
    {
        $case = $this->submitted();
        $other = $this->submitted();
        $receipt = $this->receive($case);
        $this->get(route('appraisal.operations.custody.receipt', ['case' => $other->id, 'session' => $receipt->custody_session_id, 'movement' => $receipt->id]))->assertNotFound();
        $this->post(route('appraisal.operations.custody.authorize', ['case' => $other->id, 'session' => $receipt->custody_session_id]), $this->command($other))->assertNotFound();
        self::assertSame(0, ReleaseAuthorization::count());
    }

    public function test_receipt_requires_complete_confirmation_and_restricted_account_cannot_mutate(): void
    {
        $case = $this->submitted();
        $facts = $this->facts();
        unset($facts['confirmation']['statement']);
        $this->actingAs($this->manager)->post(route('appraisal.operations.custody.receive', $case->id), $this->command($case) + $facts)->assertSessionHasErrors('confirmation.statement');
        self::assertSame(0, CustodyMovement::count());
        $this->manager->forceFill(['restricted_at' => now()])->save();
        $this->post(route('appraisal.operations.custody.receive', $case->id), $this->command($case) + $this->facts())->assertRedirect();
        self::assertSame(0, CustodyMovement::count());
    }

    public function test_identity_permission_is_independent_from_custody_registration_and_owner_has_no_action(): void
    {
        $case = $this->submitted();
        $role = Role::forceCreate(['name' => 'custody-registrar', 'title' => 'Custody registrar']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.custody.receive', 'appraisal.custody.release'])->pluck('id'));
        $registrar = $this->makeUser($role->name, ['mobile_verified_at' => now()]);
        $receipt = $this->receive($case, $registrar);
        $this->get(route('appraisal.operations.custody.receipt', ['case' => $case->id, 'session' => $receipt->custody_session_id, 'movement' => $receipt->id]))->assertOk()->assertDontSee('Sensitive Actual Giver')->assertDontSee('GIVER-PRIVATE');
        $view = app(CaseAccess::class)->view($case->id, $registrar->id)['operations']['custody'];
        self::assertFalse($view['sessions'][0]['can_authorize']);
        self::assertSame([], $view['sessions'][0]['authorizations']);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('ثبت دریافت واقعی اثر')->assertDontSee('صدور مجوز تحویل نهایی');
        $this->post(route('appraisal.operations.custody.receive', $case->id), $this->command($case) + $this->facts())->assertForbidden();
        self::assertSame(1, CustodyMovement::count());
    }

    public function test_closed_case_still_accepts_late_receipt_and_outgoing_discrepancy_with_explicit_administrative_review(): void
    {
        $case = $this->submitted();
        $request = app(WithdrawalService::class)->request($case->id, $this->applicant->id, $case->mainRun->lock_version, $this->key(), 'Withdraw request');
        app(WithdrawalService::class)->review($request->id, $this->manager->id, $case->fresh()->mainRun->lock_version, $this->key(), true, 'Approved', 'No paid charge exists; preserve any future late settlements for review.', 'No artwork received yet; record any actual late receipt independently.');
        $receipt = $this->receive($case);
        $future = now()->addDay()->setTimezone(app(DatePresenter::class)->timezone())->format('Y-m-d\TH:i:s');
        $this->post(route('appraisal.operations.custody.authorize', ['case' => $case->id, 'session' => $receipt->custody_session_id]), $this->command($case) + [
            'recipient' => ['name' => 'Authorized Delegate', 'reference' => 'DELEGATE-REF'], 'reason' => 'Owner designated the delegate using the archived document.', 'valid_until' => $future,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $authorization = ReleaseAuthorization::sole();
        $this->travel(2)->seconds();
        $facts = $this->facts(true);
        $facts['condition']['has_discrepancy'] = true;
        $facts['condition']['description'] = 'Frame scratch disputed during handover.';
        $facts['discrepancy_assignee_id'] = $this->manager->id;
        $facts['discrepancy_description'] = 'Compare incoming and outgoing photographs.';
        $facts['confirmation']['method'] = 'witnessed_refusal';
        $facts['confirmation']['statement'] = 'Recipient took possession, declined to sign; witnessed in archive record.';
        $this->post(route('appraisal.operations.custody.release', ['case' => $case->id, 'session' => $receipt->custody_session_id, 'authorization' => $authorization->id]), $this->command($case) + $facts)->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('closed', $case->fresh()->mainRun->lifecycle);
        self::assertNotNull($receipt->custodySession->fresh()->closed_at);
        $discrepancy = CustodyDiscrepancy::sole();
        self::assertSame('open', $discrepancy->state);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('ثبت نتیجه بررسی اداری');
        $this->post(route('appraisal.operations.custody.discrepancies.resolve', ['case' => $case->id, 'session' => $receipt->custody_session_id, 'discrepancy' => $discrepancy->id]), $this->command($case) + ['resolution' => 'Evidence compared and administrative finding archived.'])->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('resolved', $discrepancy->fresh()->state);
        self::assertSame('closed', $case->fresh()->mainRun->lifecycle);
        self::assertSame(2, CustodyMovement::count());
        $this->travelBack();
    }
}
