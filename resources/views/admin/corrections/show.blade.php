<x-layouts::app :title="__('Review revision')">
    @php($record = $correction->report ?? $correction->result)
    <div class="max-w-4xl space-y-5">
        <x-admin-header :title="__('Review revision')" :description="$record?->student?->name.' · '.ucfirst($correction->status)">
            <flux:button :href="route('admin.corrections.index')">{{ __('All corrections') }}</flux:button>
        </x-admin-header>
        @if (session('success')) <flux:callout variant="success">{{ session('success') }}</flux:callout> @endif
        @if ($errors->any()) <flux:callout variant="danger">{{ $errors->first() }}</flux:callout> @endif
        <p><strong>{{ $correction->requester?->name }}</strong> ? {{ $correction->created_at->format('j M Y, g:i a') }}<br>{{ $correction->reason }}</p>
        @if ($correction->reviewer)
            <flux:text>{{ ucfirst($correction->status) }} &middot; {{ $correction->reviewer->name }} &middot; {{ $correction->updated_at->format('j M Y, g:i a') }}</flux:text>
        @endif
        @if ($correction->result_id)
            <flux:button target="_blank" :href="$correction->fileUrl('previous')">{{ __('Previous PDF') }}</flux:button>
            @if ($correction->status !== 'dismissed')
                <flux:button target="_blank" :href="$correction->fileUrl('replacement')">{{ __('Replacement PDF') }}</flux:button>
            @endif
        @else
            @if ($score = $correction->impact['score'] ?? null)
                <p>{{ $score['subject'] }} &middot; {{ $score['component'] }}: {{ $score['from'] ?? __('Missing') }} &rarr; <strong>{{ $score['to'] }}</strong> / {{ $score['max'] }}</p>
            @endif
            @foreach ($correction->impact['reports'] as $id => $change)
                <section class="rounded-lg border p-4">
                    <h2 class="font-semibold">{{ $change['student'] }} &middot; {{ str($change['type'])->headline() }} &middot; {{ ucfirst($change['status']) }}</h2>
                    <table class="mt-2 w-full text-left text-sm">
                        <thead><tr><th>{{ __('Field') }}</th><th>{{ __('Before') }}</th><th>{{ __('After') }}</th></tr></thead>
                        <tbody>
                        @foreach ($change['fields'] as $field => $pair)
                            @if ($field === 'subject_scores_snapshot')
                                @foreach ($pair['to'] as $subject)
                                    @php($old = collect($pair['from'])->firstWhere('subject_id', $subject['subject_id'] ?? null))
                                    @foreach (['weighted_total', 'session_total', 'grade', 'position', 'class_average'] as $key)
                                        @if (isset($subject[$key]) && (!isset($old[$key]) || $old[$key] != $subject[$key]))
                                            <tr><td>{{ $subject['subject_name'] }} &middot; {{ str($key)->headline() }}</td><td>{{ $old[$key] ?? '—' }}</td><td>{{ $subject[$key] }}</td></tr>
                                        @endif
                                    @endforeach
                                @endforeach
                            @elseif (is_array($pair['to']) || is_array($pair['from']))
                                @foreach (array_unique(array_merge(array_keys($pair['from'] ?? []), array_keys($pair['to'] ?? []))) as $trait)
                                    @if (($pair['from'][$trait] ?? null) != ($pair['to'][$trait] ?? null))
                                        <tr><td>{{ $trait }}</td><td>{{ $pair['from'][$trait] ?? '—' }}</td><td>{{ $pair['to'][$trait] ?? '—' }}</td></tr>
                                    @endif
                                @endforeach
                            @else
                                <tr><td>{{ str($field)->headline() }}</td><td>{{ $pair['from'] ?? '—' }}</td><td>{{ $pair['to'] ?? '—' }}</td></tr>
                            @endif
                        @endforeach
                        </tbody>
                    </table>
                    @if ($correction->status === 'published' && in_array($change['status'], ['approved', 'published']))
                        <flux:link :href="route('admin.corrections.previous', [$id, $change['revision'] + 1])">{{ __('View previous report') }}</flux:link>
                    @endif
                </section>
            @endforeach
        @endif
        @if ($correction->status === 'pending')
            @if ($correction->needsAnotherReviewer(auth()->user()))
                <flux:callout>{{ __('This academic period is closed. Another active school admin can publish this revision from Publication corrections.') }}</flux:callout>
            @else
                <form method="POST" action="{{ route('admin.corrections.publish', $correction) }}">@csrf
                    <flux:button type="submit" variant="primary">{{ __('Publish revision') }}</flux:button>
                </form>
            @endif
            <form method="POST" action="{{ route('admin.corrections.dismiss', $correction) }}">@csrf
                <flux:button type="submit">{{ __('Dismiss proposal') }}</flux:button>
            </form>
        @endif
    </div>
</x-layouts::app>
