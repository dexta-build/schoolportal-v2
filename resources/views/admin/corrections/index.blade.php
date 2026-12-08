<x-layouts::app :title="__('Publication corrections')">
    <div class="space-y-4">
        <x-admin-header :title="__('Publication corrections')" />
        @forelse ($corrections as $item)
            <div class="flex flex-wrap items-center justify-between gap-3 border-b py-3">
                <div>
                    <strong>{{ ($item->report ?? $item->result)?->student?->name }}</strong>
                    <p>{{ $item->reason }}</p>
                    <flux:text>{{ $item->requester?->name }} &middot; {{ $item->created_at->format('j M Y') }} &middot; {{ ucfirst($item->status) }}</flux:text>
                </div>
                <flux:button :href="route('admin.corrections.show', $item)">{{ __('View revision') }}</flux:button>
            </div>
        @empty
            <flux:text>{{ __('No corrections have been submitted.') }}</flux:text>
        @endforelse
        {{ $corrections->links() }}
    </div>
</x-layouts::app>
