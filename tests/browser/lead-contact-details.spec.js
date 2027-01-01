import { test, expect } from '@playwright/test';

// Issue #187: the lead edit form fills in its contact's email and phone, and
// saving copies the form's to a new person. Entering another name clears them,
// in the browser: clearing them in a response overwrote what was typed in them
// while it was on its way.
const field = (page, name) => page.locator(`input[wire\\:model="${name}"], input[wire\\:model\\.live="${name}"]`);
const type = (page, name) => page.locator(`select[wire\\:model="${name}_type"]`);

async function openForm(page, details) {
    await page.request.get('/fixture/start');
    const { id, person } = await (await page.request.get(`/fixture/lead-contact/${details}`)).json();
    await page.goto(`/fixture/lead-edit/${id}`);
    await expect(field(page, 'person_name')).toHaveValue('Pat');

    return { id, person };
}

// Hold every component update back, as a slow connection does.
async function slowDown(page, delay) {
    const held = { count: 0 };
    await page.route('**/*', async route => {
        if (route.request().method() === 'POST') {
            held.count++;
            await new Promise(resolve => setTimeout(resolve, delay));
        }
        await route.continue();
    });

    return held;
}

async function saved(page, id) {
    await page.locator('button[type="submit"]').click();
    const person = async () => (await page.request.get(`/fixture/lead-person/${id}`)).json();
    await expect.poll(async () => (await person()).name, { timeout: 15000 }).toBe('Quinn Jones');

    return person();
}

test('an email and phone typed while the name is being sent are kept', async ({ page }) => {
    const { id } = await openForm(page, 'with');
    await expect(field(page, 'email')).toHaveValue('pat@example.test');
    await expect(field(page, 'phone')).toHaveValue('+61400000000');
    const held = await slowDown(page, 1000);

    // Pasted, so the response that drops the link is still to come.
    await field(page, 'person_name').fill('Quinn Jones');
    await expect(field(page, 'phone')).toHaveValue('');
    await expect(field(page, 'email')).toHaveValue('');
    await expect(type(page, 'phone')).toHaveValue('mobile');
    await expect(type(page, 'email')).toHaveValue('work');
    expect(held.count).toBe(0);

    await field(page, 'phone').pressSequentially('+61411111111', { delay: 60 });
    await field(page, 'email').pressSequentially('quinn@example.test', { delay: 60 });
    await expect(page.locator('.autocomplete-new')).toBeVisible();
    await expect(field(page, 'phone')).toHaveValue('+61411111111');
    await expect(field(page, 'email')).toHaveValue('quinn@example.test');

    expect(await saved(page, id)).toEqual({
        name: 'Quinn Jones',
        emails: [{ address: 'quinn@example.test', type: 'work' }],
        phones: [{ number: '+61411111111', type: 'mobile' }],
    });
});

test('the old contact\'s phone entered again while a request is pending is kept', async ({ page }) => {
    const { id } = await openForm(page, 'with');
    const held = await slowDown(page, 1500);

    // A key that does not change the name sends a search without one.
    await field(page, 'person_name').press('Shift');
    await expect.poll(() => held.count).toBe(1);
    await field(page, 'person_name').fill('Quinn Jones');
    await expect(field(page, 'phone')).toHaveValue('');
    await field(page, 'phone').fill('+61400000000');
    expect(held.count).toBe(1);
    await expect(page.locator('.autocomplete-new')).toBeVisible({ timeout: 10000 });
    await expect(field(page, 'phone')).toHaveValue('+61400000000');

    expect(await saved(page, id)).toEqual({
        name: 'Quinn Jones',
        emails: [],
        phones: [{ number: '+61400000000', type: 'mobile' }],
    });
});

test('the old contact\'s details are not saved when the form is sent with the name', async ({ page }) => {
    const { id } = await openForm(page, 'with');
    await field(page, 'person_name').fill('Quinn Jones');

    expect(await saved(page, id)).toEqual({ name: 'Quinn Jones', emails: [], phones: [] });
});

test('a type picked before the name is kept', async ({ page }) => {
    const { id } = await openForm(page, 'without');
    await type(page, 'email').selectOption('home');
    await type(page, 'phone').selectOption('fax');
    await field(page, 'person_name').fill('Quinn Jones');
    await expect(page.locator('.autocomplete-new')).toBeVisible();
    await field(page, 'email').fill('quinn@example.test');
    await field(page, 'phone').fill('+61411111111');

    expect(await saved(page, id)).toEqual({
        name: 'Quinn Jones',
        emails: [{ address: 'quinn@example.test', type: 'home' }],
        phones: [{ number: '+61411111111', type: 'fax' }],
    });
});

test('the details come back when the lead\'s own contact is picked again', async ({ page }) => {
    const { person } = await openForm(page, 'with');
    await field(page, 'person_name').fill('');
    await field(page, 'person_name').pressSequentially('Pa');
    await expect(field(page, 'phone')).toHaveValue('');
    await expect(page.locator('.autocomplete-new')).toBeVisible();
    await page.locator(`[wire\\:key="person-option-${person}"]`).click();
    await expect(field(page, 'person_name')).toHaveValue('Pat');
    await expect(field(page, 'phone')).toHaveValue('+61400000000');
    await expect(field(page, 'email')).toHaveValue('pat@example.test');
    await expect(type(page, 'phone')).toHaveValue('work');
    await expect(type(page, 'email')).toHaveValue('home');
});
