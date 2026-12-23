<div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
    <table class="min-w-full divide-y divide-gray-200 text-left text-sm dark:divide-white/10">
        <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:bg-white/5">
            <tr>@foreach ($headers as $header)<th class="whitespace-nowrap px-4 py-3 font-semibold">{{ $header }}</th>@endforeach</tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($rows as $row)
                <tr>@foreach ($row as $cell)<td class="max-w-xs whitespace-nowrap px-4 py-3 text-gray-700 dark:text-gray-200">{{ $cell }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headers) }}" class="px-4 py-8 text-center text-gray-500">No records found for this partner.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
