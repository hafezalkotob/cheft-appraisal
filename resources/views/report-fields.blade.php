@php
    $reportRows = [];

    foreach (\Cheft\Appraisal\Fields::all() as $group) {
        foreach ($group['fields'] as $key => $field) {
            $value = $fields[$key] ?? null;

            if (filled($value)) {
                $reportRows[] = [
                    'label' => $field[0],
                    'value' => \Cheft\Appraisal\Fields::display(
                        $key,
                        $value
                    ),
                ];
            }
        }
    }
@endphp

<x-ui.table :caption="__('appraisal::ui.final_report_fields')">
    <x-slot:head>
        <tr>
            <th scope="col">
                {{ __('appraisal::ui.field_name') }}
            </th>

            <th scope="col">
                {{ __('appraisal::ui.appraisal_information') }}
            </th>
        </tr>
    </x-slot:head>

    @forelse ($reportRows as $row)
        <tr>
            <th scope="row">{{ $row['label'] }}</th>
            <td class="ap-pre">{{ $row['value'] }}</td>
        </tr>
    @empty
        <tr>
            <td colspan="2">
                {{ __('appraisal::ui.empty_report_fields') }}
            </td>
        </tr>
    @endforelse
</x-ui.table>