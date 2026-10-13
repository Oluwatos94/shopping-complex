import { FormEvent, useEffect, useState } from 'react';
import { formatDateOnly } from '@/utils/date';

export interface DateRange {
    from: string;
    to: string;
}

export interface DateRangePreset {
    label: string;
    range: (today: string) => DateRange;
}

const toDateString = (date: Date): string =>
    [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');

const monthsBack = (today: string, months: number, length = 1): DateRange => {
    const year = Number(today.slice(0, 4));
    const month = Number(today.slice(5, 7));
    const from = new Date(year, month - 1 - months, 1);
    const end = toDateString(new Date(year, month - 1 - months + length, 0));

    return { from: toDateString(from), to: end < today ? end : today };
};

export const MONTH_PRESETS: DateRangePreset[] = [
    { label: 'This month', range: (today) => monthsBack(today, 0) },
    { label: 'Last month', range: (today) => monthsBack(today, 1) },
    { label: 'Last 3 months', range: (today) => monthsBack(today, 2, 3) },
    { label: 'This year', range: (today) => ({ from: `${today.slice(0, 4)}-01-01`, to: today }) },
];

export const formatDateRange = ({ from, to }: DateRange): string =>
    from === to ? formatDateOnly(from) : `${formatDateOnly(from)} – ${formatDateOnly(to)}`;

interface Props {
    value: DateRange;
    onChange: (range: DateRange) => void;
    presets?: DateRangePreset[];
    today?: string;
}

export default function DateRangeFilter({ value, onChange, presets = MONTH_PRESETS, today = toDateString(new Date()) }: Props) {
    // Native date inputs report each typed year digit as a full date, so edits
    // stay local until applied.
    const [draft, setDraft] = useState<DateRange>(value);

    useEffect(() => setDraft({ from: value.from, to: value.to }), [value.from, value.to]);

    const isValid = draft.from !== '' && draft.to !== '' && draft.from <= draft.to && draft.to <= today;
    const isDirty = draft.from !== value.from || draft.to !== value.to;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (isValid && isDirty) {
            onChange(draft);
        }
    };

    const inputClass =
        'rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-sm text-gray-700 focus:border-primary-olive focus:ring-primary-olive';

    return (
        <div className="flex flex-wrap items-center gap-2">
            {presets.map((preset) => {
                const range = preset.range(today);
                const active = range.from === value.from && range.to === value.to;

                return (
                    <button
                        key={preset.label}
                        type="button"
                        onClick={() => !active && onChange(range)}
                        className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors ${
                            active ? 'bg-primary-olive text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200'
                        }`}
                    >
                        {preset.label}
                    </button>
                );
            })}
            <form onSubmit={submit} className="flex items-center gap-1.5">
                <input
                    type="date"
                    aria-label="From"
                    className={inputClass}
                    value={draft.from}
                    max={draft.to || today}
                    onChange={(event) => setDraft({ ...draft, from: event.target.value })}
                />
                <span className="text-gray-400 text-sm">to</span>
                <input
                    type="date"
                    aria-label="To"
                    className={inputClass}
                    value={draft.to}
                    min={draft.from}
                    max={today}
                    onChange={(event) => setDraft({ ...draft, to: event.target.value })}
                />
                <button
                    type="submit"
                    disabled={!isValid || !isDirty}
                    className="rounded-lg bg-primary-olive px-3 py-1.5 text-xs font-semibold text-white transition-opacity disabled:opacity-40"
                >
                    Apply
                </button>
            </form>
        </div>
    );
}
