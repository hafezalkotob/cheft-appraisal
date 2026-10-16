<?php

namespace Cheft\Appraisal\Http;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingsController
{
    public function update(Request $r)
    {
        $rules = ['max_images' => 'required|integer|min:1|max:30', 'max_image_kb' => 'required|integer|min:512|max:51200'];
        $data = $r->validate($rules);
        DB::transaction(function () use ($data) {
            foreach ($data as $key => $value) {
                Setting::updateOrCreate(['group' => 'appraisal', 'key' => $key], ['value' => (string) ($value ?? '')]);
            }
        });

        return back()->with(
            'status',
            __('appraisal::ui.settings_saved')
        );
    }
}
