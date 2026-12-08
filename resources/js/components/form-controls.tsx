import { cn } from '@/lib/utils';

export const inputClass =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs outline-none focus-visible:ring-2 focus-visible:ring-ring/50 disabled:opacity-50 dark:bg-input/30';

export function Field({
    label,
    htmlFor,
    error,
    hint,
    children,
}: {
    label: string;
    htmlFor?: string;
    error?: string;
    hint?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={htmlFor} className="text-sm font-medium">
                {label}
            </label>
            {children}
            {error ? (
                <p className="text-sm text-red-700 dark:text-red-400">
                    {error}
                </p>
            ) : hint ? (
                <p className="text-xs text-muted-foreground">{hint}</p>
            ) : null}
        </div>
    );
}

type Variant = 'primary' | 'secondary' | 'danger';

const variants: Record<Variant, string> = {
    primary: 'bg-primary text-primary-foreground hover:bg-primary/90',
    secondary: 'border hover:bg-muted',
    danger: 'bg-red-600 text-white hover:bg-red-700',
};

export function ActionButton({
    variant = 'secondary',
    className,
    ...props
}: React.ComponentProps<'button'> & { variant?: Variant }) {
    return (
        <button
            type="button"
            className={cn(
                'inline-flex h-9 shrink-0 items-center justify-center rounded-md px-3 text-sm font-medium disabled:opacity-50',
                variants[variant],
                className,
            )}
            {...props}
        />
    );
}

export const linkButtonClass = (variant: Variant = 'secondary'): string =>
    cn(
        'inline-flex h-9 shrink-0 items-center justify-center rounded-md px-3 text-sm font-medium',
        variants[variant],
    );
