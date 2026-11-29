import { test, expect } from '@playwright/test';

// Issue #156: Mary's money input needs window.Currency, which Mary does not
// bundle. Without it init throws "Currency is not defined", blur throws
// "Cannot read properties of null (reading 'getUnmasked')", and the typed
// annual revenue never reaches Livewire.
const revenue = 'input[x-ref="myInput"]';

function collectErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (message.type() === 'error') errors.push(message.text());
    });

    return errors;
}

const currencyErrors = errors => errors.filter(error => /Currency is not defined|getUnmasked/.test(error));

test('organization annual revenue saves through the money input and reloads formatted', async ({ page }) => {
    const errors = collectErrors(page);
    await page.request.get('/fixture/start');
    const name = `Money input org ${Date.now()}`;

    await page.goto('/fixture/organization');
    await expect(page.locator(revenue)).toBeVisible();
    // Currency is built in $nextTick after Alpine init; let it attach.
    await page.waitForTimeout(300);
    await page.locator('input[wire\\:model="name"]').fill(name);
    await page.locator(revenue).click();
    await page.locator(revenue).pressSequentially('1234.56');
    await page.locator(revenue).blur();
    await page.waitForTimeout(300);
    await page.locator('button[type="submit"]').click();

    const result = async () => (await (await page.request.get(`/fixture/organization-result/${encodeURIComponent(name)}`)).json());
    await expect.poll(async () => (await result()).annualRevenue).toBe(123456);
    expect(currencyErrors(errors)).toEqual([]);

    const { id } = await result();
    await page.goto(`/fixture/organization/${id}`);
    await expect(page.locator(revenue)).toHaveValue('1,234.56');
    expect(currencyErrors(errors)).toEqual([]);
});
