<?php

namespace Cheft\Appraisal\Http;

use Cheft\Appraisal\Forms\DefinitionEditor;
use Cheft\Appraisal\Forms\FormSchema;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Cheft\Appraisal\Models\Next\Field;
use Cheft\Appraisal\Models\Next\Form;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class DefinitionsController
{
    public function __construct(private readonly DefinitionEditor $editor) {}

    public function index(Request $request)
    {
        abort_unless(Schema::hasTable('appraisal_fields') && Schema::hasTable('appraisal_forms'), 503);
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'tab' => ['nullable', Rule::in(['fields', 'forms'])]]);
        $q = trim($filters['q'] ?? '');
        $tab = $filters['tab'] ?? 'fields';

        return view('appraisal::definitions.index', [
            'fields' => Field::when($q !== '', fn ($query) => $query->where('label', 'like', '%'.$q.'%'))->orderBy('label')->paginate(15, ['*'], 'fields_page')->withQueryString(),
            'forms' => Form::with('categories')->withCount('fields')->when($q !== '', fn ($query) => $query->where('title', 'like', '%'.$q.'%'))->orderBy('title')->paginate(15, ['*'], 'forms_page')->withQueryString(),
            'categories' => CategoryRecord::orderBy('name')->get(), 'types' => FormSchema::TYPES, 'q' => $q, 'tab' => $tab,
        ]);
    }

    public function storeField(Request $request)
    {
        $code = $request->validate(['code' => ['nullable', 'string', 'max:100']])['code'] ?? null;
        $field = $this->editor->createField((int) $request->user()->id, $code ?: 'f_'.Str::lower(Str::random(12)), $this->fieldData($request));

        return to_route('panel.appraisal.definitions.fields.show', $field->id)->with('status', __('appraisal::definitions.saved'));
    }

    public function field(int $field)
    {
        $record = Field::findOrFail($field);

        return view('appraisal::definitions.field', ['field' => $record, 'types' => FormSchema::TYPES, 'editToken' => $this->editor->fieldToken($record)]);
    }

    public function saveField(Request $request, int $field)
    {
        $this->editor->saveField($field, (int) $request->user()->id, $this->editToken($request), $this->fieldData($request));

        return to_route('panel.appraisal.definitions.fields.show', $field)->with('status', __('appraisal::definitions.saved'));
    }

    public function deleteField(Request $request, int $field)
    {
        $this->editor->deleteField($field, (int) $request->user()->id);

        return to_route('panel.appraisal.definitions.index', ['tab' => 'fields'])->with('status', __('appraisal::definitions.field_deleted'));
    }

    public function storeForm(Request $request)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'], 'scope' => ['required', Rule::in(['applicant', 'expert'])],
            'category_ids' => ['sometimes', 'array', 'max:100'], 'category_ids.*' => ['integer', 'distinct', 'min:1'],
            'code' => ['nullable', 'string', 'max:100'],
        ]);
        $form = $this->editor->createForm((int) $request->user()->id, $data['scope'], $data['title'], $data['category_ids'] ?? [], $data['code'] ?? null);

        return to_route('panel.appraisal.definitions.forms.show', $form->id)->with('status', __('appraisal::definitions.created'));
    }

    public function form(int $form)
    {
        $record = Form::with('categories', 'fields.field')->findOrFail($form);

        return view('appraisal::definitions.form', [
            'form' => $record, 'editToken' => $this->editor->formToken($record),
            'categories' => CategoryRecord::orderBy('name')->get(),
            'bank' => Field::where('active', true)->whereIn('type', FormSchema::TYPES)->orderBy('label')->get(),
        ]);
    }

    public function saveForm(Request $request, int $form)
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:10000'], 'active' => ['required', 'boolean'],
            'category_ids' => ['sometimes', 'array', 'max:100'], 'category_ids.*' => ['integer', 'distinct', 'min:1'],
            'fields' => ['sometimes', 'array', 'max:100'], 'fields.*' => ['array:field_id,required,position,help,placeholder,remove'], 'fields.*.remove' => ['sometimes', 'boolean'],
        ]);
        $rows = [];
        foreach ($data['fields'] ?? [] as $index => $row) {
            if (($row['remove'] ?? false) || empty($row['field_id'])) {
                continue;
            }
            $rows[$index] = [
                'field_id' => $row['field_id'], 'required' => $row['required'] ?? false, 'position' => $row['position'] ?? count($rows),
                'presentation' => ['help' => $row['help'] ?? null, 'placeholder' => $row['placeholder'] ?? null],
            ];
        }
        $this->editor->saveForm($form, (int) $request->user()->id, $this->editToken($request), [
            'title' => $data['title'], 'description' => $data['description'] ?? null, 'active' => $data['active'], 'category_ids' => $data['category_ids'] ?? [],
        ], $rows);

        return to_route('panel.appraisal.definitions.forms.show', $form)->with('status', __('appraisal::definitions.saved'));
    }

    public function cloneForm(Request $request, int $form)
    {
        $created = $this->editor->cloneForm($form, (int) $request->user()->id);

        return to_route('panel.appraisal.definitions.forms.show', $created->id)->with('status', __('appraisal::definitions.copied'));
    }

    public function deleteForm(Request $request, int $form)
    {
        $this->editor->deleteForm($form, (int) $request->user()->id);

        return to_route('panel.appraisal.definitions.index', ['tab' => 'forms'])->with('status', __('appraisal::definitions.form_deleted'));
    }

    public function preview(Request $request, int $form, FormSchema $schema)
    {
        $record = Form::with('categories')->findOrFail($form);
        $snapshot = $this->editor->preview($record);
        $values = [];
        $messages = [];
        $checked = false;
        if ($request->isMethod('post')) {
            $data = $request->validate(['answers' => ['sometimes', 'array', 'max:100']]);
            try {
                $validationSchema = $snapshot;
                $validationSchema['fields'] = array_values(array_filter($snapshot['fields'], fn ($field) => $field['type'] !== 'image'));
                $values = $schema->answers($validationSchema, $data['answers'] ?? []);
                $checked = true;
            } catch (ValidationException $error) {
                $messages = $error->errors();
                $values = $data['answers'] ?? [];
            }
        }

        return view('appraisal::definitions.preview', compact('record', 'snapshot', 'values', 'messages', 'checked'));
    }

    private function editToken(Request $request): string
    {
        return $request->validate(['edit_token' => ['required', 'string', 'size:64']])['edit_token'];
    }

    private function fieldData(Request $request): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:200'], 'type' => ['required', Rule::in(FormSchema::TYPES)], 'unit' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:10000'], 'active' => ['required', 'boolean'],
            'options_text' => ['nullable', 'string', 'max:30000'], 'minimum' => ['nullable', 'numeric'], 'maximum' => ['nullable', 'numeric'], 'max_length' => ['nullable', 'integer'],
        ]);
        $options = [];
        foreach (preg_split('/\R/', $data['options_text'] ?? '') as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = explode('|', $line, 2);
            $options[] = ['key' => trim($parts[0]), 'label' => trim($parts[1] ?? $parts[0])];
        }

        return [
            'label' => $data['label'], 'type' => $data['type'], 'unit' => $data['unit'] ?? null, 'description' => $data['description'] ?? null, 'active' => $data['active'],
            'options' => $options, 'validation' => array_filter(['min' => $data['minimum'] ?? null, 'max' => $data['maximum'] ?? null, 'max_length' => $data['max_length'] ?? null], fn ($value) => $value !== null && $value !== ''),
        ];
    }
}
