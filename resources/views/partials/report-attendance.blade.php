@if ($report->attendance_present !== null || $report->attendance_absent !== null || $report->attendance_total !== null)
    <div class="px-6 py-3 text-sm">
        <strong>{{ __('Attendance') }}</strong>
        <p>
            {{ __('Days present') }}: {{ $report->attendance_present ?? '-' }} &nbsp;
            {{ __('Days absent') }}: {{ $report->attendance_absent ?? '-' }} &nbsp;
            {{ __('Total school days') }}: {{ $report->attendance_total ?? '-' }}
        </p>
    </div>
@endif
