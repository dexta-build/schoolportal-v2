<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ScoreComponent;
use App\Models\StudentSubjectScore;
use App\Models\StudentTermReport;
use App\Models\Subject;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Calculate a correction on in-memory copies of the issued records. Historical component
 * weights, classmates and the grading scale come from those records wherever available.
 */
class PublishedReportProjection
{
    public function __construct(private ScoreAggregationService $scores) {}

    public function calculate(StudentTermReport $report, array $proposal): array
    {
        $report->loadMissing(['school.reportCardConfig', 'class', 'session']);
        $cohort = StudentTermReport::where('school_id', $report->school_id)
            ->where('class_id', $report->class_id)->where('session_id', $report->session_id)
            ->when(isset($proposal['mark']),
                fn ($q) => $q->where(fn ($period) => $period->where('term_id', $proposal['term_id'])->orWhere('report_type', 'session')),
                fn ($q) => $q->whereKey($report->id))
            ->with(['student:id,name', 'class:id,level_id', 'term:id,name'])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $target = $cohort->get($report->id);
        $before = $cohort->map(fn ($r) => $r->attributesToArray());
        $score = null;
        if (isset($proposal['mark'])) {
            $score = $this->projectMark($report, $proposal, $cohort);
        }

        $target->fill($proposal['fields'] ?? []);
        $changes = [];
        foreach ($cohort as $card) {
            $old = $before[$card->id];
            $diff = [];
            foreach ($card->getDirty() as $field => $_) {
                $new = $card->getAttribute($field);
                if ($old[$field] == $new && ($old[$field] === null) === ($new === null)) {
                    continue;
                }
                $diff[$field] = ['from' => $old[$field], 'to' => $new];
            }
            if ($diff) {
                $changes[$card->id] = [
                    'student' => $card->student?->name, 'type' => $card->report_type,
                    'status' => $card->status, 'revision' => $card->revision_count,
                    'fields' => $diff,
                ];
            }
        }

        if (! $changes && (! $score || $score['from'] === $score['to'])) {
            throw ValidationException::withMessages(['correction' => __('Choose a value that differs from the current record.')]);
        }

        return ['score' => $score, 'reports' => $changes];
    }

    private function projectMark(StudentTermReport $report, array $proposal, Collection $cohort): array
    {
        $mark = $proposal['mark'];
        $term = $proposal['term_id'];
        $subject = Subject::where('school_id', $report->school_id)->findOrFail($mark['subject_id']);
        $component = ScoreComponent::where('school_id', $report->school_id)->findOrFail($mark['component_id']);
        $stored = StudentSubjectScore::where('school_id', $report->school_id)
            ->where('student_id', $report->student_id)->where('class_id', $report->class_id)
            ->where('term_id', $term)->where('subject_id', $subject->id)
            ->where('score_component_id', $component->id)->lockForUpdate()->first();

        $termCards = $cohort->where('term_id', $term);
        $targetCards = $termCards->where('student_id', $report->student_id);
        $historicalSubject = $targetCards->flatMap(fn ($r) => $r->subject_scores_snapshot ?? [])
            ->filter(fn ($s) => ($s['subject_id'] ?? null) == $subject->id || $s['subject_name'] === $subject->name);
        $historical = $historicalSubject->flatMap(fn ($s) => $s['components'] ?? [])
            ->firstWhere('component_id', $component->id);
        if (! $report->coversComponent($component)) {
            throw ValidationException::withMessages(['component_id' => __('This component is outside the issued mid-term report. Use Score Entry for this mark.')]);
        }
        $max = $historical['max_score'] ?? $stored?->max_score ?? $component->max_score;
        if ($mark['value'] > $max || $max <= 0 || ($historicalSubject->isEmpty() && ! $stored && ! $report->class->subjects()->whereKey($subject->id)->exists())) {
            throw ValidationException::withMessages(['mark' => __('Choose a class subject and a score within its component maximum.')]);
        }
        if ($targetCards->isEmpty()) {
            throw ValidationException::withMessages(['mark' => __('Select a term with a source report for this student.')]);
        }

        $new = (float) $mark['value'];
        if ($historical && $stored?->score !== null && (float) $stored->score === $new && (float) $historical['score'] === $new) {
            throw ValidationException::withMessages(['mark' => __('The gradebook and issued report already have this mark.')]);
        }
        foreach ($termCards->groupBy('report_type') as $type => $classCards) {
            $target = $classCards->firstWhere('student_id', $report->student_id);
            if (! $target) {
                // A peer can already have a full-term card while this student has only a
                // mid-term card. Include this student's scores in ranks without issuing a card.
                $target = new StudentTermReport($report->only(['school_id', 'student_id', 'class_id', 'session_id', 'term_id']));
                $target->term_id = $term;
                $target->report_type = $type;
                $target->setRelation('class', $report->class);
                $target->subject_scores_snapshot = $this->scores->buildSubjectScoresSnapshot(
                    $report->student_id, $report->class_id, $term, $report->school_id, $type === 'midterm'
                );
                $classCards = $classCards->values()->push($target);
            }
            $subjects = $this->subjectsById($target, $subject);
            $entry = $subjects->get($subject->id, ['subject_id' => $subject->id, 'subject_name' => $subject->name, 'components' => []]);
            $parts = $this->componentBreakdown($target, $entry, $subject, $component);
            if ($type === 'midterm' && ! $parts->has($component->id) && ! $component->include_in_midterm) {
                continue;
            }
            $part = $parts->get($component->id, $historical ?? [
                'component_id' => $component->id, 'name' => $component->name, 'short_name' => $component->short_name,
                'weight' => $component->weight, 'max_score' => $max,
            ]);
            $part['score'] = $new;
            $parts->put($component->id, $part);
            $entry['components'] = $parts->values()->all();
            $weighted = $parts->sum(fn ($p) => $p['max_score'] > 0 ? round($p['score'] / $p['max_score'] * $p['weight'], 2) : 0);
            if ($type === 'midterm' && $parts->sum('weight') > 0) {
                $weighted *= 100 / $parts->sum('weight');
            }
            $this->setSubjectTotal($target, $subjects, $entry, 'weighted_total', round($weighted, 2));
            $this->rank($classCards, $subject->id, 'weighted_total', $term);
        }

        $full = $targetCards->firstWhere('report_type', 'full_term');
        $sessionCards = $cohort->where('report_type', 'session');
        $session = $sessionCards->firstWhere('student_id', $report->student_id);
        if ($full && $session) {
            $subjectTotal = collect($full->subject_scores_snapshot)->firstWhere('subject_id', $subject->id)['weighted_total'];
            $subjects = $this->subjectsById($session, $subject);
            $entry = $subjects->get($subject->id, ['subject_id' => $subject->id, 'subject_name' => $subject->name, 'term_scores' => []]);
            $terms = collect($entry['term_scores'])->keyBy('term_id');
            $terms->put($term, ['term_id' => $term, 'term_name' => $full->term->name, 'score' => $subjectTotal]);
            $termOrder = $report->session->terms()->pluck('term_number', 'id');
            $terms = $terms->sortBy(fn ($record) => $termOrder[$record['term_id']] ?? PHP_INT_MAX);
            $entry['term_scores'] = $terms->values()->all();
            $config = $report->school->reportCardConfig;
            $policy = $session->session_calculation_snapshot ?? [
                'method' => $config?->session_calculation_method ?? 'average_of_terms',
                'midterm_weight' => (float) $config?->midterm_weight, 'fullterm_weight' => (float) $config?->fullterm_weight,
            ];
            $session->session_calculation_snapshot = $policy;
            $total = $this->scores->computeSessionScore($terms->pluck('score')->all(), $policy['method'], $policy['midterm_weight'], $policy['fullterm_weight']);
            $this->setSubjectTotal($session, $subjects, $entry, 'session_total', $total);
            $this->rank($sessionCards, $subject->id, 'session_total', $term);
        }

        return [
            'subject' => $subject->name, 'component' => $component->name, 'max' => (int) $max,
            'from' => $stored?->score === null ? null : (float) $stored->score, 'to' => $new,
        ];
    }

    private function componentBreakdown(StudentTermReport $report, array $entry, Subject $subject, ScoreComponent $component): Collection
    {
        $parts = collect($entry['components'] ?? []);
        $incomplete = $parts->contains(fn ($part) => ! isset($part['score'], $part['weight'], $part['max_score']));
        if ($incomplete || ($parts->isEmpty() && (float) ($entry['weighted_total'] ?? 0) !== 0.0)) {
            $source = $this->scores->computeSubjectTotalFiltered($report->student_id, $subject->id, $report->term_id, $report->isMidterm());
            if (round((float) $source['weighted_total'], 2) !== round((float) $entry['weighted_total'], 2)) {
                throw ValidationException::withMessages(['mark' => __('The component breakdown for this older report cannot be verified against its issued total. Check the original gradebook before correcting this mark.')]);
            }
            $parts = collect($source['components']);
        }

        $keyed = collect();
        foreach ($parts as $index => $part) {
            $id = $part['component_id'] ?? null;
            if ($id === null && (($part['short_name'] ?? null) === $component->short_name || ($part['name'] ?? null) === $component->name)) {
                $part['component_id'] = $id = $component->id;
            }
            $keyed->put($id ?? 'legacy-'.$index, $part);
        }

        return $keyed;
    }

    private function subjectsById(StudentTermReport $report, Subject $subject): Collection
    {
        $subjects = collect();
        foreach ($report->subject_scores_snapshot ?? [] as $index => $entry) {
            $id = $entry['subject_id'] ?? null;
            if ($id === null && $entry['subject_name'] === $subject->name) {
                $entry['subject_id'] = $id = $subject->id;
            }
            $subjects->put($id ?? 'legacy-'.$index, $entry);
        }

        return $subjects;
    }

    private function setSubjectTotal(StudentTermReport $report, Collection $subjects, array $entry, string $key, float $value): void
    {
        $entry[$key] = $value;
        $grade = $this->grade($report, $value);
        $entry['grade'] = $grade['grade'] ?? null;
        $entry['grade_label'] = $grade['label'] ?? null;
        $subjects->put($entry['subject_id'], $entry);
        $report->subject_scores_snapshot = $subjects->sortBy('subject_name')->values()->all();
        $report->subjects_count = $subjects->count();
        $report->total_weighted_score = round($subjects->sum($key), 2);
        $average = round($subjects->avg($key), 2);
        $report->average_weighted_score = $average;
        $grade = $this->grade($report, $average);
        $report->overall_grade = $grade['grade'] ?? null;
        $report->overall_grade_label = $grade['label'] ?? null;
    }

    private function grade(StudentTermReport $report, float $score): ?array
    {
        $scale = $report->grading_scale_snapshot['items'] ?? null;
        if ($scale !== null) {
            return collect($scale)->first(fn ($g) => $g['min_score'] <= $score && $g['max_score'] >= $score);
        }

        return $this->scores->getGrade($report->school_id, $score, $report->class?->level_id);
    }

    private function rank(Collection $cards, int $subjectId, string $scoreKey, int $termId): void
    {
        $overall = [];
        $subject = [];
        $first = $cards->first();
        if ($scoreKey === 'weighted_total') {
            // Individual report generation can leave some scored classmates without a card.
            $missing = collect($this->scores->computeOverallPositions($first->class_id, $termId, $first->school_id, $first->isMidterm()))
                ->except($cards->pluck('student_id')->all());
            $scoredIds = StudentSubjectScore::where('class_id', $first->class_id)->where('term_id', $termId)
                ->where('subject_id', $subjectId)->pluck('student_id')->flip();
            foreach ($missing as $id => $data) {
                $overall[$id] = $data['average'];
                if ($scoredIds->has($id)) {
                    $subject[$id] = $this->scores->computeSubjectTotalFiltered($id, $subjectId, $termId, $first->isMidterm())['weighted_total'];
                }
            }
        }
        foreach ($cards as $card) {
            if ($card->subjects_count || $scoreKey === 'session_total') {
                $overall[$card->student_id] = (float) $card->average_weighted_score;
            }
            $entry = collect($card->subject_scores_snapshot)->firstWhere('subject_id', $subjectId);
            if ($entry !== null) {
                $subject[$card->student_id] = (float) $entry[$scoreKey];
            }
        }
        $ranks = $this->positions($overall);
        $subjectRanks = $this->positions($subject);
        $mean = $subject ? round(array_sum($subject) / count($subject), 2) : null;
        foreach ($cards as $card) {
            $card->position = $ranks[$card->student_id] ?? null;
            $card->out_of = count($overall);
            $entries = $card->subject_scores_snapshot ?? [];
            foreach ($entries as &$entry) {
                if ((int) ($entry['subject_id'] ?? 0) === $subjectId) {
                    $entry['position'] = $subjectRanks[$card->student_id];
                    $entry['class_average'] = $mean;
                }
            }
            unset($entry);
            $card->subject_scores_snapshot = $entries;
        }
    }

    private function positions(array $scores): array
    {
        arsort($scores, SORT_NUMERIC);
        $places = [];
        $previous = null;
        $index = 0;
        foreach ($scores as $id => $score) {
            $index++;
            if ($score !== $previous) {
                $place = $index;
            }
            $places[$id] = $place;
            $previous = $score;
        }

        return $places;
    }
}
