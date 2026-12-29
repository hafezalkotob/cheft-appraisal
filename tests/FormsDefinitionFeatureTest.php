<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

final class FormsDefinitionFeatureTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    private User $manager;

    private CategoryRecord $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccess();
        Http::preventStrayRequests();
        Queue::fake();
        $this->manager = $this->makeUser(Role::SUPER_ADMIN);
        $this->category = CategoryRecord::create(['name' => 'Painting', 'active' => true]);
        $this->actingAs($this->manager);
    }

    public function test_appraisal_category_editor_blade_compiles_to_valid_php(): void
    {
        $source = file_get_contents(view('appraisal::categories')->getPath());
        $compiled = app('blade.compiler')->compileString($source);

        self::assertNotEmpty(token_get_all($compiled, TOKEN_PARSE));
    }

    private function endpoint(string $action, Field|Form|null $record = null): string
    {
        return route('panel.appraisal.definitions.'.$action, $record === null ? [] : [$record instanceof Field ? 'field' : 'form' => $record]);
    }

    private function fieldData(array $overrides = []): array
    {
        return array_replace(['label' => 'Length', 'type' => 'number', 'unit' => 'cm', 'description' => 'Original measurement', 'active' => true,
            'options_text' => '', 'minimum' => '', 'maximum' => '', 'max_length' => ''], $overrides);
    }

    private function field(string $code = 'length', array $overrides = []): Field
    {
        $response = $this->post($this->endpoint('fields.store'), ['code' => $code] + $this->fieldData($overrides))->assertSessionHasNoErrors();
        $field = Field::where('code', $code)->firstOrFail();
        $response->assertRedirect($this->endpoint('fields.show', $field));

        return $field;
    }

    private function form(string $scope = 'applicant', array $categories = []): Form
    {
        $this->post($this->endpoint('forms.store'), ['title' => 'Artwork '.$scope, 'scope' => $scope, 'category_ids' => $categories ?: [$this->category->id]])
            ->assertSessionHasNoErrors()->assertRedirect();

        return Form::where('scope', $scope)->latest('id')->firstOrFail();
    }

    private function saveForm(Form $form, array $rows, array $overrides = []): void
    {
        $this->post($this->endpoint('forms.save', $form), array_replace([
            'title' => $form->title, 'description' => 'Applicant details', 'active' => true,
            'category_ids' => [$this->category->id], 'edit_token' => app(DefinitionEditor::class)->formToken($form->fresh()), 'fields' => $rows,
        ], $overrides))->assertSessionHasNoErrors()->assertRedirect($this->endpoint('forms.show', $form));
    }

    private function row(Field $field, array $overrides = []): array
    {
        return array_replace(['field_id' => $field->id, 'required' => true, 'position' => 0, 'help' => 'Measure carefully', 'placeholder' => ''], $overrides);
    }

    public function test_definition_pages_and_mutations_require_permissions(): void
    {
        $this->actingAs($this->makeUser())->get($this->endpoint('index'))->assertForbidden();
        $this->post($this->endpoint('fields.store'), ['code' => 'forbidden'] + $this->fieldData())->assertForbidden();
        $this->assertDatabaseCount('appraisal_fields', 0);
    }

    public function test_field_and_form_are_usable_immediately_after_save_without_publication(): void
    {
        $field = $this->field();
        $form = $this->form();
        $this->saveForm($form, [$this->row($field)]);
        self::assertEquals($form->id, $this->category->fresh()->activeForm('applicant')->id);
        self::assertSame('cm', FormSchema::forForm($form->fresh())['fields'][0]['unit']);
        $this->get($this->endpoint('fields.show', $field))->assertOk()->assertSee('Length');
        $this->get($this->endpoint('forms.show', $form))->assertOk()->assertSee('Length')->assertSee('name="fields[0][field_id]"', false);
        $this->assertDatabaseCount('appraisal_fields', 1);
        $this->assertDatabaseCount('appraisal_forms', 1);
    }

    public function test_edit_permission_is_sufficient_without_publish_or_activate_permissions(): void
    {
        $actor = $this->makeUser(Role::ADMIN);
        $actor->role->permissions()->sync(Permission::whereIn('name', ['panel.access', 'appraisal.definitions.view', 'appraisal.definitions.edit'])->pluck('id'));
        $this->actingAs($actor->fresh());
        $field = $this->field();
        $form = $this->form();
        $this->saveForm($form, [$this->row($field)]);
        self::assertNotNull($this->category->fresh()->activeForm('applicant'));
    }

    public function test_field_is_shared_by_forms_and_form_is_shared_by_categories(): void
    {
        $other = CategoryRecord::create(['name' => 'Carpet']);
        $field = $this->field();
        $applicant = $this->form();
        $expert = $this->form('expert');
        $this->saveForm($applicant, [$this->row($field)], ['category_ids' => [$this->category->id, $other->id]]);
        $this->saveForm($expert, [$this->row($field, ['required' => false])]);
        self::assertSame(2, $applicant->categories()->count());
        self::assertEquals($applicant->id, $other->activeForm('applicant')->id);
        self::assertEquals($field->id, $expert->fields()->first()->field_id);
        self::assertFalse(FormSchema::forForm($expert->fresh())['fields'][0]['required']);
    }

    public function test_bad_form_rows_do_not_erase_the_existing_form(): void
    {
        $field = $this->field();
        $form = $this->form();
        $this->saveForm($form, [$this->row($field)]);
        $this->postJson($this->endpoint('forms.save', $form), ['title' => $form->title, 'active' => true, 'category_ids' => [$this->category->id],
            'edit_token' => app(DefinitionEditor::class)->formToken($form->fresh()), 'fields' => [$this->row($field, ['field_id' => 999999])]])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.0.field_id');
        self::assertEquals($field->id, $form->fields()->first()->field_id);
        $this->saveForm($form, []);
        self::assertSame(0, $form->fields()->count());
    }

    public function test_form_copy_is_independent_and_unassigned_until_saved_with_categories(): void
    {
        $form = $this->form();
        $this->saveForm($form, [$this->row($this->field())]);
        $this->post($this->endpoint('forms.clone', $form))->assertSessionHasNoErrors()->assertRedirect();
        $copy = Form::latest('id')->firstOrFail();
        self::assertNotSame($form->id, $copy->id);
        self::assertNotSame($form->code, $copy->code);
        self::assertSame(0, $copy->categories()->count());
        self::assertSame(1, $copy->fields()->count());
        self::assertEquals($form->id, $this->category->fresh()->activeForm('applicant')->id);
    }

    public function test_stale_field_editor_cannot_overwrite_a_saved_change(): void
    {
        $field = $this->field();
        $old = app(DefinitionEditor::class)->fieldToken($field);
        $this->post($this->endpoint('fields.save', $field), ['edit_token' => $old] + $this->fieldData(['unit' => 'mm']))->assertSessionHasNoErrors();
        $this->postJson($this->endpoint('fields.save', $field), ['edit_token' => $old] + $this->fieldData(['unit' => 'm']))
            ->assertUnprocessable()->assertJsonValidationErrors('edit_token');
        self::assertSame('mm', $field->fresh()->unit);
    }

    public function test_deleting_bank_field_and_form_removes_them_from_editors(): void
    {
        $field = $this->field();
        $form = $this->form();
        $this->saveForm($form, [$this->row($field)]);
        $this->delete($this->endpoint('fields.delete', $field))->assertRedirect();
        $this->assertSoftDeleted($field);
        self::assertSame([], FormSchema::forForm($form->fresh())['fields']);
        $this->delete($this->endpoint('forms.delete', $form))->assertRedirect();
        $this->assertSoftDeleted($form);
        self::assertNull($this->category->fresh()->activeForm('applicant'));
        $this->get($this->endpoint('forms.show', $form))->assertNotFound();
    }

    public function test_preview_validates_configured_types_without_creating_requests(): void
    {
        $field = $this->field();
        $form = $this->form();
        $this->saveForm($form, [$this->row($field)]);
        $this->get($this->endpoint('forms.preview', $form))->assertOk()->assertSee('Length');
        $this->post($this->endpoint('forms.preview.check', $form), ['answers' => ['length' => 'invalid']])
            ->assertOk()->assertViewHas('messages', fn ($messages) => isset($messages['answers.length']));
        $this->post($this->endpoint('forms.preview.check', $form), ['answers' => ['length' => 100]])
            ->assertOk()->assertViewHas('messages', []);
        $this->assertDatabaseCount('appraisal_cases', 0);
        $this->assertDatabaseCount('appraisal_applicant_submissions', 0);
    }

    public function test_image_input_is_available_for_applicant_forms_and_rejected_for_expert_forms(): void
    {
        $field = $this->field('proof', ['type' => 'image', 'unit' => '']);
        $applicant = $this->form();
        $this->saveForm($applicant, [$this->row($field)]);
        $this->get($this->endpoint('forms.preview', $applicant))->assertOk()->assertSee('type="file"', false);
        $expert = $this->form('expert');
        $this->postJson($this->endpoint('forms.save', $expert), ['title' => $expert->title, 'active' => true,
            'edit_token' => app(DefinitionEditor::class)->formToken($expert->fresh()), 'fields' => [$this->row($field)]])->assertUnprocessable();
        self::assertSame(0, $expert->fields()->count());
    }
}
