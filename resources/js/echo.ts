import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

declare global {
    interface Window {
        Pusher: typeof Pusher;
        Echo: Echo<'reverb'>;
    }
}

window.Pusher = Pusher;

/** Laravel's CSRF token, read fresh from the cookie on every call (it changes on login). */
function xsrfToken(): string {
    const cookie = document.cookie
        .split('; ')
        .find((entry) => entry.startsWith('XSRF-TOKEN='));

    return cookie ? decodeURIComponent(cookie.split('=')[1]) : '';
}

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
    wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
    enabledTransports: ['ws', 'wss'],
    // Authorizes private channels against the session. A custom authorizer is used so the
    // CSRF header is always current, even when the user logged in after the page loaded.
    authorizer: (channel: { name: string }) => ({
        authorize: (
            socketId: string,
            // eslint-disable-next-line @typescript-eslint/no-explicit-any
            callback: (error: Error | null, data: any) => void,
        ) => {
            fetch('/broadcasting/auth', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    socket_id: socketId,
                    channel_name: channel.name,
                }),
            })
                .then(async (response) => {
                    if (!response.ok) {
                        throw new Error(
                            `Channel authorization failed (${response.status})`,
                        );
                    }

                    callback(null, await response.json());
                })
                .catch((error: unknown) =>
                    callback(
                        error instanceof Error
                            ? error
                            : new Error(String(error)),
                        null,
                    ),
                );
        },
    }),
});
