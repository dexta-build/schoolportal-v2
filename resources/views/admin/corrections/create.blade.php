<x-layouts::app :title="__('Correct published report')">
    <div class="max-w-3xl space-y-6">
        <x-admin-header :title="__('Correct published report')" :description="$report->student->name.' · '.$report->class->name.' · '.($report->term?->name ?? $report->session->name)" />
        @if ($errors->any()) <flux:callout variant="danger">{{ $errors->first() }}</flux:callout> @endif
        <form method="POST" action="{{ route('admin.corrections.preview', $report) }}" class="space-y-5" x-data="{ kind: @js(old('kind', request('kind') === 'mark' ? 'mark' : 'details')) }">
            @csrf
            <input type="hidden" name="version" value="{{ $report->revision_count }}">
            <flux:select name="kind" x-model="kind" label="What needs correcting?">
                <option value="details">{{ __('Attendance, comments or traits') }}</option>
                @if ($sources->isNotEmpty()) <option value="mark">{{ __('Subject score') }}</option> @endif
            </flux:select>
            <fieldset x-show="kind === 'details'" :disabled="kind !== 'details'" class="space-y-4">
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach (['attendance_present' => 'Days present', 'attendance_absent' => 'Days absent', 'attendance_total' => 'Total school days'] as $key => $label)
                        <flux:input :name="$key" :label="__($label)" type="number" min="0" max="366" :value="old($key, $report->$key)" />
                    @endforeach
                </div>
                <flux:textarea name="teacher_comment" label="Class Teacher's Comment" maxlength="1000">{{ old('teacher_comment', $report->teacher_comment) }}</flux:textarea>
                @php($commentLabel = __(":title's Comment", ['title' => $config?->principal_title ?? __('Principal')]))
                <flux:textarea name="principal_comment" :label="$commentLabel" maxlength="1000">{{ old('principal_comment', $report->principal_comment) }}</flux:textarea>
                <flux:textarea name="extra_comment" :label="__('Extra Comment (optional)')" maxlength="1000" rows="2">{{ old('extra_comment', $report->extra_comment) }}</flux:textarea>
                @foreach (['psychomotor', 'affective'] as $type)
                    @foreach (array_unique(array_merge($config?->{$type.'_traits'} ?? [], array_keys($report->{$type.'_ratings'} ?? []))) as $trait)
                        <flux:select name="{{ $type }}_ratings[{{ $trait }}]" :label="ucfirst($type).' · '.$trait">
                            <option value="">{{ __('Unrated') }}</option>
                            @foreach ($config?->trait_rating_scale ?: array_map(fn ($n) => ['value' => $n, 'label' => $n], range(1, 5)) as $rating)
                                <option value="{{ $rating['value'] }}" @selected(old($type.'_ratings.'.$trait, $report->{$type.'_ratings'}[$trait] ?? null) == $rating['value'])>{{ $rating['label'] }}</option>
                            @endforeach
                        </flux:select>
                    @endforeach
                @endforeach
            </fieldset>
            <fieldset x-show="kind === 'mark'" :disabled="kind !== 'mark'" class="grid gap-4 sm:grid-cols-2">
                <flux:select name="term_id" label="Source term">
                    @foreach ($sources as $source)<option value="{{ $source->term_id }}" @selected(old('term_id', request('term_id')) == $source->term_id)>{{ $source->term?->name }}</option>@endforeach
                </flux:select>
                <flux:select name="subject_id" label="Subject">
                    @foreach ($subjects as $id => $name)<option value="{{ $id }}" @selected(old('subject_id', request('subject_id')) == $id)>{{ $name }}</option>@endforeach
                </flux:select>
                <flux:select name="component_id" label="Score component">
                    @foreach ($components as $id => $name)<option value="{{ $id }}" @selected(old('component_id', request('component_id')) == $id)>{{ $name }}</option>@endforeach
                </flux:select>
                <flux:input type="number" step="0.01" min="0" name="value" label="Corrected mark" :value="old('value')" required />
            </fieldset>
            <flux:textarea name="reason" label="Reason for correction (staff only)" required minlength="5" maxlength="500">{{ old('reason') }}</flux:textarea>
            <flux:button variant="primary" type="submit">{{ __('Preview revision') }}</flux:button>
            <flux:button :href="route('admin.scores.reports.show', $report)">{{ __('Cancel') }}</flux:button>
        </form>
    </div>
</x-layouts::app>
