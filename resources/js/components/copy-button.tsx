import { useState } from 'react';
import { ActionButton } from '@/components/form-controls';

export function CopyButton({
    value,
    label = 'Copy',
}: {
    value: string;
    label?: string;
}) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
        } catch {
            // The Clipboard API needs https or localhost; fall back to a hidden textarea
            const area = document.createElement('textarea');
            area.value = value;
            document.body.appendChild(area);
            area.select();
            document.execCommand('copy');
            area.remove();
        }

        setCopied(true);
        window.setTimeout(() => setCopied(false), 1500);
    };

    return <ActionButton onClick={copy}>{copied ? 'Copied' : label}</ActionButton>;
}
