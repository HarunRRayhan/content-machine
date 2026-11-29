// Period-switch reload options for the observability page.
//
// Inertia dispatches three distinct failure channels: validation errors go to
// onError, HTTP 4xx/5xx goes to onHttpException, and transport failures go to
// onNetworkError. All three converge on the same loadFailed state so exactly
// one inline "Could not load publish metrics." alert is reachable, regardless
// of which channel fires. Inertia's generic HTTP dialog is suppressed by
// returning false from onHttpException.
//
// Kept dependency-free: a local structural type avoids coupling this pure
// helper to Inertia's generic VisitOptions type.

type SetBoolean = (value: boolean) => void;

type PeriodReloadOptions = {
    only: string[];
    preserveState: boolean;
    preserveScroll: boolean;
    onStart: () => void;
    onFinish: () => void;
    onError: () => void;
    onHttpException: () => boolean;
    onNetworkError: () => void;
};

export function buildPeriodReloadOptions(
    url: string,
    setReloading: SetBoolean,
    setLoadFailed: SetBoolean,
): PeriodReloadOptions {
    // `url` is accepted here so URL construction stays in the page component;
    // the options object itself carries no URL.
    void url;

    return {
        only: ['metrics'],
        preserveState: true,
        preserveScroll: true,
        onStart: () => setReloading(true),
        onFinish: () => setReloading(false),
        onError: () => {
            setReloading(false);
            setLoadFailed(true);
        },
        onHttpException: () => {
            setReloading(false);
            setLoadFailed(true);

            return false;
        },
        onNetworkError: () => {
            setReloading(false);
            setLoadFailed(true);
        },
    };
}
