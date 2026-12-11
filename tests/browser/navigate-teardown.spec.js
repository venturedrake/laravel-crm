import { test, expect } from '@playwright/test';

// Issue #162: bursts of "Alpine Expression Error" warnings, each followed by
// "selected is not defined", "busy is not defined", "Illegal invocation" and
// so on, while moving around the CRM.
//
// Minimal trigger: a Livewire request is still in flight when the user leaves
// the page through a wire:navigate link (every Mary link= button and sidebar
// item is one). Navigate destroys the old page's Alpine tree before the swap,
// which strips each element's own x-data scope. The late response is then
// morphed into the torn-down component, and Alpine evaluates the new markup
// without its scope: names such as `selected` throw ReferenceError, and
// `open` resolves to window.open, which throws "Illegal invocation".
//
// Only errors of that shape are counted. Browser-extension message-channel
// noise and Echo/broadcast warnings, also present in the QA capture, are not
// application errors. The duplicate delete-dialog error was #161, fixed by
// 420b1a61, and has its own spec.

function collectErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (['error', 'warning'].includes(message.type())) errors.push(message.text());
    });

    return errors;
}

const scopeErrors = errors => errors.filter(error => /Alpine Expression Error|is not defined|Illegal invocation/.test(error));

// Holds Livewire update responses until released, so a response can be made
// to land after the page has navigated away.
function holdUpdates(page) {
    let held = false;
    let release;
    let gate = Promise.resolve();
    const seen = [];
    page.route(/\/update(\?|$)/, async route => {
        if (route.request().method() !== 'POST') return route.continue();
        const response = await route.fetch();
        if (held) {
            seen.push(route.request().url());
            await gate;
        }
        await route.fulfill({ response });
    });

    return {
        seen,
        hold() {
            held = true;
            seen.length = 0;
            gate = new Promise(resolve => { release = resolve; });
        },
        release() {
            held = false;
            release?.();
        },
    };
}

async function setup(page) {
    await page.request.get('/fixture/start');
    const { quote } = await (await page.request.get('/fixture/files')).json();

    return `/fixture/activity-tabs/${quote}?away=${encodeURIComponent('/fixture/organization')}`;
}

const tab = (page, name) => page.locator('label.tab', { hasText: name });

async function settle(page) {
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(300);
}

async function navigateAway(page) {
    const navigated = page.evaluate(() => new Promise(resolve => document.addEventListener('livewire:navigated', resolve, { once: true })));
    await page.locator('#nav-away').click();
    await navigated;
    await expect(page.locator('input[wire\\:model="name"]')).toBeVisible();
}

// The destination's controls work after the stale response has landed: the
// form saves, and nothing new is logged.
async function useDestination(page, errors) {
    const before = scopeErrors(errors).length;
    const name = `Navigate teardown org ${Date.now()}`;
    await page.locator('input[wire\\:model="name"]').fill(name);
    await page.locator('button[type="submit"]').click();
    const result = async () => (await (await page.request.get(`/fixture/organization-result/${encodeURIComponent(name)}`)).json());
    await expect.poll(async () => (await result()).id).not.toBeNull();
    expect(scopeErrors(errors).slice(before)).toEqual([]);
}

test('direct load and tab switching log no scope errors', async ({ page }) => {
    const errors = collectErrors(page);
    const url = await setup(page);
    await page.goto(url);
    await settle(page);
    for (const name of ['Files', 'Notes', 'Tasks', 'Activity', 'Files']) {
        await tab(page, name).click();
        await settle(page);
    }
    expect(scopeErrors(errors)).toEqual([]);
});

test('navigating away with nothing in flight logs no scope errors', async ({ page }) => {
    const errors = collectErrors(page);
    const url = await setup(page);
    await page.goto(url);
    await settle(page);
    await navigateAway(page);
    await settle(page);
    expect(scopeErrors(errors)).toEqual([]);
});

test('a response that lands after wire:navigate does not evaluate against the torn-down page', async ({ page }) => {
    const errors = collectErrors(page);
    const updates = holdUpdates(page);
    const url = await setup(page);

    for (let round = 0; round < 3; round++) {
        await page.goto(url);
        await settle(page);

        // Two tabs already loaded; their forms hold Mary drawers, choices
        // and file inputs.
        for (const name of ['Tasks', 'Calls']) {
            await tab(page, name).click();
            await settle(page);
        }

        // Requests in flight when the user leaves: two lazy tabs loading,
        // and every loaded component refreshing.
        updates.hold();
        for (const name of ['Meetings', 'Files']) {
            await tab(page, name).click();
            await page.waitForTimeout(100);
        }
        await page.evaluate(() => window.Livewire.all().forEach(component => component.$wire.$refresh()));
        await expect.poll(() => updates.seen.length).toBeGreaterThan(0);

        await navigateAway(page);
        updates.release();
        await settle(page);

        expect.soft(scopeErrors(errors), `round ${round}`).toEqual([]);
        await useDestination(page, errors);
    }
    expect(scopeErrors(errors)).toEqual([]);
});
