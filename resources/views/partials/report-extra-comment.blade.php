@if (filled($report->extra_comment))
    <div class="mt-2">
        <span class="text-xs font-semibold uppercase text-zinc-500">{{ __('Extra Comment') }}</span>
        <p class="mt-1 whitespace-pre-line text-sm italic">{{ $report->extra_comment }}</p>
    </div>
@endif
