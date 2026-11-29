import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

import { buildPeriodReloadOptions } from './reload-options.ts';

function makeSpies() {
    const reloading = [];
    const loadFailed = [];

    return {
        reloading,
        loadFailed,
        setReloading: (value) => reloading.push(value),
        setLoadFailed: (value) => loadFailed.push(value),
    };
}

test('onHttpException sets loadFailed, clears reloading, and suppresses the generic dialog', () => {
    const spies = makeSpies();
    const options = buildPeriodReloadOptions(
        '/dashboard/observability?period=7',
        spies.setReloading,
        spies.setLoadFailed,
    );

    const result = options.onHttpException();

    assert.strictEqual(result, false);
    assert.deepStrictEqual(spies.reloading, [false]);
    assert.deepStrictEqual(spies.loadFailed, [true]);
});

test('onNetworkError sets loadFailed and clears reloading', () => {
    const spies = makeSpies();
    const options = buildPeriodReloadOptions(
        '/dashboard/observability?period=7',
        spies.setReloading,
        spies.setLoadFailed,
    );

    options.onNetworkError();

    assert.deepStrictEqual(spies.reloading, [false]);
    assert.deepStrictEqual(spies.loadFailed, [true]);
});

test('onError sets loadFailed and clears reloading (validation channel regression guard)', () => {
    const spies = makeSpies();
    const options = buildPeriodReloadOptions(
        '/dashboard/observability?period=7',
        spies.setReloading,
        spies.setLoadFailed,
    );

    options.onError();

    assert.deepStrictEqual(spies.reloading, [false]);
    assert.deepStrictEqual(spies.loadFailed, [true]);
});

test('onStart and onFinish only toggle reloading and never touch loadFailed', () => {
    const spies = makeSpies();
    const options = buildPeriodReloadOptions(
        '/dashboard/observability?period=7',
        spies.setReloading,
        spies.setLoadFailed,
    );

    options.onStart();
    options.onFinish();

    assert.deepStrictEqual(spies.reloading, [true, false]);
    assert.deepStrictEqual(spies.loadFailed, []);
});

test('the partial-reload options contract is preserved', () => {
    const spies = makeSpies();
    const options = buildPeriodReloadOptions(
        '/dashboard/observability?period=7',
        spies.setReloading,
        spies.setLoadFailed,
    );

    assert.deepStrictEqual(options.only, ['metrics']);
    assert.strictEqual(options.preserveState, true);
    assert.strictEqual(options.preserveScroll, true);
});

test('the observability page consumes the helper and renders the alert from loadFailed', () => {
    const source = readFileSync(
        new URL('./index.tsx', import.meta.url),
        'utf8',
    );

    assert.ok(
        source.includes('buildPeriodReloadOptions'),
        'index.tsx must wire the period reload through buildPeriodReloadOptions',
    );
    assert.ok(
        source.includes('loadFailed &&'),
        'index.tsx must render the inline alert from the loadFailed state',
    );
});
