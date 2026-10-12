@php
    $comparisonRows = [];

    foreach (\Cheft\Appraisal\Fields::all() as $group) {
        foreach ($group['fields'] as $key => $field) {
            $declaredValue = $case->declared[$key] ?? null;
            $finalValue = $finalFields[$key] ?? null;

            if (filled($declaredValue) || filled($finalValue)) {
                $comparisonRows[] = [
                    'label' => $field[0],
                    'declared' => \Cheft\Appraisal\Fields::display(
                        $key,
                        $declaredValue
                    ),
                    'final' => \Cheft\Appraisal\Fields::display(
                        $key,
                        $finalValue
                    ),
                ];
            }
        }
    }
@endphp

<x-ui.table :caption="__('appraisal::ui.compare_information')">
    <x-slot:head>
        <tr>
            <th scope="col">
                {{ __('appraisal::ui.field_name') }}
            </th>

            <th scope="col">
                {{ __('appraisal::ui.applicant_declaration') }}
            </th>

            <th scope="col">
                {{ $finalLabel
                    ?? __('appraisal::ui.appraisal_information') }}
            </th>
        </tr>
    </x-slot:head>

    @forelse ($comparisonRows as $row)
        <tr>
            <th scope="row">{{ $row['label'] }}</th>

            <td class="ap-pre">{{ $row['declared'] }}</td>

            <td class="ap-pre">{{ $row['final'] }}</td>
        </tr>
    @empty
        <tr>
            <td colspan="3">
                {{ __('appraisal::ui.empty_comparison') }}
            </td>
        </tr>
    @endforelse
</x-ui.table>