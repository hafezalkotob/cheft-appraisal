<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\PaymentOrder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseDeletion;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Models\Next\CaseEvent;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Charge;
use Cheft\Appraisal\Models\Next\ChargeOrder;
use Cheft\Appraisal\Models\Next\CustodySession;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class CaseDeletionFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private CategoryRecord $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        $this->withoutMiddleware(RequireProfileSections::class);
        Http::preventStrayRequests();
        Queue::fake();
        $this->manager = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $this->category = CategoryRecord::create(['name' => 'Deletion category']);
        $editor = app(DefinitionEditor::class);
        $form = $editor->createForm($this->manager->id, 'applicant', 'Deletion form', [$this->category->id]);
        $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), [
            'title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id],
        ], []);
        $workflow = app(DefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48);
        app(DefinitionPublisher::class)->publishWorkflow($workflow->id, $this->manager->id, true);
        $this->actingAs($this->manager);
    }

    private function draft(?User $owner = null): CaseFile
    {
        return app(CaseService::class)->create(($owner ?? $this->manager)->id, $this->category->id, (string) Str::uuid());
    }

    private function submitted(): CaseFile
    {
        $case = $this->draft();
        $service = app(CaseService::class);
        $service->saveDraft($case->id, $this->manager->id, 0, (string) Str::uuid(), [
            'title' => 'Own submitted request', 'capacity' => 'owner', 'declared_price_known' => true,
            'declared_value_rial' => 1000, 'answers' => [],
            'form_token' => FormSchema::token($case->currentSubmission->answer_schema),
        ]);
        $case->refresh();

        return $service->submit($case->id, $this->manager->id, $case->lock_version, (string) Str::uuid());
    }

    private function payload(CaseFile $case): array
    {
        return ['case_version' => $case->lock_version, 'operation_key' => (string) Str::uuid(), 'confirmed' => true];
    }

    public function test_manager_can_delete_own_submitted_request_even_when_self_appraisal_is_blocked(): void
    {
        $case = $this->submitted();
        $other = $this->draft();
        $record = app(CaseAccess::class)->view($case->id, $this->manager->id);
        self::assertSame([], $record['actions']);
        self::assertTrue($record['can_delete']);
        $url = route('appraisal.intake.destroy', $case->id);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee($url, false)
            ->assertSee('id="case-delete-'.$case->id.'"', false)
            ->assertSee('data-ui-dialog-open="case-delete-'.$case->id.'"', false)
            ->assertSee(__('appraisal::intake.delete_request'));
        $this->get(route('appraisal.intake.index'))->assertOk()->assertSee($url, false);

        $submission = $case->currentSubmission->getAttributes();
        $run = $case->mainRun->getAttributes();
        $this->delete($url, $this->payload($case))->assertRedirect(route('appraisal.intake.index'))
            ->assertSessionHas('status', __('appraisal::intake.deleted'));
        $this->assertSoftDeleted($case);
        self::assertNull(CaseFile::find($case->id));
        self::assertSame($submission, $case->currentSubmission->fresh()->getAttributes());
        self::assertSame($run, $case->mainRun->fresh()->getAttributes());
        self::assertSame($this->manager->id, (int) CaseEvent::where('case_id', $case->id)->where('kind', 'case.deleted')->sole()->actor_id);
        self::assertNotNull($other->fresh());
        $this->get(route('appraisal.intake.index'))->assertOk()->assertDontSee($case->tracking);
        $this->get(route('appraisal.intake.show', $case->id))->assertNotFound();
        $this->post(route('appraisal.intake.submit', $case->id), [
            'case_version' => $case->lock_version, 'operation_key' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->delete($url, $this->payload($case))->assertNotFound();
    }

    public function test_manager_can_delete_own_draft_without_a_workflow_execution(): void
    {
        $case = $this->draft();
        $this->delete(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertRedirect();
        $this->assertSoftDeleted($case);
        $this->assertDatabaseCount('appraisal_applicant_submissions', 1);
        self::assertNull(CaseFile::withTrashed()->findOrFail($case->id)->main_run_id);
    }

    public function test_regular_applicant_cannot_see_or_call_delete_even_for_own_request(): void
    {
        $owner = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $case = $this->draft($owner);
        $this->actingAs($owner)->get(route('appraisal.intake.show', $case->id))->assertOk()
            ->assertDontSee('data-ui-dialog-open="case-delete-'.$case->id.'"', false);
        $this->delete(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertForbidden();
        self::assertNotNull($case->fresh());
    }

    public function test_supervision_without_delete_permission_cannot_delete_and_service_checks_authorization(): void
    {
        $actor = $this->makeUser(Role::ADMIN, ['mobile_verified_at' => now()]);
        $actor->role->permissions()->sync(Permission::whereIn('name', [
            'appraisal.cases.view', 'appraisal.cases.supervise', 'appraisal.workflow.advance',
        ])->pluck('id'));
        $case = $this->submitted();
        $this->actingAs($actor)->get(route('appraisal.intake.show', $case->id))->assertOk()
            ->assertDontSee('data-ui-dialog-open="case-delete-'.$case->id.'"', false);
        $this->delete(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertForbidden();
        try {
            app(CaseDeletion::class)->delete($case->id, $actor->id, $case->lock_version, (string) Str::uuid());
            self::fail('The service must enforce delete permission.');
        } catch (AuthorizationException) {
            self::assertNotNull($case->fresh());
            self::assertSame(0, CaseEvent::where('case_id', $case->id)->where('kind', 'case.deleted')->count());
        }
    }

    public function test_stale_case_version_and_missing_confirmation_cannot_delete(): void
    {
        $case = $this->submitted();
        $payload = $this->payload($case);
        $payload['case_version']--;
        $this->deleteJson(route('appraisal.intake.destroy', $case->id), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('version');
        $payload = $this->payload($case);
        unset($payload['confirmed']);
        $this->deleteJson(route('appraisal.intake.destroy', $case->id), $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('confirmed');
        self::assertNotNull($case->fresh());
        self::assertSame(0, CaseEvent::where('case_id', $case->id)->where('kind', 'case.deleted')->count());
    }

    public function test_open_custody_is_not_hidden_by_deleting_its_originating_case(): void
    {
        $case = $this->submitted();
        CustodySession::create([
            'artwork_id' => $case->artwork_id, 'origin_case_id' => $case->id,
            'received_at' => now(), 'current_location' => 'Review store', 'custodian_id' => $this->manager->id,
        ]);
        $this->deleteJson(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertUnprocessable()
            ->assertJsonValidationErrors('delete');
        self::assertNotNull($case->fresh());
        self::assertSame(0, CaseEvent::where('case_id', $case->id)->where('kind', 'case.deleted')->count());
    }

    public function test_delete_permission_does_not_expose_another_applicants_unsubmitted_draft(): void
    {
        $owner = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $case = $this->draft($owner);
        $this->delete(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertForbidden();
        self::assertNotNull($case->fresh());
    }

    public function test_linked_payment_order_cannot_be_stranded_by_deleting_its_case(): void
    {
        $case = $this->draft();
        $charge = Charge::create([
            'case_id' => $case->id, 'submission_id' => $case->current_submission_id, 'type' => 'appraisal',
            'payer_id' => $this->manager->id, 'amount_rial' => 1000, 'state' => 'pending',
            'checkout_key' => bin2hex(random_bytes(32)), 'tariff_snapshot' => ['currency' => 'IRR', 'label' => 'Test appraisal'],
        ]);
        $order = PaymentOrder::factory()->create(['user_id' => $this->manager->id, 'status' => 'pending']);
        ChargeOrder::create(['charge_id' => $charge->id, 'payment_order_id' => $order->id, 'linked_at' => now()]);
        $this->deleteJson(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertUnprocessable()
            ->assertJsonValidationErrors('delete');
        self::assertNotNull($case->fresh());
        self::assertSame('pending', $order->fresh()->status);
        self::assertSame(0, CaseEvent::where('case_id', $case->id)->where('kind', 'case.deleted')->count());
    }

    public function test_delete_permission_can_be_explicitly_delegated_without_self_appraisal_permission(): void
    {
        $actor = $this->makeUser(Role::ADMIN, ['mobile_verified_at' => now()]);
        $actor->role->permissions()->sync(Permission::whereIn('name', [
            'appraisal.cases.view', 'appraisal.cases.delete',
        ])->pluck('id'));
        $case = $this->draft($actor);
        $this->actingAs($actor)->delete(route('appraisal.intake.destroy', $case->id), $this->payload($case))->assertRedirect();
        $this->assertSoftDeleted($case);
    }
}
