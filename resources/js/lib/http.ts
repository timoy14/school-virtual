export type JsonResponse<T> = { ok: boolean; status: number; data: T | null };

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Same-origin JSON request carrying the session cookie and Laravel's XSRF header. Never throws on HTTP errors. */
export async function requestJson<T = unknown>(
    method: 'GET' | 'POST' | 'DELETE',
    url: string,
    body?: Record<string, unknown>,
): Promise<JsonResponse<T>> {
    try {
        const res = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
                ...(body ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
        });
        const text = await res.text();
        let data: T | null = null;

        try {
            data = text ? (JSON.parse(text) as T) : null;
        } catch {
            data = null;
        }

        return { ok: res.ok, status: res.status, data };
    } catch {
        return { ok: false, status: 0, data: null };
    }
}
