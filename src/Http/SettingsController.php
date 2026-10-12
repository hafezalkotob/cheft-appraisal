<?php

namespace Cheft\Appraisal\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Models\Setting;

class SettingsController
{
    public function update(Request $r)
    {
        $rules = ['max_images' => 'required|integer|min:1|max:30', 'max_image_kb' => 'required|integer|min:512|max:51200'];
        foreach (config('appraisal.messages') as $event => $variables) {
            $rules[$event.'_provider'] = ['required', Rule::in(['smsir','iranpayamak'])];
            $rules[$event.'_pattern'] = 'nullable|string|max:100';
            foreach ($variables as $variable) { $rules[$event.'_mapping.'.$variable] = 'required|string|max:50|regex:/\A[A-Za-z0-9_]+\z/'; }
        }
        $data = $r->validate($rules);
        DB::transaction(function () use ($data) {
            foreach ($data as $key => $value) {
                if (str_ends_with($key, '_mapping')) {
                    $event = substr($key, 0, -8);
                    $value = json_encode(array_intersect_key($value, array_flip(config('appraisal.messages.'.$event))), JSON_THROW_ON_ERROR);
                }
                Setting::updateOrCreate(['group' => 'appraisal', 'key' => $key], ['value' => (string) ($value ?? '')]);
            }
        });
        return back()->with(
            'status',
            __('appraisal::ui.settings_saved')
        );
    }
}
