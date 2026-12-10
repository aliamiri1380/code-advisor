import { useCallback, useEffect, useRef, useState } from 'preact/hooks';

let csrf = document.querySelector('meta[name="csrf-token"]').content;

export async function api(path, { method = 'GET', body, signal } = {}) {
    const response = await fetch(`/api${path}`, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        signal,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const validation = Object.values(data.errors ?? {}).flat();
        throw new Error(validation[0] ?? data.message ?? `Request failed (${response.status}).`);
    }
    if (data.csrf) csrf = data.csrf;
    return data;
}

export function useResource(path) {
    const [state, setState] = useState({});
    const request = useRef(null);
    const refresh = useCallback(async () => {
        if (!path) return null;
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setState((previous) => ({ path, data: previous.path === path ? previous.data : null, pending: true }));

        try {
            const data = await api(path, { signal: controller.signal });
            if (!controller.signal.aborted) {
                setState({ path, data });
                return data;
            }
        } catch (failure) {
            if (!controller.signal.aborted) {
                setState((previous) => ({ ...previous, error: failure.message, pending: false }));
            }
        }
        return null;
    }, [path]);

    useEffect(() => {
        refresh();
        return () => request.current?.abort();
    }, [refresh]);

    return { ...(state.path === path ? state : { pending: Boolean(path) }), refresh };
}

export function useReviewPolling(runs, refresh, pending) {
    const active = runs?.some(({ status }) => status === 'queued' || status === 'running');
    useEffect(() => {
        if (!active || pending) return;
        const timer = setTimeout(refresh, 2600);
        return () => clearTimeout(timer);
    }, [active, pending, refresh, runs]);
}
