import { test, expect } from '@playwright/test';

// Issue #166: a pinned note is mounted three times on a record page: in the
// pinned panel, the Activity tab and the Notes tab. Livewire never re-renders
// a mounted keyed child, so saving one copy left the other two showing the
// old text, and their Edit offered that old text, which a save would then
// write back over the newer revision.

// Script errors, and failed requests other than the flasher asset, which the
// disposable host does not publish. A Livewire update that errors (a sibling
// refreshing a note it cannot load, say) shows up as a failed request.
function collectErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (message.type() === 'error' && !message.text().startsWith('Failed to load resource')) errors.push(message.text());
    });
    page.on('response', response => {
        if (response.status() >= 400 && !response.url().includes('/vendor/flasher/')) {
            errors.push(`${response.status()} ${response.url()}`);
        }
    });

    return errors;
}

// The crm-note-item roots: a Mary card that is also a Livewire root.
const noteCopy = scope => scope.locator('div.card[wire\\:id]');

async function chooseFromMenu(copy, label) {
    const details = copy.locator('details').first();
    if (!(await details.evaluate(element => element.open))) {
        await copy.locator('summary').first().click();
    }
    await copy.locator('ul.menu a', { hasText: label }).click();
}

async function saveRevision(copy, content) {
    await chooseFromMenu(copy, /^\s*Edit\s*$/);
    await copy.locator('textarea').fill(content);
    await copy.getByRole('button', { name: 'Save changes' }).click();
    await expect(copy.locator('textarea')).toHaveCount(0);
}

test('editing one copy of a pinned note refreshes the other copies and their editors', async ({ page }) => {
    const errors = collectErrors(page);
    await page.request.get('/fixture/start');
    const { quote, note } = await (await page.request.get('/fixture/notes')).json();
    const stored = async () => (await page.request.get(`/fixture/note-result/${note}`)).json();
    const warning = 'This note was changed somewhere else on this page while you were editing.';

    await page.goto(`/fixture/activity-tabs/${quote}`);
    const activity = page.locator('.tab-content').first();
    const notesPanel = page.locator('.tab-content').filter({ hasText: 'Add note' });
    const tab = name => page.locator('label.tab', { hasText: name });
    // The pinned panel sits above the tabs.
    const pinnedCopy = page.locator('div.card[wire\\:id]:not(.tab-content *)');
    const activityCopy = noteCopy(activity).first();
    const notesCopy = noteCopy(notesPanel).first();

    await expect(pinnedCopy).toHaveCount(1);
    await expect(pinnedCopy).toContainText('Pinned revision one');
    await expect(activityCopy).toContainText('Pinned revision one');
    await tab('Notes').click();
    await expect(notesCopy).toContainText('Pinned revision one');

    // Saving the pinned copy updates the Notes and Activity copies.
    await saveRevision(pinnedCopy, 'Pinned revision two');
    await expect.poll(async () => (await stored()).content).toBe('Pinned revision two');
    await expect(pinnedCopy).toContainText('Pinned revision two');
    await expect(notesCopy).toContainText('Pinned revision two');
    await expect(notesCopy).not.toContainText('Pinned revision one');

    // Edit on the Notes copy starts from the new text.
    await chooseFromMenu(notesCopy, /^\s*Edit\s*$/);
    await expect(notesCopy.locator('textarea')).toHaveValue('Pinned revision two');

    // A further revision from the pinned copy keeps the Notes copy's unsaved
    // text and warns that the note changed.
    await notesCopy.locator('textarea').fill('Unsaved notes draft');
    await saveRevision(pinnedCopy, 'Pinned revision three');
    await expect.poll(async () => (await stored()).content).toBe('Pinned revision three');
    await expect(notesCopy.getByText(warning)).toBeVisible();
    await expect(notesCopy.locator('textarea')).toHaveValue('Unsaved notes draft');

    // Cancel shows the latest revision.
    await notesCopy.getByRole('button', { name: 'Cancel' }).click();
    await expect(notesCopy.locator('textarea')).toHaveCount(0);
    await expect(notesCopy).toContainText('Pinned revision three');
    await expect(notesCopy.getByText(warning)).toHaveCount(0);
    expect((await stored()).content).toBe('Pinned revision three');

    await tab('Activity').click();
    await expect(activityCopy).toContainText('Pinned revision three');
    await expect(activityCopy).not.toContainText('Pinned revision two');

    // Unpinning from the Activity copy drops the pinned panel's copy and
    // flips the Notes copy's menu; pinning from the Notes copy restores both.
    await chooseFromMenu(activityCopy, 'Unpin this note');
    await expect.poll(async () => (await stored()).pinned).toBe(0);
    await expect(pinnedCopy).toHaveCount(0);
    await tab('Notes').click();
    await expect(notesCopy.locator('ul.menu a', { hasText: /^\s*Pin this note/ })).toHaveCount(1);
    await chooseFromMenu(notesCopy, /^\s*Pin this note/);
    await expect.poll(async () => (await stored()).pinned).toBe(1);
    await expect(pinnedCopy).toHaveCount(1);
    await expect(pinnedCopy).toContainText('Pinned revision three');
    await tab('Activity').click();
    await expect(activityCopy.locator('ul.menu a', { hasText: 'Unpin this note' })).toHaveCount(1);

    // The delete dialog still opens and cancels on a refreshed copy.
    await chooseFromMenu(activityCopy, /^\s*Delete\s*$/);
    await expect(activityCopy.locator('dialog[open]')).toHaveCount(1);
    await activityCopy.locator('dialog button', { hasText: 'Cancel' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect((await stored()).deleted).toBe(false);

    expect(errors).toEqual([]);
});
