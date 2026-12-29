<?php

namespace Cheft\Appraisal\Http;

use App\Models\Setting;
use App\Models\User;
use Cheft\Appraisal\Intake\CaseAccess;
use Cheft\Appraisal\Models\Next\CategoryExpert;
use Cheft\Appraisal\Models\Next\CategoryRecord;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SettingsController
{
    public function __construct(private readonly CaseAccess $access) {}

    public function update(Request $request)
    {
        $data = $request->validate(['max_images' => 'required|integer|min:1|max:30', 'max_image_kb' => 'required|integer|min:512|max:51200',
            'registration_fee' => 'required|integer|min:0|max:100000000000', 'visit_fee' => 'required|integer|min:0|max:100000000000']);
        DB::transaction(function () use ($data): void {
            foreach ($data as $key => $value) {
                Setting::updateOrCreate(['group' => 'appraisal', 'key' => $key], ['value' => (string) $value]);
            }
        });

        return back()->with('status', __('appraisal::ui.settings_saved'));
    }

    public function categories(Request $request)
    {
        $category = $request->filled('edit') ? CategoryRecord::findOrFail($request->integer('edit')) : new CategoryRecord;
        $experts = $this->access->candidateUsers('appraisal.technical.review')->get()
            ->filter(fn ($user) => $this->access->candidateAllowed($user, 'appraisal.technical.review'));

        return view('appraisal::categories', [
            'categories' => CategoryRecord::withCount('forms')->orderBy('name')->get(), 'category' => $category,
            'experts' => $experts, 'selectedExperts' => $category->exists ? $category->experts()->where('active', true)->pluck('user_id')->all() : [],
        ]);
    }

    public function categorySave(Request $request, ?CategoryRecord $category = null)
    {
        $data = $request->validate(['name' => 'required|string|max:150', 'active' => 'required|boolean',
            'slug' => ['nullable', 'string', 'max:150', 'regex:/\A[\pL\pN][\pL\pN_-]*\z/u', Rule::unique('appraisal_categories', 'slug')->ignore($category?->id)],
            'expert_ids' => 'sometimes|array|max:200', 'expert_ids.*' => 'integer|distinct|exists:users,id']);
        if ($request->has('expert_ids')) {
            abort_unless($request->user()->can('appraisal.cases.assign'), 403);
        }
        $ids = array_map('intval', $data['expert_ids'] ?? []);
        $experts = User::whereIn('id', $ids)->get();
        abort_unless($experts->count() === count($ids), 422);
        foreach ($experts as $expert) {
            abort_unless(! $expert->isRestricted() && $expert->can('appraisal.technical.review'), 422);
        }
        DB::transaction(function () use ($request, $data, $ids, $category): void {
            $record = $category ? CategoryRecord::lockForUpdate()->findOrFail($category->id) : new CategoryRecord;
            $record->fill(['name' => $data['name'], 'active' => $data['active'], 'slug' => $data['slug'] ?? $record->slug])->save();
            if ($request->user()->can('appraisal.cases.assign')) {
                $record->experts()->whereNotIn('user_id', $ids)->update(['active' => false]);
                foreach ($ids as $id) {
                    $expert = CategoryExpert::firstOrNew(['category_id' => $record->id, 'user_id' => $id]);
                    if (! $expert->exists) {
                        $expert->added_by = $request->user()->id;
                    }
                    $expert->active = true;
                    $expert->save();
                }
            }
        });

        return to_route('panel.appraisal.categories')->with('status', __('appraisal::ui.settings_saved'));
    }

    public function categoryDelete(CategoryRecord $category)
    {
        DB::transaction(function () use ($category): void {
            $category = CategoryRecord::lockForUpdate()->findOrFail($category->id);
            $category->forceFill(['active' => false])->save();
            $category->delete();
        });

        return to_route('panel.appraisal.categories')->with('status', __('appraisal::flow.category_deleted'));
    }
}
