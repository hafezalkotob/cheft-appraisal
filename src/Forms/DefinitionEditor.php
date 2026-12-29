<?php

namespace Cheft\Appraisal\Forms;

use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Cheft\Appraisal\Models\Next\FormField;
use Cheft\Appraisal\Workflow\WorkflowAuthorizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Direct edits to shared definitions; submitted answers keep their own values and metadata. */
final class DefinitionEditor
{
    public function __construct(private readonly WorkflowAuthorizer $authorizer) {}

    public function createField(int $actorId, string $code, array $data): Field
    {
        $this->authorize($actorId);

        return DB::transaction(function () use ($actorId, $code, $data): Field {
            $this->authorize($actorId);
            $this->code($code, 'appraisal_fields');

            return Field::create(FormSchema::definition($data) + ['code' => $code])->refresh();
        }, 3);
    }

    public function saveField(int $fieldId, int $actorId, string $editToken, array $data): Field
    {
        $this->authorize($actorId);

        return DB::transaction(function () use ($fieldId, $actorId, $editToken, $data): Field {
            $this->lockFormsForField($fieldId);
            $field = Field::query()->lockForUpdate()->findOrFail($fieldId);
            $this->authorize($actorId);
            $this->expectToken($editToken, $this->fieldToken($field));
            if (isset($data['code']) && $data['code'] !== $field->code) {
                $this->reject('code', 'immutable_identity');
            }
            $definition = FormSchema::definition($data);
            if ($definition['type'] === 'image' && FormField::where('field_id', $fieldId)->whereHas('form', fn ($query) => $query->where('scope', 'expert'))->exists()) {
                $this->reject('type', 'image_applicant_scope');
            }
            if ($definition['type'] === 'separator' && FormField::where('field_id', $fieldId)->where('required', true)->exists()) {
                $this->reject('type', 'separator_required');
            }
            $field->fill($definition)->save();

            return $field->refresh();
        }, 3);
    }

    public function deleteField(int $fieldId, int $actorId): void
    {
        $this->authorize($actorId);
        DB::transaction(function () use ($fieldId, $actorId): void {
            $forms = $this->lockFormsForField($fieldId);
            $field = Field::query()->lockForUpdate()->findOrFail($fieldId);
            $this->authorize($actorId);
            FormField::where('field_id', $fieldId)->delete();
            $field->forceFill(['active' => false])->save();
            $field->delete();
            foreach ($forms as $form) {
                $form->touch();
            }
        }, 3);
    }

    public function createForm(int $actorId, string $scope, string $title, array $categoryIds = [], ?string $code = null): Form
    {
        $this->authorize($actorId);

        return DB::transaction(function () use ($actorId, $scope, $title, $categoryIds, $code): Form {
            $this->authorize($actorId);
            Validator::make(['scope' => $scope, 'title' => $title], [
                'scope' => ['required', Rule::in(Form::SCOPES)], 'title' => ['required', 'string', 'max:200'],
            ])->validate();
            $categoryIds = $this->categoryIds($categoryIds);
            $this->lockCategories($categoryIds);
            $code ??= 'form_'.Str::lower(Str::random(20));
            $this->code($code, 'appraisal_forms');
            $form = Form::create(['scope' => $scope, 'title' => $title, 'code' => $code, 'active' => true]);
            $this->connectCategories($form, $categoryIds);

            return $form->refresh();
        }, 3);
    }

    public function saveForm(int $formId, int $actorId, string $editToken, array $data, array $rows): Form
    {
        $this->authorize($actorId);

        return DB::transaction(function () use ($formId, $actorId, $editToken, $data, $rows): Form {
            $data = Validator::make($data, [
                'title' => ['required', 'string', 'max:200'],
                'description' => ['nullable', 'string', 'max:10000'],
                'active' => ['required', 'boolean'],
                'category_ids' => ['present', 'array', 'max:100'],
                'category_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
                'code' => ['sometimes', 'string'], 'scope' => ['sometimes', 'string'],
            ])->validate();
            $categoryIds = $this->categoryIds($data['category_ids']);
            $form = $this->lockForm($formId, $categoryIds);
            $this->authorize($actorId);
            $existing = $form->fields()->orderBy('id')->lockForUpdate()->get();
            $rows = FormSchema::rows($rows);
            $fields = Field::withTrashed()->whereIn('id', array_unique([...$existing->pluck('field_id')->all(), ...array_column($rows, 'field_id')]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $this->expectToken($editToken, $this->formToken($form));
            foreach (['scope', 'code'] as $identity) {
                if (isset($data[$identity]) && $data[$identity] !== $form->$identity) {
                    $this->reject($identity, 'immutable_identity');
                }
            }
            foreach ($rows as $index => $row) {
                $field = $fields->get($row['field_id']);
                if (! $field || $field->trashed() || ! $field->active) {
                    $this->reject('fields.'.$index.'.field_id', 'deleted_field_unavailable');
                }
                FormSchema::definition($field->attributesToArray());
                if ($field->type === 'image' && $form->scope !== 'applicant') {
                    $this->reject('fields.'.$index.'.field_id', 'image_applicant_scope');
                }
                if ($field->type === 'separator' && $row['required']) {
                    $this->reject('fields.'.$index.'.required', 'separator_required');
                }
            }
            $form->fill(['title' => $data['title'], 'description' => $data['description'] ?? null, 'active' => (bool) $data['active']])->save();
            FormField::where('form_id', $form->id)->delete();
            foreach ($rows as $row) {
                FormField::create($row + ['form_id' => $form->id]);
            }
            $this->connectCategories($form, $categoryIds);
            $form->touch();

            return $form->refresh();
        }, 3);
    }

    public function cloneForm(int $formId, int $actorId): Form
    {
        $this->authorize($actorId);

        return DB::transaction(function () use ($formId, $actorId): Form {
            $source = $this->lockForm($formId);
            $this->authorize($actorId);
            $rows = $source->fields()->with('field')->orderBy('id')->lockForUpdate()->get();
            Field::withTrashed()->whereIn('id', $rows->pluck('field_id'))->orderBy('id')->lockForUpdate()->get();
            $copy = Form::create([
                'code' => 'form_'.Str::lower(Str::random(20)), 'scope' => $source->scope,
                'title' => mb_substr(__('appraisal::definitions.copy_of', ['title' => $source->title]), 0, 200),
                'description' => $source->description, 'active' => $source->active,
            ]);
            foreach ($rows as $row) {
                if ($row->field && ! $row->field->trashed() && $row->field->active) {
                    FormField::create($row->only(['field_id', 'required', 'position', 'presentation']) + ['form_id' => $copy->id]);
                }
            }

            return $copy->refresh();
        }, 3);
    }

    public function deleteForm(int $formId, int $actorId): void
    {
        $this->authorize($actorId);
        DB::transaction(function () use ($formId, $actorId): void {
            $form = $this->lockForm($formId);
            $this->authorize($actorId);
            $form->categories()->detach();
            $form->forceFill(['active' => false])->save();
            $form->delete();
        }, 3);
    }

    public function fieldToken(Field $field): string
    {
        return FormSchema::token($field->getAttributes());
    }

    public function formToken(Form $form): string
    {
        $form->loadMissing(['fields.field', 'categories']);

        return FormSchema::token([
            $form->getAttributes(),
            $form->fields->sortBy('id')->map(fn (FormField $row): array => [$row->getAttributes(), $row->field?->getAttributes()])->values()->all(),
            $form->categories->sortBy('id')->pluck('id')->values()->all(),
        ]);
    }

    public function preview(Form $form): array
    {
        return FormSchema::forForm($form);
    }

    private function lockFormsForField(int $fieldId): Collection
    {
        return Form::withTrashed()->whereIn('id', FormField::where('field_id', $fieldId)->select('form_id'))->orderBy('id')->lockForUpdate()->get();
    }

    private function lockForm(int $formId, array $newCategoryIds = []): Form
    {
        $currentIds = DB::table('appraisal_category_forms')->where('form_id', $formId)->pluck('category_id')->all();
        $this->lockCategories(array_values(array_unique([...$currentIds, ...$newCategoryIds])), false);

        return Form::query()->lockForUpdate()->findOrFail($formId);
    }

    private function categoryIds(array $categoryIds): array
    {
        Validator::make(['category_ids' => $categoryIds], [
            'category_ids' => ['array', 'max:100'], 'category_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ])->validate();

        return array_map('intval', array_values($categoryIds));
    }

    private function lockCategories(array $categoryIds, bool $requireAvailable = true): void
    {
        $categories = CategoryRecord::withTrashed()->whereIn('id', $categoryIds)->orderBy('id')->lockForUpdate()->get();
        if ($categories->count() !== count($categoryIds) || ($requireAvailable && $categories->contains(fn (CategoryRecord $category): bool => $category->trashed()))) {
            $this->reject('category_ids', 'invalid_category');
        }
    }

    private function connectCategories(Form $form, array $categoryIds): void
    {
        if (CategoryRecord::whereIn('id', $categoryIds)->count() !== count($categoryIds)) {
            $this->reject('category_ids', 'invalid_category');
        }
        DB::table('appraisal_category_forms')->whereIn('category_id', $categoryIds)->where('scope', $form->scope)->delete();
        $form->categories()->sync(array_fill_keys($categoryIds, ['scope' => $form->scope]));
    }

    private function authorize(int $actorId): void
    {
        $this->authorizer->authorize($actorId, 'appraisal.definitions.edit');
    }

    private function code(string $code, string $table): void
    {
        $rules = ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/', Rule::unique($table, 'code')];
        if ($table === 'appraisal_fields') {
            $rules[] = Rule::notIn(FormSchema::RESERVED_KEYS);
        }
        Validator::make(['code' => $code], ['code' => $rules])->validate();
    }

    private function expectToken(string $expected, string $actual): void
    {
        if (! hash_equals($actual, $expected)) {
            $this->reject('edit_token', 'stale_editor');
        }
    }

    private function reject(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => __('appraisal::definitions.'.$message)]);
    }
}
