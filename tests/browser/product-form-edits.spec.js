import { test, expect } from '@playwright/test';

// The product form's currency and tax rate selects send a request at once. A
// value typed before the response arrives must not give way to the older one
// the response was made from.
const variation = (index, name) => `input[wire\\:model="variations.${index}.${name}"]`;
const productPrice = 'input[wire\\:model="unit_price"]';
const taxRateSelect = 'select[wire\\:model\\.live="tax_rate_id"]';

// The currency is a searchable select: type the code and take the match.
async function pickCurrency(scope, code) {
    const currency = scope.locator('[role=combobox][aria-label="Currency"]');
    await currency.click();
    await currency.fill(code);
    await currency.press('Enter');
    await expect(currency).toHaveValue(new RegExp(`\\(${code}\\)$`));
}

const pickTaxRate = (scope, label) => scope.locator(taxRateSelect).selectOption({ label });

async function start(page) {
    await page.request.get('/fixture/start');
}

// Hold the next Livewire request until released, and let the rest through.
async function holdNextRequest(page) {
    let release;
    const held = new Promise(resolve => { release = resolve; });
    let started;
    const sent = new Promise(resolve => { started = resolve; });
    let holding = true;
    await page.route('**/livewire*/**', async route => {
        if (holding && route.request().method() === 'POST') {
            holding = false;
            started();
            await held;
        }
        await route.continue();
    });
    return {
        sent,
        release: async () => {
            const response = page.waitForResponse(candidate => candidate.request().method() === 'POST' && candidate.url().includes('/livewire'));
            release();
            await response;
            // Let the response be merged and morphed.
            await page.waitForTimeout(200);
        },
    };
}

const result = async (page, name) => (await (await page.request.get(`/fixture/product-result/${encodeURIComponent(name)}`)).text()) || 'null';
const saved = async (page, name) => JSON.parse(await result(page, name));
const save = page => page.getByRole('button', { name: 'Save', exact: true }).click();

// Two rows added first and filled after, so the server has seen neither.
async function newProduct(page, name) {
    await page.goto('/fixture/product-create');
    await page.locator('input[wire\\:model="name"]').fill(name);
    const add = page.getByRole('button', { name: 'Add variation' }).last();
    for (const index of [0, 1]) {
        await add.click();
        await expect(page.locator(variation(index, 'name'))).toBeVisible();
    }
    for (const [index, label, price] of [[0, 'Small', '11.00'], [1, 'Large', '21.00']]) {
        await page.locator(variation(index, 'name')).fill(label);
        await page.locator(variation(index, 'unit_price')).fill(price);
    }
}

for (const [label, pick, option] of [['currency', pickCurrency, 'EUR'], ['tax rate', pickTaxRate, 'GST']]) {
    for (const timing of ['after', 'before']) {
        test(`create keeps variation edits made during a ${label} change, saved ${timing} its response`, async ({ page }) => {
            await start(page);
            const name = `Created ${label} ${timing}`;
            await newProduct(page, name);
            const { sent, release } = await holdNextRequest(page);
            await pick(page, option);
            await sent;
            await page.locator(variation(0, 'unit_price')).fill('99.00');
            await page.locator(variation(1, 'code')).fill('LARGE-1');
            await page.locator(variation(1, 'active')).uncheck();
            if (timing === 'before') await save(page);
            await release();
            if (timing === 'after') {
                await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('99.00');
                await expect(page.locator(variation(1, 'code'))).toHaveValue('LARGE-1');
                await expect(page.locator(variation(1, 'active'))).not.toBeChecked();
                await save(page);
            }
            await expect.poll(() => saved(page, name)).not.toBeNull();
            expect((await saved(page, name)).variations).toEqual([
                { name: 'Small', code: null, active: true, price: 9900 },
                { name: 'Large', code: 'LARGE-1', active: false, price: 2100 },
            ]);
        });
    }

    test(`edit keeps a variation price typed during a ${label} change`, async ({ page }) => {
        await start(page);
        const product = await (await page.request.get('/fixture/product-with-variations/USD')).json();
        await page.goto(`/fixture/product-edit/${product.id}`);
        await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('11');
        const { sent, release } = await holdNextRequest(page);
        await pick(page, option);
        await sent;
        await page.locator(variation(0, 'unit_price')).fill('99.00');
        await release();
        await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('99.00');
        await save(page);
        await expect.poll(async () => (await saved(page, product.name)).variations.map(row => row.price)).toEqual([9900, 2100]);
    });
}

// The rows are followed by key: by index, the edit would land on the row
// that took the moved one's place.
test('a price typed while its row is being moved stays with the row', async ({ page }) => {
    await start(page);
    const product = await (await page.request.get('/fixture/product-with-variations/USD')).json();
    await page.goto(`/fixture/product-edit/${product.id}`);
    await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('11');
    const { sent, release } = await holdNextRequest(page);
    await page.locator('button[wire\\:click="moveVariationDown(0)"]').click();
    await sent;
    await page.locator(variation(0, 'unit_price')).fill('99.00');
    await release();
    await expect(page.locator(variation(1, 'name'))).toHaveValue('Small');
    await expect(page.locator(variation(1, 'unit_price'))).toHaveValue('99.00');
    await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('21');
    await save(page);
    await expect.poll(async () => (await saved(page, product.name)).variations.map(row => [row.name, row.price])).toEqual([['Large', 2100], ['Small', 9900]]);
});

// Here the server does change the price it was sent: 3.456 dinar is 3.46 in
// dollars.
test.describe('a price rounded by the currency change', () => {
    async function dinarPrices(page, name) {
        await newProduct(page, name);
        await pickCurrency(page, 'KWD');
        await expect(page.locator(productPrice)).toHaveAttribute('data-decimals', '3');
        for (const input of [productPrice, variation(0, 'unit_price')]) {
            await page.locator(input).fill('');
            await page.locator(input).pressSequentially('3.456', { delay: 40 });
            await expect(page.locator(input)).toHaveValue('3.456');
        }
    }

    test('gives way to one typed meanwhile', async ({ page }) => {
        await start(page);
        await dinarPrices(page, 'Dinar retyped');
        const { sent, release } = await holdNextRequest(page);
        await pickCurrency(page, 'USD');
        await sent;
        await page.locator(productPrice).fill('5.00');
        await page.locator(variation(0, 'unit_price')).fill('6.00');
        await release();
        await expect(page.locator(productPrice)).toHaveValue('5.00');
        await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('6.00');
        await save(page);
        await expect.poll(() => saved(page, 'Dinar retyped')).toMatchObject({ price: 500, variations: [{ price: 600 }, { price: 2100 }] });
    });

    // The mask re-sends a field's value on every keyup, so a Tab through it
    // must not count as typing the old price again.
    test('stays when the field is only tabbed through', async ({ page }) => {
        await start(page);
        await dinarPrices(page, 'Dinar tabbed');
        const { sent, release } = await holdNextRequest(page);
        await pickCurrency(page, 'USD');
        await sent;
        for (const input of [productPrice, variation(0, 'unit_price')]) {
            await page.locator(input).focus();
            await page.keyboard.press('Shift');
        }
        await release();
        await expect(page.locator(productPrice)).toHaveValue('3.46');
        await expect(page.locator(variation(0, 'unit_price'))).toHaveValue('3.46');
    });
});

test('the create-product drawer of a quote keeps a price typed during a currency change', async ({ page }) => {
    await start(page);
    await page.goto('/fixture/form/quote');
    const drawer = page.locator('.drawer-side').filter({ has: page.locator(productPrice) });
    await page.evaluate(async () => {
        const editor = document.querySelector('[data-crm-product-editor]');
        await Livewire.find(editor.closest('[wire\\:id]').getAttribute('wire:id')).$set('showCreateProduct', true);
    });
    const add = drawer.getByRole('button', { name: 'Add variation' }).last();
    await drawer.locator('input[wire\\:model="name"]').fill('Drawer varied product');
    for (const index of [0, 1]) {
        await add.click();
        await expect(drawer.locator(variation(index, 'name'))).toBeVisible();
    }
    for (const [index, name, price] of [[0, 'Small', '11.00'], [1, 'Large', '21.00']]) {
        await drawer.locator(variation(index, 'name')).fill(name);
        await drawer.locator(variation(index, 'unit_price')).fill(price);
    }
    const { sent, release } = await holdNextRequest(page);
    await pickCurrency(drawer, 'EUR');
    await sent;
    await drawer.locator(variation(0, 'unit_price')).fill('99.00');
    await release();
    await expect(drawer.locator(variation(0, 'unit_price'))).toHaveValue('99.00');
    await drawer.getByRole('button', { name: 'Create', exact: true }).click();
    await expect.poll(async () => (await saved(page, 'Drawer varied product'))?.variations.map(row => row.price)).toEqual([9900, 2100]);
});
