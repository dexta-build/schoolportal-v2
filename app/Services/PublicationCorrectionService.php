<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PublicationCorrection;
use App\Models\Result;
use App\Models\SchoolClass;
use App\Models\ScoreAmendment;
use App\Models\StudentSubjectScore;
use App\Models\StudentTermReport;
use App\Models\StudentTermReportRevision;
use App\Models\User;
use App\Notifications\SubmissionPendingNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class PublicationCorrectionService
{
    public function __construct(private PublishedReportProjection $projection) {}

    public function previewReport(StudentTermReport $report, array $proposal, string $reason, User $user): PublicationCorrection
    {
        return DB::transaction(function () use ($report, $proposal, $reason, $user) {
            $this->lockClass($report->class_id);
            $report->refresh();
            abort_unless($report->isPublished() && $report->school_id === $user->school_id, 404);
            $impact = $this->projection->calculate($report, $proposal);

            $fingerprint = $this->fingerprint($impact);
            if (isset($proposal['amendment_id'])) {
                $pending = PublicationCorrection::where('report_id', $report->id)->where('status', 'pending')
                    ->where('proposal->amendment_id', $proposal['amendment_id'])->where('fingerprint', $fingerprint)
                    ->where('reason', $reason)->first();
                if ($pending) {
                    return $pending;
                }
            }

            return $this->createPending($user, [
                'school_id' => $user->school_id, 'requested_by' => $user->id, 'report_id' => $report->id,
                'proposal' => $proposal, 'impact' => $impact, 'reason' => $reason,
                'fingerprint' => $fingerprint,
            ]);
        });
    }

    public function previewAmendment(ScoreAmendment $amendment, User $user): ?PublicationCorrection
    {
        $amendment->loadMissing(['term', 'scoreComponent']);
        $report = StudentSubjectScore::issuedReportFor($user->school_id, $amendment->student_id, $amendment->term->session_id, $amendment->term_id, $amendment->scoreComponent);
        if (! $report || ! $amendment->isPending()) {
            return null;
        }

        return $this->previewReport($report, [
            'amendment_id' => $amendment->id, 'term_id' => $amendment->term_id,
            'mark' => ['subject_id' => $amendment->subject_id, 'component_id' => $amendment->score_component_id, 'value' => (float) $amendment->new_score],
        ], $amendment->reason, $user);
    }

    public function previewFile(Result $result, array $upload, string $reason, User $user): PublicationCorrection
    {
        abort_unless($result->school_id === $user->school_id, 404);
        $old = $this->currentFile($result);

        return DB::transaction(fn () => $this->createPending($user, [
            'school_id' => $user->school_id, 'requested_by' => $user->id, 'result_id' => $result->id,
            'proposal' => ['previous' => $old, 'replacement' => ['url' => $upload['url'], 'public_id' => $upload['public_id']]],
            'reason' => $reason, 'impact' => [], 'fingerprint' => $this->fingerprint($old),
        ]));
    }

    private function createPending(User $user, array $attributes): PublicationCorrection
    {
        $correction = PublicationCorrection::create($attributes);
        if ($correction->periodIsClosed()) {
            Notification::send($correction->otherReviewers()->get(), new SubmissionPendingNotification(
                'publication_correction', $user->name, $correction->id,
            ));
        }

        return $correction;
    }

    public function publish(PublicationCorrection $correction, User $user): void
    {
        DB::transaction(function () use ($correction, $user) {
            $correction = PublicationCorrection::where('school_id', $user->school_id)->lockForUpdate()->findOrFail($correction->id);
            if ($correction->status === 'published') {
                return;
            }
            abort_unless($correction->status === 'pending', 409);
            if ($correction->report_id) {
                $classId = StudentTermReport::whereKey($correction->report_id)->sharedLock()->value('class_id');
                $this->lockClass((int) $classId);
            }
            abort_if($correction->needsAnotherReviewer($user), 403, __('Another school admin must review this closed period.'));
            $report = $correction->report;
            if ($correction->report_id) {
                abort_unless($report, 404);
                $report->refresh();
                abort_unless($report->isPublished(), 409);
                $impact = $this->projection->calculate($report, $correction->proposal);
                $this->checkFingerprint($correction, $impact);
                if ($impact['score']) {
                    $this->saveScore($report, $correction, $impact['score'], $user);
                }
                $notify = $this->applyReports($correction, $impact['reports'], $user);
            } else {
                $result = Result::where('school_id', $user->school_id)->lockForUpdate()->findOrFail($correction->result_id);
                $this->checkFingerprint($correction, $this->currentFile($result));
                $replacement = $correction->proposal['replacement'];
                $result->update([
                    'file_url' => $replacement['url'], 'file_public_id' => $replacement['public_id'],
                    'approved_by' => $user->id, 'approved_at' => now(), 'status' => 'approved',
                ]);
                $notify = [$result];
            }
            $correction->update(['status' => 'published', 'reviewed_by' => $user->id]);

            $service = app(NotificationService::class);
            foreach ($notify as $record) {
                if ($record instanceof Result) {
                    $service->notifyResultUploaded($record, revised: true);
                } else {
                    $service->notifyReportCardRevised($record);
                }
            }
        }, 3);
    }

    private function applyReports(PublicationCorrection $correction, array $changes, User $user): array
    {
        $notify = [];
        foreach ($changes as $id => $change) {
            $report = StudentTermReport::where('school_id', $correction->school_id)->lockForUpdate()->findOrFail($id);
            if ($report->isPublished() || $report->isApproved()) {
                StudentTermReportRevision::create($report->only([
                    'school_id', 'subject_scores_snapshot', 'total_weighted_score', 'average_weighted_score', 'overall_grade', 'position', 'out_of',
                ]) + [
                    'student_term_report_id' => $id, 'revision_number' => $report->revision_count + 1,
                    'previous_html' => $this->renderPreviousReport($report),
                    'previous_report' => $report->attributesToArray(), 'status_at_revision' => $report->status,
                    'correction_id' => $correction->id, 'revised_by' => $user->id,
                ]);
                $report->revision_count++;
                $report->revised_at = now();
                if ($report->isPublished()) {
                    $notify[] = $report;
                }
            }
            foreach ($change['fields'] as $field => $values) {
                $report->$field = $values['to'];
            }
            $report->save();
        }

        return $notify;
    }

    private function renderPreviousReport(StudentTermReport $report): string
    {
        $report->loadMissing(['school.reportCardConfig', 'student', 'class', 'session', 'term', 'teacher', 'approvedByUser']);
        $school = $report->school;
        $config = $school->reportCardConfig;
        $gradingScale = $report->gradingScale()->with('items')->first();

        return view('admin.scores.report-pdf', compact('report', 'school', 'config', 'gradingScale'))->render();
    }

    private function saveScore(StudentTermReport $report, PublicationCorrection $correction, array $values, User $user): void
    {
        $proposal = $correction->proposal;
        $keys = [
            'school_id' => $report->school_id, 'student_id' => $report->student_id,
            'class_id' => $report->class_id, 'session_id' => $report->session_id, 'term_id' => $proposal['term_id'],
            'subject_id' => $proposal['mark']['subject_id'], 'score_component_id' => $proposal['mark']['component_id'],
        ];
        $score = StudentSubjectScore::firstOrNew($keys);
        $score->fill([
            'score' => $values['to'], 'max_score' => $values['max'], 'entered_by' => $user->id,
            'is_locked' => true, 'locked_by' => $user->id, 'locked_at' => now(), 'source_type' => 'manual',
        ]);
        // This transaction supplies its own immutable before/after record for this protected write.
        $score->saveQuietly();
        if (isset($proposal['amendment_id'])) {
            $amendment = ScoreAmendment::where('school_id', $report->school_id)->lockForUpdate()->findOrFail($proposal['amendment_id']);
            if (! $amendment->isPending() || (float) $amendment->new_score !== (float) $values['to'] || $amendment->reason !== $correction->reason) {
                throw ValidationException::withMessages(['correction' => __('The score request has changed or been reviewed. Open a fresh preview.')]);
            }
            $amendment->update([
                'student_subject_score_id' => $score->id, 'old_score' => $values['from'],
                'status' => ScoreAmendment::STATUS_APPLIED, 'reviewed_by' => $user->id, 'reviewed_at' => now(),
            ]);
            app(ScoreCorrectionService::class)->resolveTeacherAction($amendment, 'approved', $user);
        } else {
            ScoreAmendment::create(array_diff_key($keys, ['session_id' => true]) + [
                'student_subject_score_id' => $score->id, 'old_score' => $values['from'], 'new_score' => $values['to'],
                'reason' => $correction->reason, 'source' => ScoreAmendment::SOURCE_ADMIN, 'status' => ScoreAmendment::STATUS_APPLIED,
                'requested_by' => $correction->requested_by, 'reviewed_by' => $user->id, 'reviewed_at' => now(),
            ]);
        }

        $pending = ScoreAmendment::where(array_diff_key($keys, ['session_id' => true]))
            ->pending()->lockForUpdate()->get();
        foreach ($pending as $request) {
            app(ScoreCorrectionService::class)->reject($request, $user, __('Superseded by a published revision.'));
        }
    }

    private function lockClass(int $id): void
    {
        SchoolClass::whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function currentFile(Result $result): array
    {
        return ['public_id' => $result->file_public_id, 'url' => $result->getRawOriginal('file_url')];
    }

    private function checkFingerprint(PublicationCorrection $correction, array $current): void
    {
        if ($this->fingerprint($current) !== $correction->fingerprint) {
            throw ValidationException::withMessages(['correction' => __('The records have changed since this preview. Create a fresh preview before publishing.')]);
        }
    }

    private function fingerprint(array $data): string
    {
        // MySQL sorts JSON object keys and normalizes numeric representations.
        $sort = function (array $values) use (&$sort): array {
            if (! array_is_list($values)) {
                ksort($values);
            }
            foreach ($values as &$value) {
                if (is_array($value)) {
                    $value = $sort($value);
                }
            }

            return $values;
        };

        return hash('sha256', json_encode($sort($data), JSON_THROW_ON_ERROR));
    }
}
