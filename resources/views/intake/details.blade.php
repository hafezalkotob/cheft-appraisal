<x-ui.section :title="__('appraisal::intake.request_details')">
    <dl class="ui-detail-list">
        <div class="ui-detail-item"><dt>{{ __('appraisal::intake.artwork') }}</dt><dd>{{ $record['title'] }}</dd></div>
        <div class="ui-detail-item"><dt>{{ __('appraisal::intake.category') }}</dt><dd>{{ $record['category_name'] }}</dd></div>
        <div class="ui-detail-item"><dt>{{ __('appraisal::intake.capacity') }}</dt><dd>{{ __('appraisal::intake.'.$record['capacity']) }}</dd></div>
        <div class="ui-detail-item"><dt>{{ __('appraisal::intake.declared_value_rial') }}</dt><dd>{{ $record['declared_price_known'] ? number_format($record['declared_value_rial'] ?? 0) : __('appraisal::intake.price_unknown') }}</dd></div>
        @foreach($record['schema']['fields'] ?? [] as $field)
            @if($field['type'] === 'separator')
                <div class="ui-detail-item"><dt>{{ $field['label'] }}</dt><dd>—</dd></div>
            @elseif($field['type'] === 'image')
                @php
                    $attachment = collect($record['images'])->firstWhere('id', (int)($record['answers'][$field['input_key']] ?? 0));
                @endphp
                <div class="ui-detail-item"><dt>{{ $field['label'] }}</dt><dd>@if($attachment)<a href="{{ $attachment['url'] }}" target="_blank" rel="noopener">{{ __('appraisal::intake.view_image') }}</a>@else — @endif</dd></div>
            @else
                @php
                    $value = $record['answers'][$field['input_key']] ?? null;
                    $choices = array_column($field['options'] ?? [], 'label', 'key');
                    if (is_array($value)) { $display = implode('، ', array_map(fn($item) => is_scalar($item) ? ($choices[(string)$item] ?? (string)$item) : '—', $value)); }
                    elseif (is_bool($value)) { $display = __('appraisal::intake.'.($value ? 'yes' : 'no')); }
                    else { $display = is_scalar($value) ? ($choices[(string)$value] ?? (string)$value) : '—'; }
                @endphp
                <div class="ui-detail-item"><dt>{{ $field['label'] }} @if(filled($field['unit'] ?? null))({{ $field['unit'] }})@endif</dt><dd>{{ $display }}</dd></div>
            @endif
        @endforeach
    </dl>
</x-ui.section>
