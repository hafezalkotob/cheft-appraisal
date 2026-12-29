<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireProfileSections;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Tickets;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Intake\CaseService;
use Cheft\Appraisal\Intake\CaseTickets;
use Cheft\Appraisal\Intake\DefinitionFactory;
use Cheft\Appraisal\Intake\InformationService;
use Cheft\Appraisal\Models\Media;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Decision;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\InformationRequest;
use Cheft\Appraisal\Models\Next\ReviewMission;
use Cheft\Appraisal\Workflow\DefinitionPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class IntakeFeatureTest extends TestCase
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
        $this->applicant = $this->makeUser(Role::USER, ['name' => 'Private Applicant Identity', 'mobile_verified_at' => now()]);
        $this->category = CategoryRecord::create(['name' => 'Painting']);
        $editor = app(DefinitionEditor::class);
        $publisher = app(DefinitionPublisher::class);
        $field = $editor->createField($this->manager->id, 'width', ['label' => 'Width', 'type' => 'number', 'unit' => 'cm']);
        foreach (['applicant', 'expert'] as $scope) {
            $form = $editor->createForm($this->manager->id, $scope, 'painting', [$this->category->id]);
            $form = $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        }
        $version = app(DefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 48);
        $publisher->publishWorkflow($version->id, $this->manager->id, true);
        $this->actingAs($this->applicant);
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function draft(bool $known = true): CaseFile
    {
        $cases = app(CaseService::class);
        $case = $cases->create($this->applicant->id, $this->category->id, $this->key());
        $case = $cases->saveDraft($case->id, $this->applicant->id, 0, $this->key(), ['form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'title' => 'Test artwork', 'capacity' => 'owner', 'declared_price_known' => $known, 'declared_value_rial' => $known ? 20000000 : null, 'answers' => ['width' => 40]]);

        return $case;
    }

    private function submitted(): CaseFile
    {
        $case = $this->draft();

        return app(CaseService::class)->submit($case->id, $this->applicant->id, $case->lock_version, $this->key());
    }

    public function test_saved_values_keep_their_own_units_and_types_after_the_shared_field_changes(): void
    {
        $old = $this->submitted();
        $editor = app(DefinitionEditor::class);
        $field = Field::where('code', 'width')->firstOrFail();
        $editor->saveField($field->id, $this->manager->id, $editor->fieldToken($field), [
            'label' => 'Width in millimetres', 'type' => 'text', 'unit' => 'mm', 'description' => 'Updated measurement', 'active' => true,
        ]);
        $service = app(CaseService::class);
        $new = $service->create($this->applicant->id, $this->category->id, $this->key());
        $new = $service->saveDraft($new->id, $this->applicant->id, 0, $this->key(), [
            'form_token' => FormSchema::token($new->currentSubmission->answer_schema),
            'title' => 'New artwork', 'capacity' => 'owner', 'declared_price_known' => true, 'declared_value_rial' => 1000000, 'answers' => ['width' => '1000'],
        ]);
        $new = $service->submit($new->id, $this->applicant->id, $new->lock_version, $this->key());
        self::assertSame(['width' => 40], $old->fresh()->currentSubmission->answers);
        self::assertSame(['width' => '1000'], $new->currentSubmission->answers);
        self::assertSame('cm', $old->currentSubmission->answer_schema['fields'][0]['unit']);
        self::assertSame('number', $old->currentSubmission->answer_schema['fields'][0]['type']);
        self::assertSame('mm', $new->currentSubmission->answer_schema['fields'][0]['unit']);
        self::assertSame('text', $new->currentSubmission->answer_schema['fields'][0]['type']);
        $this->assertDatabaseHas('appraisal_form_answers', ['applicant_submission_id' => $old->current_submission_id, 'field_id' => $field->id, 'unit' => 'cm']);
        $this->assertDatabaseHas('appraisal_form_answers', ['applicant_submission_id' => $new->current_submission_id, 'field_id' => $field->id, 'unit' => 'mm']);
        self::assertSame($old->currentSubmission->answer_schema, app(CaseAccess::class)->view($old->id, $this->applicant->id)['schema']);
        $this->get(route('appraisal.intake.show', $old->id))->assertOk()->assertSee('Width')->assertSee('cm')->assertDontSee('Updated measurement');
        $this->get(route('appraisal.intake.show', $new->id))->assertOk()->assertSee('Width in millimetres')->assertSee('mm');
    }

    public function test_adding_and_removing_fields_changes_new_requests_and_keeps_old_response_rows(): void
    {
        $old = $this->submitted();
        $editor = app(DefinitionEditor::class);
        $height = $editor->createField($this->manager->id, 'height', ['label' => 'Height', 'type' => 'number', 'unit' => 'cm']);
        $form = $old->applicantForm;
        $editor->saveForm($form->id, $this->manager->id, $editor->formToken($form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id]], [
            ['field_id' => $height->id, 'required' => true, 'position' => 0],
        ]);
        $new = app(CaseService::class)->create($this->applicant->id, $this->category->id, $this->key());
        self::assertSame(['width'], array_column($old->fresh()->currentSubmission->answer_schema['fields'], 'input_key'));
        self::assertSame(['height'], array_column($new->currentSubmission->answer_schema['fields'], 'input_key'));
        self::assertSame(['width' => 40], $old->currentSubmission->answers);
        $this->get(route('appraisal.intake.show', $old->id))->assertOk()->assertSee('Width');
        $this->get(route('appraisal.intake.show', $new->id))->assertOk()->assertSee('Height')->assertDontSee('name="answers[width]"', false);
    }

    public function test_tampered_form_token_cannot_store_a_value_with_different_metadata(): void
    {
        $case = $this->draft();
        $this->post(route('appraisal.intake.save', $case->id), [
            'case_version' => $case->lock_version, 'operation_key' => $this->key(), 'form_token' => str_repeat('0', 64),
            'title' => 'Wrong metadata', 'capacity' => 'owner', 'declared_price_known' => true, 'declared_value_rial' => 1000000, 'answers' => ['width' => 900],
        ])->assertSessionHasErrors('form_token');
        self::assertSame(['width' => 40], $case->fresh()->currentSubmission->answers);
        self::assertSame('cm', $case->currentSubmission->answer_schema['fields'][0]['unit']);
        self::assertSame(1, $case->lock_version);
    }

    private function act(CaseFile $case, string $action, array $input = [], ?User $actor = null): CaseFile
    {
        $case->refresh();
        $run = $case->mainRun;
        $step = $run->primaryStep;

        return app(CaseService::class)->act($case->id, ($actor ?? $this->manager)->id, $action, $input, $run->lock_version, $step->lock_version, $this->key());
    }

    public function test_create_save_submit_and_intake_assignment_keep_pinned_versions_and_render(): void
    {
        $this->get(route('appraisal.intake.create'))->assertOk()->assertSee('Painting');
        $case = $this->submitted();
        self::assertSame('submitted', $case->currentSubmission->state);
        self::assertSame('supervision.review', $case->mainRun->primaryStep->definition->code);
        $oldVersion = $case->initial_workflow_version_id;
        $next = app(DefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 72);
        app(DefinitionPublisher::class)->publishWorkflow($next->id, $this->manager->id, true);
        self::assertEquals($oldVersion, $case->mainRun->workflow_version_id);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Test artwork');
        $this->actingAs($this->manager);
        $this->get(route('appraisal.intake.index'))->assertOk()->assertSee($case->tracking);
        $case = $this->act($case, 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Intake assignment']);
        self::assertSame('intake.review', $case->mainRun->primaryStep->definition->code);
        $this->get('/panel/appraisal/cases/'.$case->tracking)->assertNotFound();
    }

    public function test_deleted_category_blocks_new_intake_but_existing_case_remains_usable(): void
    {
        $case = $this->submitted();
        $this->actingAs($this->manager)
            ->delete(route('panel.appraisal.categories.delete', $this->category->id))
            ->assertRedirect(route('panel.appraisal.categories'));

        $this->actingAs($this->applicant);
        $this->get(route('appraisal.intake.create'))->assertOk()->assertDontSee('Painting');
        $this->post(route('appraisal.intake.store'), [
            'category_id' => $this->category->id, 'operation_key' => $this->key(),
        ])->assertNotFound();
        $this->get(route('appraisal.intake.show', $case->id))->assertOk();
        self::assertSame('submitted', $case->currentSubmission->state);
        self::assertSame('Painting', $case->category->name);
        self::assertSame('Painting', $case->artwork->category->name);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk();
        $case = $this->act($case, 'ready_intake');
        self::assertSame('intake.assignment', $case->mainRun->primaryStep->definition->code);
        $this->assertDatabaseCount('appraisal_artworks', 1);
        $this->assertDatabaseCount('appraisal_cases', 1);
    }

    public function test_bank_field_deletion_preserves_submitted_response_metadata(): void
    {
        $case = $this->submitted();
        $form = Form::findOrFail($case->applicant_form_id);
        $schema = $case->currentSubmission->answer_schema;
        $fieldId = $form->fields()->firstOrFail()->field_id;
        $this->actingAs($this->manager)
            ->delete(route('panel.appraisal.definitions.fields.delete', $fieldId))->assertRedirect();
        self::assertSame($schema, $case->fresh()->currentSubmission->answer_schema);
        self::assertSame(['width' => 40], $case->fresh()->currentSubmission->answers);
        $this->actingAs($this->applicant)->get(route('appraisal.intake.show', $case->id))->assertOk();
        $case = $this->act($case, 'ready_intake');
        self::assertSame('intake.assignment', $case->mainRun->primaryStep->definition->code);
    }

    public function test_unknown_price_prepares_evidence_without_creating_payment_or_final_submission(): void
    {
        $case = $this->draft(false);
        $key = $this->key();
        app(CaseService::class)->submit($case->id, $this->applicant->id, $case->lock_version, $key);
        app(CaseService::class)->submit($case->id, $this->applicant->id, $case->lock_version, $key);
        $case->refresh();
        self::assertSame('prepared', $case->currentSubmission->state);
        self::assertNull($case->main_run_id);
        self::assertNull($case->submitted_at);
        self::assertSame(0, DB::table('payment_orders')->count());
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee(__('appraisal::intake.payment_pending_notice'));
    }

    public function test_a_draft_starts_its_original_workflow_after_another_version_is_activated(): void
    {
        $case = $this->draft();
        $original = $case->initial_workflow_version_id;
        $next = app(DefinitionFactory::class)->draft($this->manager->id, $this->manager->id, 72);
        app(DefinitionPublisher::class)->publishWorkflow($next->id, $this->manager->id, true);
        $case = app(CaseService::class)->submit($case->id, $this->applicant->id, $case->lock_version, $this->key());
        self::assertEquals($original, $case->mainRun->workflow_version_id);
        self::assertNotEquals($next->id, $case->mainRun->workflow_version_id);
        self::assertSame(48, $case->mainRun->definition->policy_snapshot['appeal_hours']);
    }

    public function test_negative_appeal_and_final_rejection_require_the_announced_period_and_independent_permission(): void
    {
        $case = $this->act($this->submitted(), 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Assign']);
        $case = $this->act($case, 'negative', ['reason' => 'Evidence is insufficient']);
        self::assertSame('active', $case->mainRun->lifecycle);
        $decision = Decision::where('case_id', $case->id)->where('type', 'intake_negative')->firstOrFail();
        self::assertNotNull($decision->context['appeal_until']);
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Evidence is insufficient');
        $case = $this->act($case, 'appeal', ['reason' => 'Please review this evidence'], $this->applicant);
        self::assertSame('intake.appeal_review', $case->mainRun->primaryStep->definition->code);
        $case = $this->act($case, 'negative', ['reason' => 'Still insufficient']);
        $this->travel(49)->hours();
        $case = $this->act($case, 'final_reject', ['reason' => 'Final decision after the appeal period']);
        self::assertSame('closed', $case->mainRun->lifecycle);
        self::assertSame('rejected', $case->mainRun->closure_reason);
        $this->travelBack();
    }

    public function test_technical_assignment_requires_category_qualification_and_pins_submission(): void
    {
        $expertFormId = $this->category->fresh()->activeForm('expert')->id;
        $this->category->forms()->detach($expertFormId);
        $case = $this->act($this->submitted(), 'ready_intake');
        self::assertNull($case->expert_form_id);
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Assign']);
        $case = $this->act($case, 'approve');
        app(CaseService::class)->qualify($this->category->id, $this->manager->id, $this->manager->id, true);
        $this->category->forms()->attach($expertFormId, ['scope' => 'expert']);
        $case = $this->act($case, 'assign_technical', ['assignee_id' => $this->manager->id, 'reason' => 'Specialist assignment']);
        $mission = ReviewMission::where('case_id', $case->id)->firstOrFail();
        self::assertEquals($case->current_submission_id, $mission->submission_id);
        self::assertEquals($case->expert_form_id, $mission->form_id);
        self::assertEquals($mission->id, $case->mainRun->primaryStep->mission_id);
        self::assertSame('technical.documents_review', $case->mainRun->primaryStep->definition->code);
    }

    public function test_existing_case_can_assign_its_expert_form_after_the_form_is_deleted_from_the_bank(): void
    {
        $case = $this->submitted();
        $formId = (int) $case->expert_form_id;
        app(DefinitionEditor::class)->deleteForm($formId, $this->manager->id);
        self::assertNull(Form::find($formId));
        self::assertNull($this->category->fresh()->activeForm('expert'));
        $case = $this->act($case, 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Intake assignment']);
        $case = $this->act($case, 'approve');
        app(CaseService::class)->qualify($this->category->id, $this->manager->id, $this->manager->id, true);
        $case = $this->act($case, 'assign_technical', ['assignee_id' => $this->manager->id, 'reason' => 'Continue the existing request']);
        $mission = ReviewMission::where('case_id', $case->id)->firstOrFail();
        self::assertSame($formId, (int) $mission->form_id);
        self::assertSame($this->manager->id, (int) $mission->expert_id);
        self::assertSame('technical.documents_review', $case->mainRun->primaryStep->definition->code);
        self::assertTrue(Form::withTrashed()->findOrFail($formId)->trashed());
    }

    public function test_case_scope_and_identity_permission_are_independent(): void
    {
        $case = $this->act($this->submitted(), 'ready_intake');
        $role = Role::forceCreate(['name' => 'scoped-intake', 'title' => 'Scoped intake']);
        $ids = Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.intake.review', 'appraisal.workflow.advance'])->pluck('id');
        $role->permissions()->sync($ids);
        $reviewer = $this->makeUser($role->name, ['name' => 'Assigned Reviewer', 'mobile_verified_at' => now()]);
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $reviewer->id, 'reason' => 'Scoped assignment']);
        $dto = app(CaseAccess::class)->view($case->id, $reviewer->id);
        self::assertNull($dto['identity']);
        self::assertContains('approve', $dto['actions']);
        $stranger = $this->makeUser(Role::USER, ['mobile_verified_at' => now()]);
        $this->actingAs($stranger)->get(route('appraisal.intake.show', $case->id))->assertNotFound();
        $this->actingAs($reviewer)->get(route('appraisal.intake.show', $case->id))->assertOk()->assertDontSee('Private Applicant Identity')->assertDontSee($this->applicant->mobile);
    }

    public function test_stale_draft_does_not_overwrite_and_unconfigured_images_are_not_required(): void
    {
        $case = $this->draft();
        $this->post(route('appraisal.intake.save', $case->id), ['case_version' => 0, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key(), 'title' => 'Overwrite', 'capacity' => 'owner', 'declared_price_known' => 1, 'declared_value_rial' => 200, 'answers' => ['width' => 20]])->assertSessionHasErrors('version');
        self::assertSame('Test artwork', $case->currentSubmission->title);
        $this->post(route('appraisal.intake.submit', $case->id), ['case_version' => $case->lock_version, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key()])->assertSessionHasNoErrors();
        self::assertNotNull($case->fresh()->main_run_id);
    }

    public function test_information_ticket_preserves_origin_and_requires_a_real_customer_response(): void
    {
        $case = $this->submitted();
        $run = $case->mainRun;
        $origin = $run->primaryStep;
        $ticket = app(CaseTickets::class)->open($case->id, $origin->id, $this->manager->id, 'More detail', 'Please explain the provenance', true, $run->lock_version, $this->key());
        $info = InformationRequest::where('ticket_id', $ticket->id)->firstOrFail();
        self::assertEquals($origin->id, $run->fresh()->primary_step_instance_id);
        self::assertNull($info->hold->released_at);
        app(Tickets::class)->reply($this->applicant, $ticket, 'The applicant response');
        $message = $ticket->messages()->latest('id')->firstOrFail();
        // RefreshDatabase keeps an outer transaction; explicitly exercise the committed-message reconciler.
        app(InformationService::class)->customerReplied($message);
        app(InformationService::class)->review($info->id, $this->manager->id, true, $message->id, $run->fresh()->lock_version, $this->key());
        self::assertNotNull($info->fresh()->hold->released_at);
        self::assertEquals($origin->id, $run->fresh()->primary_step_instance_id);
        self::assertSame('ready', $origin->fresh()->state);
    }

    public function test_private_image_upload_and_access_are_bound_to_the_case_and_draft(): void
    {
        $case = app(CaseService::class)->create($this->applicant->id, $this->category->id, $this->key());
        Storage::disk('appraisal')->put('private-fixture.png', 'private image bytes');
        $media = Media::create(['case_id' => $case->id, 'path' => 'private-fixture.png', 'name' => 'private-fixture.png', 'mime' => 'image/png', 'bytes' => 19, 'disk' => 'appraisal', 'state' => 'stored']);
        $this->get(route('appraisal.intake.images.show', ['case' => $case->id, 'media' => $media->id]))->assertOk();
        $this->actingAs($this->makeUser(Role::USER, ['mobile_verified_at' => now()]))->get(route('appraisal.intake.images.show', ['case' => $case->id, 'media' => $media->id]))->assertNotFound();
    }

    public function test_real_http_draft_submission_is_idempotent_and_uses_saved_content(): void
    {
        $key = $this->key();
        $this->post(route('appraisal.intake.store'), ['category_id' => $this->category->id, 'operation_key' => $key])->assertRedirect();
        $this->post(route('appraisal.intake.store'), ['category_id' => $this->category->id, 'operation_key' => $key])->assertRedirect();
        self::assertSame(1, CaseFile::count());
        $case = CaseFile::firstOrFail();
        $this->get(route('appraisal.intake.show', $case->id))->assertOk()->assertSee('Width')->assertSee('تکمیل درخواست')->assertDontSee('appraisal::intake.');
        $this->post(route('appraisal.intake.save', $case->id), ['case_version' => 0, 'form_token' => FormSchema::token($case->currentSubmission->answer_schema), 'operation_key' => $this->key(), 'title' => 'HTTP artwork', 'capacity' => 'representative', 'declared_price_known' => 1, 'declared_value_rial' => 2000, 'answers' => ['width' => 20]])->assertSessionHasNoErrors()->assertRedirect();
        $key = $this->key();
        foreach ([1, 2] as $attempt) {
            $this->post(route('appraisal.intake.submit', $case->id), ['case_version' => 1, 'operation_key' => $key])->assertSessionHasNoErrors()->assertRedirect();
        }
        self::assertSame(1, DB::table('appraisal_workflow_runs')->count());
        self::assertSame('HTTP artwork', $case->fresh()->currentSubmission->title);
        self::assertSame('representative', $case->fresh()->currentSubmission->capacity);
    }

    public function test_early_or_unauthorized_final_rejection_keeps_the_case_open(): void
    {
        $case = $this->act($this->submitted(), 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Assign']);
        $case = $this->act($case, 'negative', ['reason' => 'Negative opinion']);
        $run = $case->mainRun;
        $payload = ['action' => 'final_reject', 'reason' => 'Close', 'run_version' => $run->lock_version, 'step_version' => 0, 'operation_key' => $this->key()];
        $this->actingAs($this->manager)->post(route('appraisal.intake.act', $case->id), $payload)->assertSessionHasErrors('action');
        $role = Role::forceCreate(['name' => 'observer-only', 'title' => 'Observer']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.cases.supervise', 'appraisal.workflow.advance'])->pluck('id'));
        $observer = $this->makeUser($role->name, ['mobile_verified_at' => now()]);
        $this->travel(49)->hours();
        $payload['operation_key'] = $this->key();
        $this->actingAs($observer)->post(route('appraisal.intake.act', $case->id), $payload)->assertForbidden();
        self::assertSame('active', $run->fresh()->lifecycle);
        self::assertSame(0, Decision::where('case_id', $case->id)->where('type', 'final_rejection')->count());
        $this->travelBack();
    }

    public function test_unavailable_previous_reviewer_returns_to_assignment_without_losing_the_appeal(): void
    {
        $reviewer = $this->makeUser(Role::SUPER_ADMIN, ['mobile_verified_at' => now()]);
        $case = $this->act($this->submitted(), 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $reviewer->id, 'reason' => 'Assign']);
        $case = $this->act($case, 'negative', ['reason' => 'Negative opinion'], $reviewer);
        $reviewer->forceFill(['restricted_at' => now()])->save();
        $case = $this->act($case, 'appeal', ['reason' => 'New evidence'], $this->applicant);
        self::assertSame('intake.assignment', $case->mainRun->primaryStep->definition->code);
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $this->manager->id, 'reason' => 'Previous reviewer is unavailable']);
        self::assertSame('intake.appeal_review', $case->mainRun->primaryStep->definition->code);
        $case = $this->act($case, 'approve');
        self::assertSame(0, DB::table('appraisal_action_requests')->where('case_id', $case->id)->where('state', 'open')->count());
    }

    public function test_a_previous_assignee_loses_source_ticket_access_after_the_work_moves_on(): void
    {
        $role = Role::forceCreate(['name' => 'isolated-intake', 'title' => 'Intake expert']);
        $role->permissions()->sync(Permission::whereIn('name', ['appraisal.cases.view', 'appraisal.intake.review', 'appraisal.workflow.advance', 'appraisal.cases.information.request', 'appraisal.cases.information.review'])->pluck('id'));
        $reviewer = $this->makeUser($role->name, ['mobile_verified_at' => now()]);
        $case = $this->act($this->submitted(), 'ready_intake');
        $case = $this->act($case, 'assign_intake', ['assignee_id' => $reviewer->id, 'reason' => 'Assign']);
        $run = $case->mainRun;
        $ticket = app(CaseTickets::class)->open($case->id, $run->primary_step_instance_id, $reviewer->id, 'Expert private correspondence', 'Message', false, $run->lock_version, $this->key());
        self::assertTrue(app(Tickets::class)->canAccess($reviewer, $ticket));
        $case = $this->act($case, 'approve', [], $reviewer);
        self::assertFalse(app(Tickets::class)->canAccess($reviewer, $ticket->fresh()));
        $this->actingAs($reviewer)->get(route('tickets.show', $ticket))->assertNotFound();
        $this->post(route('tickets.reply', $ticket), ['body' => 'Not authorized now'])->assertForbidden();
    }
}
