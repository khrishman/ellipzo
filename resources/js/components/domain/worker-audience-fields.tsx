import { levelRuleText } from '@/lib/workers';
import type { WorkerAudience, WorkerLevelRule } from '@/types/campaigns';

interface WorkerAudienceFieldsProps {
    audience: WorkerAudience;
    minLevel: string;
    levels: WorkerLevelRule[];
    onAudienceChange: (value: WorkerAudience) => void;
    onMinLevelChange: (value: string) => void;
    dailyLimit: string;
    onDailyLimitChange: (value: string) => void;
    errors?: { worker_audience?: string; min_worker_level?: string; daily_limit?: string };
}

const selectClass = 'focus-ring mt-1.5 block w-full rounded-md border border-neutral-300 px-3 py-2 text-sm text-neutral-900';

/** Who may do a campaign: everyone or favourites only, and a minimum worker level. */
export function WorkerAudienceFields({
    audience,
    minLevel,
    levels,
    onAudienceChange,
    onMinLevelChange,
    dailyLimit,
    onDailyLimitChange,
    errors,
}: WorkerAudienceFieldsProps) {
    return (
        <fieldset className="space-y-4">
            <legend className="text-label text-neutral-700">Who can do this task</legend>
            <p className="text-caption text-neutral-500">Workers you have blocked never see your tasks.</p>

            <div className="space-y-2">
                <label className="text-body-sm flex items-center gap-2 text-neutral-700">
                    <input type="radio" name="worker_audience" checked={audience === 'everyone'} onChange={() => onAudienceChange('everyone')} />
                    Everyone in the chosen countries
                </label>
                <label className="text-body-sm flex items-center gap-2 text-neutral-700">
                    <input type="radio" name="worker_audience" checked={audience === 'favourites'} onChange={() => onAudienceChange('favourites')} />
                    Only my favourite workers
                </label>
                {errors?.worker_audience && <p className="text-body-sm text-danger-text">{errors.worker_audience}</p>}
            </div>

            <div>
                <label htmlFor="min_worker_level" className="text-label block text-neutral-700">
                    Minimum worker level
                </label>
                <select id="min_worker_level" value={minLevel} onChange={(e) => onMinLevelChange(e.target.value)} className={selectClass}>
                    <option value="0">Any level, including new workers</option>
                    {levels.map((rule) => (
                        <option key={rule.level} value={String(rule.level)}>
                            {levelRuleText(rule)}
                        </option>
                    ))}
                </select>
                <p className="text-caption mt-1.5 text-neutral-500">A higher level means fewer workers, but ones with a better record.</p>
                {errors?.min_worker_level && <p className="text-body-sm mt-1.5 text-danger-text">{errors.min_worker_level}</p>}
            </div>

            <div>
                <label htmlFor="daily_limit" className="text-label block text-neutral-700">
                    Most submissions per day (optional)
                </label>
                <input
                    id="daily_limit"
                    type="number"
                    min={1}
                    value={dailyLimit}
                    onChange={(e) => onDailyLimitChange(e.target.value)}
                    className={selectClass}
                />
                <p className="text-caption mt-1.5 text-neutral-500">Spreads the work over several days. Leave empty for no limit.</p>
                {errors?.daily_limit && <p className="text-body-sm mt-1.5 text-danger-text">{errors.daily_limit}</p>}
            </div>
        </fieldset>
    );
}
