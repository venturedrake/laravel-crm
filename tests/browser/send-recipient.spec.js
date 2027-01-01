import { test, expect } from '@playwright/test';

// Issue #187: a person saved with one email and Primary left off had a blank
// email in the people list and a blank To in the Send drawers. That email is
// now used. With several and none marked primary, To stays blank and the drawer
// offers the addresses to click.
const families = ['quote', 'invoice', 'purchase-order'];
const work = 'ada+work@example.test';
const home = "ada.o'home@example.test";
const hint = 'This contact has no primary email. Choose one:';

const address = (page, index) => page.locator(`input[wire\\:model\\.blur="emails.${index}.address"]`);
const primary = (page, index) => page.locator(`input[wire\\:model="emails.${index}.primary"]`);

// The create form starts with one empty row; any other has to be added.
async function fillEmail(page, index, value, type) {
    if (await address(page, index).count() === 0) {
        await page.locator('button[wire\\:click="addEmail"]').click();
    }
    await address(page, index).fill(value);
    await address(page, index).blur();
    await page.locator(`select[wire\\:model="emails.${index}.type"]`).selectOption({ label: type });
}

async function openDrawer(page, family, id) {
    await page.goto(`/fixture/send/${family}/${id}`);
    await page.getByRole('button', { name: 'Send', exact: true }).first().click();
    const to = page.locator('input[wire\\:model="to"]');
    await expect(to).toBeVisible();

    return to;
}

test('the Send drawers use the only email, or offer the addresses when none is primary', async ({ page }) => {
    const errors = [];
    // Only the drawers': the person form wants flatpickr, which the harness page does not load.
    page.on('pageerror', error => page.url().includes('/fixture/send/') && errors.push(error.message));
    await page.request.get('/fixture/start');
    const name = `Ada${Date.now()}`;
    const result = async () => (await page.request.get(`/fixture/person-result/${name}`)).json();
    const suggestion = value => page.getByRole('button', { name: value, exact: true });
    const row = page.locator('tr', { hasText: name });

    // One Work email, Primary off.
    await page.goto('/fixture/person');
    await page.locator('input[wire\\:model="first_name"]').fill(name);
    await fillEmail(page, 0, work, 'Work');
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result()).emails).toEqual([{ address: work, primary: false }]);

    const { id } = await result();
    const documents = await (await page.request.get(`/fixture/person-documents/${id}`)).json();

    await page.goto('/fixture/people');
    await expect(row).toContainText(work);
    for (const family of families) {
        await expect(await openDrawer(page, family, documents[family])).toHaveValue(work);
        await expect(page.getByText(hint)).toHaveCount(0);
    }

    // A second one, neither primary.
    await page.goto(`/fixture/person/${id}`);
    await fillEmail(page, 1, home, 'Home');
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result()).emails.length).toBe(2);

    await page.goto('/fixture/people');
    await expect(row).toBeVisible();
    await expect(row).not.toContainText('@example.test');
    for (const family of families) {
        const to = await openDrawer(page, family, documents[family]);
        await expect(to).toHaveValue('');
        await expect(page.getByText(hint)).toBeVisible();

        const updates = [];
        const record = request => request.method() === 'POST' && updates.push(request.url());
        page.on('request', record);
        await suggestion(work).click();
        await expect(to).toHaveValue(work);
        await suggestion(home).click();
        await expect(to).toHaveValue(home);
        expect(updates).toEqual([]);
        page.off('request', record);

        // What was clicked is what the server gets: no "required" error.
        await page.locator('textarea[wire\\:model="message"]').fill('');
        await page.locator('button[type="submit"]').click();
        await expect(page.getByText('The message field is required.')).toBeVisible();
        await expect(page.getByText('The to field is required.')).toHaveCount(0);
        await expect(to).toHaveValue(home);
    }

    // The second one marked primary.
    await page.goto(`/fixture/person/${id}`);
    await primary(page, 1).check();
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result()).emails[1].primary).toBe(true);

    await page.goto('/fixture/people');
    await expect(row).toContainText(home);
    for (const family of families) {
        await expect(await openDrawer(page, family, documents[family])).toHaveValue(home);
        await expect(page.getByText(hint)).toHaveCount(0);
    }

    expect(errors).toEqual([]);
});

test('the offered addresses fit a narrow screen', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.request.get('/fixture/start');
    const long = `${'very-long-mailbox-name-'.repeat(4)}x@${'sub.'.repeat(6)}example.test`.replace(/^(.{64})[^@]*/, '$1');
    const name = `Narrow${Date.now()}`;

    await page.goto('/fixture/person');
    await page.locator('input[wire\\:model="first_name"]').fill(name);
    for (const [index, value] of [long, work].entries()) {
        await fillEmail(page, index, value, 'Work');
    }
    await page.locator('button[type="submit"]').click();
    const result = async () => (await page.request.get(`/fixture/person-result/${name}`)).json();
    await expect.poll(async () => (await result()).emails?.length).toBe(2);
    const documents = await (await page.request.get(`/fixture/person-documents/${(await result()).id}`)).json();

    const to = await openDrawer(page, 'invoice', documents.invoice);
    const button = page.getByRole('button', { name: long, exact: true });
    await expect(button).toBeVisible();
    await page.waitForTimeout(400); // the drawer slides in
    // No wider than the message field, which fills the drawer.
    const [box, field] = [await button.boundingBox(), await page.locator('textarea[wire\\:model="message"]').boundingBox()];
    expect(box.x + box.width).toBeLessThanOrEqual(field.x + field.width + 1);
    await button.click();
    await expect(to).toHaveValue(long);
});
