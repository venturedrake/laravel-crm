import { test, expect } from '@playwright/test';

// Issue #161: once the Files tab has loaded, the activity tabs show each file
// twice, in Activity and in Files. The delete dialog was named only by the
// file ID and opened through the browser's named-element global, so with two
// dialogs of that ID the global became an HTMLCollection and Delete threw
// "showModal is not a function".

function collectErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (message.type() === 'error') errors.push(message.text());
    });

    return errors;
}

const showModalErrors = errors => errors.filter(error => /showModal is not a function/.test(error));

// The Livewire root of the file's crm-file-item inside a panel: the innermost
// component that holds the file's dialog. Matches the pre-fix ID too, so the
// spec reaches the click and reports the TypeError when run against it.
const fileItem = (panel, id) => panel.locator('[wire\\:id]')
    .filter({ has: panel.page().locator(`dialog[id="modalDeleteFileItem${id}"], dialog[id^="modalDeleteFileItem${id}-"]`) })
    .last();

async function expectUniqueDialogIds(page, count) {
    const ids = await page.locator('dialog[id^="modalDeleteFileItem"]').evaluateAll(dialogs => dialogs.map(dialog => dialog.id));
    expect(ids).toHaveLength(count);
    expect.soft(new Set(ids).size, `dialog IDs ${ids.join(', ')}`).toBe(count);
}

async function openDelete(panel, id, errors) {
    const item = fileItem(panel, id);
    await item.locator('summary').click();
    await item.locator('ul.menu a', { hasText: 'Delete' }).click();
    expect.soft(showModalErrors(errors)).toEqual([]);

    return item;
}

test('a file listed in both Activity and Files opens its own delete dialog and deletes', async ({ page }) => {
    const errors = collectErrors(page);
    await page.request.get('/fixture/start');
    const { quote, files } = await (await page.request.get('/fixture/files')).json();
    const deleted = async id => (await (await page.request.get(`/fixture/file-result/${id}`)).json()).deleted;

    await page.goto(`/fixture/activity-tabs/${quote}`);
    const activity = page.locator('.tab-content').first();
    const filesPanel = page.locator('.tab-content').filter({ has: page.locator('#crm-file-dropzone') });
    const tab = name => page.locator('label.tab', { hasText: name });

    await expect(activity.getByText('alpha.txt')).toBeVisible();
    await expect(activity.getByText('beta.txt')).toBeVisible();

    await tab('Files').click();
    await expect(filesPanel.getByText('alpha.txt')).toBeVisible();
    await expect(filesPanel.getByText('beta.txt')).toBeVisible();
    await expectUniqueDialogIds(page, 4);

    // Cancel closes the dialog and keeps the file.
    let item = await openDelete(filesPanel, files.alpha, errors);
    await expect(page.locator('dialog[open]')).toHaveCount(1);
    await expect(item.locator('dialog[open]')).toHaveCount(1);
    await item.locator('dialog button', { hasText: 'Cancel' }).click();
    await expect(page.locator('dialog[open]')).toHaveCount(0);
    expect(await deleted(files.alpha)).toBe(false);

    // Switching tabs re-renders nothing that would bring the duplicates back.
    await tab('Activity').click();
    await tab('Files').click();
    await tab('Activity').click();
    await tab('Files').click();
    await expectUniqueDialogIds(page, 4);

    // Confirm deletes alpha only, and both panels drop it.
    item = await openDelete(filesPanel, files.alpha, errors);
    await expect(item.locator('dialog[open]')).toHaveCount(1);
    await item.locator('dialog button', { hasText: 'Delete' }).click();
    await expect.poll(() => deleted(files.alpha)).toBe(true);
    expect(await deleted(files.beta)).toBe(false);
    await expect(filesPanel.getByText('alpha.txt')).toHaveCount(0);
    await expect(filesPanel.getByText('beta.txt')).toBeVisible();
    await tab('Activity').click();
    await expect(activity.getByText('alpha.txt')).toHaveCount(0);
    await expect(activity.getByText('beta.txt')).toBeVisible();

    // The Activity copy deletes too.
    item = await openDelete(activity, files.beta, errors);
    await expect(page.locator('dialog[open]')).toHaveCount(1);
    await expect(item.locator('dialog[open]')).toHaveCount(1);
    await item.locator('dialog button', { hasText: 'Delete' }).click();
    await expect.poll(() => deleted(files.beta)).toBe(true);
    await expect(activity.getByText('beta.txt')).toHaveCount(0);

    expect(showModalErrors(errors)).toEqual([]);
});
