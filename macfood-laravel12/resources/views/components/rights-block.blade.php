@props(['attribution'])
@php($rows = $attribution->rightsBlock())
{{-- Rights are shown only as the decisions recorded for this source: what was
     decided, for which jurisdiction and when. No legal conclusion is added. --}}
@if ($rows)
    <section aria-labelledby="rights-heading" {{ $attributes->merge(['class' => 'mf-panel']) }}>
        <h2 id="rights-heading">Rights review</h2>
        <table>
            <thead><tr><th scope="col">Part</th><th scope="col">Jurisdiction</th><th scope="col">Decision</th><th scope="col">Date</th></tr></thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td>{{ $row['component'] }}</td>
                        <td>{{ $row['jurisdiction'] }}</td>
                        <td>{{ $row['status'] }}{{ $row['license'] ? ' ('.$row['license'].')' : '' }}</td>
                        <td>{{ $row['decided_on'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif
