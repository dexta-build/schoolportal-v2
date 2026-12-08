@if ($report->revised_at)
    <p>{{ __('Revised on :date', ['date' => $report->revised_at->format('j M Y, g:i a')]) }} &middot; {{ __('Revision :number', ['number' => $report->revision_count]) }}</p>
@endif
