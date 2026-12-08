<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PublicationCorrection;
use App\Models\ScoreComponent;
use App\Models\StudentTermReport;
use App\Services\FileUploadService;
use App\Services\PublicationCorrectionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublicationCorrectionController extends Controller
{
    public function index()
    {
        $corrections = PublicationCorrection::with(['requester', 'report.student', 'result.student'])
            ->orderByRaw("case when status = 'pending' then 0 else 1 end")->latest('id')->paginate(30);

        return view('admin.corrections.index', compact('corrections'));
    }

    public function create(StudentTermReport $report)
    {
        abort_unless($report->isPublished() && $report->school_id === auth()->user()->school_id, 404);
        $report->loadMissing(['school.reportCardConfig', 'student', 'term', 'class', 'session']);
        $config = $report->school->reportCardConfig;
        $subjects = $report->class->subjects()->orderBy('name')->pluck('name', 'subjects.id');
        $components = ScoreComponent::where('school_id', $report->school_id)->where('is_active', true)->orderBy('sort_order')->pluck('name', 'id');
        $sources = $report->isSession() ? StudentTermReport::where('student_id', $report->student_id)
            ->where('session_id', $report->session_id)->where('class_id', $report->class_id)->where('report_type', 'full_term')->with('term')->get() : collect([$report]);
        foreach ($sources as $source) {
            foreach ($source->subject_scores_snapshot ?? [] as $entry) {
                if (isset($entry['subject_id'])) {
                    $subjects->put($entry['subject_id'], $entry['subject_name']);
                }
                foreach ($entry['components'] ?? [] as $part) {
                    $components->put($part['component_id'], $part['name'] ?? $part['short_name']);
                }
            }
        }

        return view('admin.corrections.create', compact('report', 'config', 'subjects', 'components', 'sources'));
    }

    public function preview(Request $request, StudentTermReport $report, PublicationCorrectionService $service)
    {
        abort_unless($report->isPublished() && $report->school_id === auth()->user()->school_id, 404);
        $validated = $request->validate([
            'version' => ['required', 'integer'], 'reason' => ['required', 'string', 'min:5', 'max:500'],
            'kind' => ['required', Rule::in(['mark', 'details'])],
        ]);
        if ((int) $validated['version'] !== $report->revision_count) {
            throw ValidationException::withMessages(['version' => __('The report was revised. Reopen the form to review its current values.')]);
        }

        if ($validated['kind'] === 'mark') {
            $data = $request->validate([
                'subject_id' => 'required|integer', 'component_id' => 'required|integer', 'value' => 'required|numeric|decimal:0,2|min:0',
                'term_id' => 'required|integer',
            ]);
            $termId = (int) $data['term_id'];
            abort_unless($report->term_id === $termId || ($report->isSession() && $report->session->terms()->whereKey($termId)->exists()), 422);
            $proposal = ['term_id' => $termId, 'mark' => [
                'subject_id' => (int) $data['subject_id'], 'component_id' => (int) $data['component_id'], 'value' => (float) $data['value'],
            ]];
        } else {
            $proposal = ['fields' => $this->details($request, $report)];
        }
        $correction = $service->previewReport($report, $proposal, $validated['reason'], $request->user());

        return redirect()->route('admin.corrections.show', $correction);
    }

    private function details(Request $request, StudentTermReport $report): array
    {
        $rules = [
            'teacher_comment' => 'sometimes|nullable|string|max:1000', 'principal_comment' => 'sometimes|nullable|string|max:1000',
            'extra_comment' => 'sometimes|nullable|string|max:1000',
            'attendance_present' => 'sometimes|nullable|integer|min:0|max:366',
            'attendance_absent' => 'sometimes|nullable|integer|min:0|max:366',
            'attendance_total' => 'sometimes|nullable|integer|min:0|max:366',
        ];
        $config = $report->school->reportCardConfig;
        foreach (['psychomotor', 'affective'] as $type) {
            $rules[$type.'_ratings'] = ['sometimes', 'array'];
            $values = collect($config?->trait_rating_scale ?? [])->pluck('value')->all() ?: range(1, 5);
            $rules[$type.'_ratings.*'] = ['nullable', 'integer', Rule::in($values)];
        }
        $fields = $request->validate($rules);
        foreach (['psychomotor', 'affective'] as $type) {
            $key = $type.'_ratings';
            if (! isset($fields[$key])) {
                continue;
            }
            $original = $report->$key ?? [];
            $allowed = array_merge($config?->{$type.'_traits'} ?? [], array_keys($original));
            if (array_diff(array_keys($fields[$key]), $allowed)) {
                throw ValidationException::withMessages([$key => __('Choose a trait on this report.')]);
            }
            $ratings = $original;
            foreach ($fields[$key] as $trait => $rating) {
                if ($rating !== null) {
                    $ratings[$trait] = (int) $rating;
                } else {
                    unset($ratings[$trait]);
                }
            }
            $fields[$key] = $ratings ?: null;
        }
        foreach ($fields as $key => $value) {
            if ($value == $report->$key && ($value === null) === ($report->$key === null)) {
                unset($fields[$key]);
            }
        }
        if (array_intersect(array_keys($fields), ['attendance_present', 'attendance_absent', 'attendance_total'])) {
            $attendance = array_replace($report->only('attendance_present', 'attendance_absent', 'attendance_total'), $fields);
            if ($attendance['attendance_total'] !== null
                && (int) $attendance['attendance_present'] + (int) $attendance['attendance_absent'] > (int) $attendance['attendance_total']) {
                throw ValidationException::withMessages(['attendance_total' => __('Days present and absent cannot exceed total school days.')]);
            }
        }

        return $fields;
    }

    public function show(PublicationCorrection $correction)
    {
        abort_unless($correction->school_id === auth()->user()->school_id, 404);
        $correction->loadMissing(['report.student', 'result.student', 'reviewer', 'requester']);

        return view('admin.corrections.show', compact('correction'));
    }

    public function publish(Request $request, PublicationCorrection $correction, PublicationCorrectionService $service)
    {
        $service->publish($correction, $request->user());

        return redirect()->route('admin.corrections.show', $correction)->with('success', __('Revision published.'));
    }

    public function dismiss(Request $request, PublicationCorrection $correction)
    {
        abort_unless($correction->school_id === $request->user()->school_id, 404);
        $updated = PublicationCorrection::whereKey($correction->id)->where('status', 'pending')
            ->update(['status' => 'dismissed', 'reviewed_by' => $request->user()->id]);
        if ($updated && $correction->result_id) {
            $id = $correction->proposal['replacement']['public_id'];
            if ($id) {
                try {
                    app(FileUploadService::class)->deleteRaw($id);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        return redirect()->route('admin.corrections.show', $correction);
    }

    public function previous(StudentTermReport $report, int $revision)
    {
        abort_unless($report->school_id === auth()->user()->school_id, 404);
        $version = $report->revisions()->where('revision_number', $revision)->firstOrFail();
        abort_unless($version->previous_html, 404);

        return response($version->previous_html)->header('Cache-Control', 'private, no-store');
    }
}
