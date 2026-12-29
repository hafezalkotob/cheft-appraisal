<?php

namespace Cheft\Appraisal\Tests;

use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\StepInstance;
use Cheft\Appraisal\Tests\Support\IsolatedDatabaseTestCase;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/Support/IsolatedDatabaseTestCase.php';

final class DefinitionEditorTest extends IsolatedDatabaseTestCase
{
    private DefinitionEditor $editor;

    private EditorAuthorizer $authorizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorizer = new EditorAuthorizer;
        $this->editor = new DefinitionEditor($this->authorizer);
    }

    private function field(string $type = 'number', array $overrides = []): Field
    {
        return $this->editor->createField(1, 'sample', array_replace(['label' => 'Sample', 'type' => $type, 'unit' => null, 'options' => [], 'validation' => [], 'active' => true], $overrides));
    }

    private function form(Field $field, string $scope = 'applicant'): Form
    {
        $form = $this->editor->createForm(1, $scope, 'Test form', [1]);

        return $this->editor->saveForm($form->id, 1, $this->editor->formToken($form), ['title' => 'Test form', 'active' => true, 'category_ids' => [1]], [['field_id' => $field->id, 'required' => true, 'position' => 0, 'presentation' => []]]);
    }

    public function test_direct_save_updates_shared_fields_and_attaches_one_form_to_multiple_categories(): void
    {
        $field = $this->field(overrides: ['unit' => 'cm']);
        $form = $this->form($field);
        $other = CategoryRecord::create(['name' => 'Carpet']);
        $expert = $this->form($field, 'expert');
        $this->editor->saveForm($form->id, 1, $this->editor->formToken($form), ['title' => 'Shared applicant form', 'active' => true, 'category_ids' => [1, $other->id]], [['field_id' => $field->id, 'required' => true, 'position' => 0]]);
        self::assertEquals($form->id, CategoryRecord::findOrFail(1)->activeForm('applicant')->id);
        self::assertEquals($form->id, $other->fresh()->activeForm('applicant')->id);
        self::assertEquals($expert->id, CategoryRecord::findOrFail(1)->activeForm('expert')->id);
        $this->editor->saveField($field->id, 1, $this->editor->fieldToken($field), ['label' => 'Length', 'type' => 'number', 'unit' => 'mm', 'active' => true]);
        self::assertSame('mm', FormSchema::forForm($form->fresh())['fields'][0]['unit']);
        self::assertSame('mm', FormSchema::forForm($expert->fresh())['fields'][0]['unit']);
        self::assertSame(1, Field::count());
    }

    public function test_cloned_form_is_independent_and_has_no_category_connections(): void
    {
        $form = $this->form($this->field());
        $copy = $this->editor->cloneForm($form->id, 1);
        self::assertNotSame($form->id, $copy->id);
        self::assertNotSame($form->code, $copy->code);
        self::assertSame(0, $copy->categories()->count());
        self::assertSame($form->fields()->first()->field_id, $copy->fields()->first()->field_id);
        $this->editor->saveForm($copy->id, 1, $this->editor->formToken($copy), ['title' => 'Copy', 'active' => true, 'category_ids' => []], []);
        self::assertSame(1, $form->fields()->count());
        self::assertSame(0, $copy->fields()->count());
    }

    public function test_stale_form_token_preserves_saved_rows_even_with_the_same_second_timestamp(): void
    {
        $field = $this->field();
        $form = $this->editor->createForm(1, 'expert', 'Test');
        $old = $this->editor->formToken($form);
        $this->editor->saveForm($form->id, 1, $old, ['title' => 'Test', 'active' => true, 'category_ids' => []], [['field_id' => $field->id, 'required' => false, 'position' => 0]]);
        try {
            $this->editor->saveForm($form->id, 1, $old, ['title' => 'Stale', 'active' => true, 'category_ids' => []], []);
            self::fail('A stale token must not erase the new row.');
        } catch (ValidationException $error) {
            self::assertArrayHasKey('edit_token', $error->errors());
            self::assertSame(1, $form->fields()->count());
        }
    }

    public function test_failed_replace_with_deleted_or_duplicate_field_keeps_previous_rows(): void
    {
        $field = $this->field();
        $form = $this->form($field);
        $removed = $this->editor->createField(1, 'removed', ['label' => 'Removed', 'type' => 'text']);
        $this->editor->deleteField($removed->id, 1);
        foreach ([[$removed->id], [$field->id, $field->id]] as $ids) {
            try {
                $this->editor->saveForm($form->id, 1, $this->editor->formToken($form->fresh()), ['title' => 'Test', 'active' => true, 'category_ids' => [1]], array_map(fn ($id) => ['field_id' => $id, 'required' => false, 'position' => 0], $ids));
                self::fail('Invalid rows must not replace the valid form.');
            } catch (ValidationException) {
                self::assertSame([$field->id], $form->fields()->pluck('field_id')->all());
            }
        }
    }

    public function test_complete_and_partial_answers_have_different_required_rules_but_identical_types(): void
    {
        $schema = FormSchema::forForm($this->form($this->field()));
        self::assertSame([], (new FormSchema)->answers($schema, [], false));
        self::assertSame(['sample' => 12.5], (new FormSchema)->answers($schema, ['sample' => '12.5']));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, ['sample' => 'not a number'], false);
    }

    public function test_unknown_answer_keys_cannot_be_submitted_even_for_a_partial_draft(): void
    {
        $schema = FormSchema::forForm($this->form($this->field()));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, ['other_field' => 'secret'], false);
    }

    public function test_required_boolean_accepts_an_explicit_false_answer(): void
    {
        $schema = FormSchema::forForm($this->form($this->field('checkbox')));
        self::assertSame(['sample' => false], (new FormSchema)->answers($schema, ['sample' => '0']));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, []);
    }

    public function test_multiselect_checks_stable_option_keys_and_duplicate_values(): void
    {
        $schema = FormSchema::forForm($this->form($this->field('multiselect', ['options' => [['key' => 'a', 'label' => 'Alpha'], ['key' => 'b', 'label' => 'Beta']]])));
        self::assertSame(['sample' => ['a', 'b']], (new FormSchema)->answers($schema, ['sample' => ['a', 'b']]));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, ['sample' => ['a', 'a']]);
    }

    public function test_string_options_do_not_accept_unknown_or_nested_payloads(): void
    {
        $schema = FormSchema::forForm($this->form($this->field('select', ['options' => [['key' => 'a', 'label' => 'Alpha']]])));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, ['sample' => ['a']]);
    }

    public function test_custom_rule_strings_and_unknown_validation_keys_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->editor->createField(1, 'unsafe', ['label' => 'Unsafe', 'type' => 'text', 'validation' => ['rules' => 'exists:users,mobile']]);
    }

    public function test_dates_require_real_canonical_dates(): void
    {
        $schema = FormSchema::forForm($this->form($this->field('date')));
        self::assertSame(['sample' => '2026-12-27'], (new FormSchema)->answers($schema, ['sample' => '2026-12-27']));
        $this->expectException(ValidationException::class);
        (new FormSchema)->answers($schema, ['sample' => '2026-02-31']);
    }

    public function test_empty_form_is_immediately_usable_without_publication(): void
    {
        $form = $this->editor->createForm(1, 'expert', 'Empty', [1]);
        self::assertSame([], (new FormSchema)->answers(FormSchema::forForm($form), []));
        self::assertSame($form->id, CategoryRecord::findOrFail(1)->activeForm('expert')->id);
        self::assertSame(0, DB::table('appraisal_applicant_submissions')->count());
    }

    public function test_loaded_field_token_rejects_an_interleaved_save(): void
    {
        $field = $this->field();
        $loaded = $field->fresh();
        $token = $this->editor->fieldToken($loaded);
        $this->editor->saveField($field->id, 1, $token, ['label' => 'Changed', 'type' => 'number']);
        self::assertSame($token, $this->editor->fieldToken($loaded));
        self::assertNotSame($token, $this->editor->fieldToken($field->fresh()));
        $this->expectException(ValidationException::class);
        $this->editor->saveField($field->id, 1, $token, ['label' => 'Stale', 'type' => 'text']);
    }

    public function test_definition_mutations_require_edit_permission(): void
    {
        $this->authorizer->allow = false;
        $this->expectException(AuthorizationException::class);
        $this->editor->createField(1, 'forbidden', ['label' => 'Forbidden', 'type' => 'text']);
    }
}

final class EditorAuthorizer implements WorkflowAuthorizer
{
    public bool $allow = true;

    public function authorize(int $actorId, string $ability, ?CaseFile $case = null, ?StepInstance $step = null): void
    {
        if (! $this->allow) {
            throw new AuthorizationException;
        }
    }

    public function knownAbility(string $ability): bool
    {
        return true;
    }
}
