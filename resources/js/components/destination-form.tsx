import { useForm } from '@inertiajs/react';
import { ActionButton, Field, inputClass } from '@/components/form-controls';
import type { DestinationRow } from '@/lib/sources';

type HeaderRow = { name: string; value: string };

type Props = {
    action: string;
    method: 'post' | 'put';
    initial?: DestinationRow;
    submitLabel: string;
    onDone: () => void;
    onCancel: () => void;
};

export function DestinationForm({
    action,
    method,
    initial,
    submitLabel,
    onDone,
    onCancel,
}: Props) {
    const form = useForm({
        name: initial?.name ?? '',
        target_url: initial?.target_url ?? '',
        max_retries: String(initial?.max_retries ?? 5),
        rate_limit_per_minute: initial?.rate_limit_per_minute
            ? String(initial.rate_limit_per_minute)
            : '',
        headers: (initial?.header_names ?? []).map(
            (name): HeaderRow => ({ name, value: '' }),
        ),
    });

    // Nested validation errors use keys such as "headers.0.name"
    const errors = form.errors as Record<string, string | undefined>;
    const existingNames = new Set(initial?.header_names ?? []);

    const setHeader = (index: number, patch: Partial<HeaderRow>) =>
        form.setData(
            'headers',
            form.data.headers.map((row, i) =>
                i === index ? { ...row, ...patch } : row,
            ),
        );

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form[method](action, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Name" htmlFor="dest-name" error={errors.name}>
                    <input
                        id="dest-name"
                        className={inputClass}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder="Billing service"
                        required
                    />
                </Field>

                <Field
                    label="Target URL"
                    htmlFor="dest-url"
                    error={errors.target_url}
                    hint="Must be reachable from the internet. Private and local addresses are blocked."
                >
                    <input
                        id="dest-url"
                        className={inputClass}
                        value={form.data.target_url}
                        onChange={(e) =>
                            form.setData('target_url', e.target.value)
                        }
                        placeholder="https://api.example.com/webhooks"
                        required
                    />
                </Field>

                <Field
                    label="Retries"
                    htmlFor="dest-retries"
                    error={errors.max_retries}
                    hint="Extra attempts after the first one (0 to 10)."
                >
                    <input
                        id="dest-retries"
                        type="number"
                        min={0}
                        max={10}
                        className={inputClass}
                        value={form.data.max_retries}
                        onChange={(e) =>
                            form.setData('max_retries', e.target.value)
                        }
                    />
                </Field>

                <Field
                    label="Rate limit (requests per minute)"
                    htmlFor="dest-rate"
                    error={errors.rate_limit_per_minute}
                    hint="Optional. Protects fragile servers; extra deliveries wait."
                >
                    <input
                        id="dest-rate"
                        type="number"
                        min={1}
                        className={inputClass}
                        value={form.data.rate_limit_per_minute}
                        onChange={(e) =>
                            form.setData(
                                'rate_limit_per_minute',
                                e.target.value,
                            )
                        }
                        placeholder="No limit"
                    />
                </Field>
            </div>

            <div className="flex flex-col gap-2">
                <div>
                    <p className="text-sm font-medium">Custom headers</p>
                    <p className="text-xs text-muted-foreground">
                        Sent with every delivery, for example an internal auth
                        token. Values are never shown again after saving.
                    </p>
                </div>

                {form.data.headers.map((row, index) => {
                    const message =
                        errors[`headers.${index}.name`] ??
                        errors[`headers.${index}.value`];

                    return (
                        <div key={index} className="flex flex-col gap-1">
                            <div className="flex gap-2">
                                <input
                                    aria-label="Header name"
                                    className={inputClass}
                                    value={row.name}
                                    onChange={(e) =>
                                        setHeader(index, {
                                            name: e.target.value,
                                        })
                                    }
                                    placeholder="X-Api-Key"
                                />
                                <input
                                    aria-label="Header value"
                                    type="password"
                                    autoComplete="off"
                                    className={inputClass}
                                    value={row.value}
                                    onChange={(e) =>
                                        setHeader(index, {
                                            value: e.target.value,
                                        })
                                    }
                                    placeholder={
                                        existingNames.has(row.name)
                                            ? 'Unchanged'
                                            : 'Value'
                                    }
                                />
                                <ActionButton
                                    aria-label="Remove header"
                                    onClick={() =>
                                        form.setData(
                                            'headers',
                                            form.data.headers.filter(
                                                (_, i) => i !== index,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </ActionButton>
                            </div>
                            {message && (
                                <p className="text-sm text-red-700 dark:text-red-400">
                                    {message}
                                </p>
                            )}
                        </div>
                    );
                })}

                {errors.headers && (
                    <p className="text-sm text-red-700 dark:text-red-400">
                        {errors.headers}
                    </p>
                )}

                <div>
                    <ActionButton
                        onClick={() =>
                            form.setData('headers', [
                                ...form.data.headers,
                                { name: '', value: '' },
                            ])
                        }
                    >
                        Add header
                    </ActionButton>
                </div>
            </div>

            <div className="flex gap-2">
                <ActionButton
                    type="submit"
                    variant="primary"
                    disabled={form.processing}
                >
                    {submitLabel}
                </ActionButton>
                <ActionButton onClick={onCancel}>Cancel</ActionButton>
            </div>
        </form>
    );
}
