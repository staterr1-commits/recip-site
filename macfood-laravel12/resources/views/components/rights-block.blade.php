@props(['attribution'])
@php($rows = $attribution->rightsBlock())
{{-- Rights are shown only as the decisions recorded for this source: what was
     decided, for which jurisdiction and when. No legal conclusion is added. --}}
@if ($rows)
    <section aria-labelledby="rights-heading" {{ $attributes->merge(['class' => 'rounded-xl border border-stone-200 bg-white p-5']) }}>
        <h2 id="rights-heading" class="text-lg font-bold text-stone-900">Rights review</h2>
        <table class="mt-3 w-full text-left text-sm">
            <thead class="text-stone-500">
                <tr><th scope="col" class="py-1 pr-4 font-semibold">Part</th><th scope="col" class="py-1 pr-4 font-semibold">Jurisdiction</th><th scope="col" class="py-1 pr-4 font-semibold">Decision</th><th scope="col" class="py-1 font-semibold">Date</th></tr>
            </thead>
            <tbody class="divide-y divide-stone-100 text-stone-800">
                @foreach ($rows as $row)
                    <tr>
                        <td class="py-1 pr-4">{{ $row['component'] }}</td>
                        <td class="py-1 pr-4">{{ $row['jurisdiction'] }}</td>
                        <td class="py-1 pr-4">{{ $row['status'] }}{{ $row['license'] ? ' ('.$row['license'].')' : '' }}</td>
                        <td class="py-1">{{ $row['decided_on'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif
