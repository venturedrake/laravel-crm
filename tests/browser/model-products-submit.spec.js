import { test, expect } from '@playwright/test';

for (const timing of ['debounce', 'in-flight']) {
    test(`fractional delivery saves the visible quantity with ${timing} pending`, async ({ page }, testInfo) => {
        const requests = [];
        page.on('request', request => {
            if (request.method() === 'POST' && request.url().includes('/livewire')) requests.push(request.postDataJSON());
        });
        const fixture = await (await page.request.get('/fixture/start')).json();
        await page.goto(`/fixture/delivery/${fixture.order}`);
        const quantity = page.locator('input[wire\\:model\\.live\\.debounce\\.500ms="products.0.quantity"]');
        await expect(quantity).toHaveValue('1.25');
        // Wait for initial child-to-parent preview before injecting the race.
        await page.waitForTimeout(800);
        let release;
        const held = new Promise(resolve => { release = resolve; });
        let started;
        const sent = new Promise(resolve => { started = resolve; });
        await page.route('**/livewire*/**', async route => {
            if (route.request().method() !== 'POST') return route.continue();
            const body = route.request().postDataJSON();
            if (body?.components?.some(c => Object.keys(c.updates).some(key => key.startsWith('products')))) {
                started();
                await held;
            }
            await route.continue();
        });
        if (timing === 'in-flight') {
            await quantity.fill('1');
            await sent;
        }
        // Set and submit in one browser task, well inside the 500ms debounce.
        await quantity.evaluate(input => {
            input.value = '0.5';
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.closest('form').requestSubmit();
        });
        await page.waitForTimeout(150);
        release();
        await expect.poll(async () => (await (await page.request.get(`/fixture/result/${fixture.order}`)).json()).quantities).toEqual([1.25, 0.5]);
        expect((await (await page.request.get(`/fixture/result/${fixture.order}`)).json()).remainder).toBe(0.75);
        const calls = requests.flatMap(request => request.components ?? []).flatMap(component => component.calls);
        const preparation = calls.findIndex(call => call.method === 'prepareForSave');
        const persistence = calls.findIndex(call => call.method === 'saveWithProducts');
        expect(preparation).toBeGreaterThanOrEqual(0);
        expect(persistence).toBeGreaterThan(preparation);
        expect(calls[persistence].params[0].products[0].quantity).toBe('0.5');
        await testInfo.attach('livewire-requests', { body: JSON.stringify(requests, null, 2), contentType: 'application/json' });
    });
}

const quantityInput = 'input[wire\\:model\\.live\\.debounce\\.500ms="products.0.quantity"]';
const field = name => `input[wire\\:model\\.live\\.debounce\\.500ms="products.0.${name}"]`;

async function start(page) {
    return (await page.request.get('/fixture/start')).json();
}

async function readyForm(page, family, fixture, edit) {
    await page.goto(`/fixture/form/${family}${edit ? '/'+fixture.documents[family] : ''}`);
    await expect(page.locator('[data-crm-product-editor]')).toBeVisible();
    await page.evaluate(async ({ family, product, edit }) => {
        const form = document.querySelector('form[x-data="crmProductForm"]');
        const parent = Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id'));
        await parent.$set('organization_name', 'Browser customer', false);
        if (family === 'purchase-order') await parent.$set('delivery_type', 'pickup', false);
        if (family === 'quote') await parent.$set('title', 'Browser saved document', false);
        if (!edit) {
            const editor = document.querySelector('[data-crm-product-editor]');
            await Livewire.find(editor.closest('[wire\\:id]').getAttribute('wire:id')).$set('products.0.id', product);
        }
    }, { family, product: fixture.product, edit });
    await page.waitForTimeout(600);
}

for (const family of ['quote', 'order', 'invoice', 'purchase-order']) {
    for (const edit of [false, true]) {
        test(`${family} ${edit ? 'edit' : 'create'} captures immediate quantity, price and comment`, async ({ page }) => {
            const fixture = await start(page);
            await readyForm(page, family, fixture, edit);
            await page.locator(quantityInput).evaluate((input) => {
                const form = input.closest('form');
                const set = (name, value) => {
                    const control = [...form.querySelectorAll('input')].find(el => [...el.attributes].some(a => a.name.startsWith('wire:model') && a.value === `products.0.${name}`));
                    control.value = value;
                    control.dispatchEvent(new Event('input', { bubbles: true }));
                };
                set('quantity', '0.5');
                set('unit_price', '12.00');
                set('comments', 'Captured before debounce');
                form.requestSubmit();
            });
            const result = async () => (await page.request.get(`/fixture/document/${family}/${fixture.product}`)).json();
            await expect.poll(async () => (await result()).lines[0].quantity).toBe(0.5);
            const saved = await result();
            expect(saved.lines[0].price).toBe(1200);
            expect(saved.lines[0].amount).toBe(600);
            expect(saved.lines[0].comments).toBe('Captured before debounce');
            expect(saved.document.subtotal).toBe(600);
            await page.goto(`/fixture/form/${family}/${saved.document.id}`);
            await expect(page.locator(quantityInput)).toHaveValue('0.5');
            await expect(page.locator(field('comments'))).toHaveValue('Captured before debounce');
        });
    }
}

// A number input reads "1." as 1, the quantity it already has. The server's
// answer to that must not write the 1 back, or the "5" typed next makes 51.
for (const [typed, rest, expected] of [['.', '5', 1.5], ['.0', '5', 1.05]]) {
    test(`a pause after "1${typed}" in an untouched quantity keeps the decimal point`, async ({ page }) => {
        const fixture = await start(page);
        await readyForm(page, 'quote', fixture, false);
        const quantity = page.locator(quantityInput);
        await expect(quantity).toHaveValue('1');
        await quantity.focus();
        await quantity.press('End');
        await quantity.pressSequentially(typed, { delay: 40 });
        // Past the 500ms debounce and the response.
        await page.waitForTimeout(1200);
        await quantity.pressSequentially(rest);
        await expect(quantity).toHaveValue(String(expected));
        await page.waitForTimeout(1200);
        await expect(quantity).toHaveValue(String(expected));
        const result = async () => (await page.request.get(`/fixture/document/quote/${fixture.product}`)).json();
        const before = (await result()).document.id;
        await page.getByRole('button', { name: /^Save/ }).click();
        await expect.poll(async () => (await result()).document.id).not.toBe(before);
        expect((await result()).lines[0].quantity).toBe(expected);
    });
}

test('delivery editing captures the value on a Save button click', async ({ page }) => {
    const fixture = await start(page);
    await page.goto(`/fixture/delivery-edit/${fixture.delivery}`);
    await expect(page.locator(quantityInput)).toHaveValue('1.25');
    await page.waitForTimeout(600);
    await page.locator(quantityInput).fill('0.5');
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect.poll(async () => (await (await page.request.get(`/fixture/result/${fixture.order}`)).json()).quantities).toEqual([0.5]);
    await page.goto(`/fixture/delivery-edit/${fixture.delivery}`);
    await expect(page.locator(quantityInput)).toHaveValue('0.5');
});

test('double submit persists once while preparation is delayed', async ({ page }) => {
    const fixture = await start(page);
    await page.goto(`/fixture/delivery/${fixture.order}`);
    await page.waitForTimeout(600);
    let preparations = 0;
    await page.route('**/livewire*/**', async route => {
        const body = route.request().method() === 'POST' ? route.request().postDataJSON() : null;
        if (body?.components?.some(c => c.calls.some(call => call.method === 'prepareForSave'))) {
            preparations++;
            await new Promise(resolve => setTimeout(resolve, 800));
        }
        await route.continue();
    });
    await page.locator(quantityInput).evaluate(input => {
        input.value = '0.5';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.closest('form').requestSubmit();
        input.closest('form').requestSubmit();
    });
    await expect(page.locator(quantityInput)).toBeDisabled();
    await expect.poll(async () => (await (await page.request.get(`/fixture/result/${fixture.order}`)).json()).quantities).toEqual([1.25, 0.5]);
    expect(preparations).toBe(1);
});

test('validation failure preserves the input and permits a keyboard retry', async ({ page }) => {
    const fixture = await start(page);
    await readyForm(page, 'quote', fixture, false);
    await page.evaluate(() => {
        const form = document.querySelector('form[x-data="crmProductForm"]');
        Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id')).$set('title', '', false);
    });
    await page.locator(quantityInput).fill('0.5');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByText('The title field is required.')).toBeVisible();
    await expect(page.locator(quantityInput)).toBeEnabled();
    await expect(page.locator(quantityInput)).toHaveValue('0.5');
    await page.locator('input[wire\\:model="title"]').fill('Retry quote');
    await page.locator(quantityInput).press('Enter');
    await expect.poll(async () => (await (await page.request.get(`/fixture/document/quote/${fixture.product}`)).json()).lines[0].quantity).toBe(0.5);
});

for (const action of ['prepareForSave', 'saveWithProducts']) {
    test(`network failure during ${action} restores editing and allows retry`, async ({ page }) => {
        const fixture = await start(page);
        await page.goto(`/fixture/delivery/${fixture.order}`);
        await page.waitForTimeout(600);
        let failed = false;
        await page.route('**/livewire*/**', async route => {
            const body = route.request().method() === 'POST' ? route.request().postDataJSON() : null;
            if (!failed && body?.components?.some(c => c.calls.some(call => call.method === action))) {
                failed = true;
                return route.abort();
            }
            await route.continue();
        });
        await page.locator(quantityInput).fill('0.5');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByRole('alert')).toContainText('Unable to save');
        await expect(page.locator(quantityInput)).toBeEnabled();
        await expect(page.locator(quantityInput)).toHaveValue('0.5');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect.poll(async () => (await (await page.request.get(`/fixture/result/${fixture.order}`)).json()).quantities).toEqual([1.25, 0.5]);
    });
}

for (const family of ['quote', 'order']) {
    test(`Enter in the create-product drawer on a ${family} creates the product, not the ${family}`, async ({ page }) => {
        const fixture = await start(page);
        await readyForm(page, family, fixture, false);
        const quotesBefore = (await (await page.request.get('/fixture/product-created/none')).json()).quotes;
        await page.evaluate(async () => {
            const editor = document.querySelector('[data-crm-product-editor]');
            await Livewire.find(editor.closest('[wire\\:id]').getAttribute('wire:id')).$set('showCreateProduct', true);
        });
        const name = page.locator('[data-crm-product-editor] input[wire\\:model="name"]');
        await expect(name).toBeVisible();
        await name.fill('Drawer product');
        await name.press('Enter');
        const created = async () => (await page.request.get('/fixture/product-created/Drawer%20product')).json();
        await expect.poll(async () => (await created()).product).toBe(true);
        await page.waitForTimeout(600);
        expect((await created()).quotes).toBe(quotesBefore);
        await expect(page.locator('form[x-data="crmProductForm"]')).toBeVisible();
        await expect(page.getByRole('alert')).toHaveCount(0);
    });
}

test('deal rows still submit directly from their parent', async ({ page }) => {
    const fixture = await start(page);
    await page.goto(`/fixture/form/deal/${fixture.documents.deal}`);
    await expect(page.locator('[data-crm-product-editor]')).toHaveCount(0);
    const quantity = page.locator('input[wire\\:model\\.live="products.0.quantity"]');
    await expect(quantity).toHaveValue('1.25');
    await page.evaluate(() => {
        const form = document.querySelector('form');
        const parent = Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id'));
        parent.$set('organization_name', 'Browser customer', false);
    });
    await quantity.fill('0.5');
    await page.getByRole('button', { name: 'Save changes', exact: true }).click();
    await expect.poll(async () => (await (await page.request.get(`/fixture/document/deal/${fixture.product}`)).json()).lines[0].quantity).toBe(0.5);
});

// Issue #142: a variation picked just before Save must not be saved at the
// previous variation's price.
async function readyVariationForm(page, family, fixture, edit) {
    await page.goto(`/fixture/form/${family}${edit ? '/'+fixture.variationDocuments[family] : ''}`);
    await expect(page.locator('[data-crm-product-editor]')).toBeVisible();
    await page.evaluate(async ({ family, product, edit }) => {
        const form = document.querySelector('form[x-data="crmProductForm"]');
        const parent = Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id'));
        await parent.$set('organization_name', 'Browser customer', false);
        if (family === 'purchase-order') await parent.$set('delivery_type', 'pickup', false);
        if (family === 'quote') await parent.$set('title', 'Browser variation document', false);
        if (!edit) {
            const editor = document.querySelector('[data-crm-product-editor]');
            await Livewire.find(editor.closest('[wire\\:id]').getAttribute('wire:id')).$set('products.0.id', product);
        }
    }, { family, product: fixture.variationProduct, edit });
    if (!edit) await page.locator(quantityInput).fill('2.5');
    // Let the quantity settle before the race is set up.
    await expect(page.locator(amountInput)).toHaveValue('30.85');
    await page.waitForTimeout(800);
}

// Hold the next child request that updates the rows until released.
async function holdRowUpdate(page) {
    let release;
    const held = new Promise(resolve => { release = resolve; });
    let started;
    const sent = new Promise(resolve => { started = resolve; });
    let holding = true;
    await page.route('**/livewire*/**', async route => {
        const body = route.request().method() === 'POST' ? route.request().postDataJSON() : null;
        if (holding && body?.components?.some(c => Object.keys(c.updates ?? {}).some(key => key.startsWith('products')))) {
            holding = false;
            started();
            await held;
        }
        await route.continue();
    });
    return { sent, release };
}

const amountInput = 'input[wire\\:model\\.blur="products.0.amount"]';
const variationSelect = 'select[wire\\:model\\.live="products.0.product_variation_id"]';

async function savedVariationLine(page, family, fixture) {
    const result = async () => (await page.request.get(`/fixture/document/${family}/${fixture.variationProduct}`)).json();
    await expect.poll(async () => (await result()).lines[0].product_variation_id).toBe(fixture.premium);
    return result();
}

// Premium at the 17.50 typed for it: 2.5 x 17.50 = 43.75, plus 10% tax.
async function expectTypedPrice(page, family, fixture) {
    const saved = await savedVariationLine(page, family, fixture);
    expect(saved.lines[0].price).toBe(1750);
    expect(saved.lines[0].amount).toBe(4375);
    expect(saved.lines[0].tax_amount).toBe(438);
    expect(saved.document.subtotal).toBe(4375);
}

for (const family of ['quote', 'order', 'invoice', 'purchase-order']) {
    for (const edit of [false, true]) {
        test(`${family} ${edit ? 'edit' : 'create'} saves a variation picked just before Save at its own price`, async ({ page }) => {
            const fixture = await start(page);
            await readyVariationForm(page, family, fixture, edit);
            const { sent, release } = await holdRowUpdate(page);
            await page.locator(variationSelect).selectOption({ label: 'Premium' });
            await sent;
            await page.getByRole('button', { name: /^Save/ }).click();
            await page.waitForTimeout(150);
            release();
            const saved = await savedVariationLine(page, family, fixture);
            expect(saved.lines[0].price).toBe(1999);
            expect(saved.lines[0].amount).toBe(4998);
            expect(saved.lines[0].tax_amount).toBe(500);
            expect(saved.document.subtotal).toBe(4998);
        });
    }
}

for (const edit of [false, true]) {
    test(`quote ${edit ? 'edit' : 'create'} saves a settled variation pick at its own price`, async ({ page }) => {
        const fixture = await start(page);
        await readyVariationForm(page, 'quote', fixture, edit);
        await page.locator(variationSelect).selectOption({ label: 'Premium' });
        await expect(page.locator(field('unit_price'))).toHaveValue('19.99');
        await page.getByRole('button', { name: /^Save/ }).click();
        const saved = await savedVariationLine(page, 'quote', fixture);
        expect(saved.lines[0].price).toBe(1999);
        expect(saved.lines[0].amount).toBe(4998);
        expect(saved.lines[0].tax_amount).toBe(500);
        expect(saved.document.subtotal).toBe(4998);
    });

    test(`quote ${edit ? 'edit' : 'create'} keeps a price typed after a settled variation pick`, async ({ page }) => {
        const fixture = await start(page);
        await readyVariationForm(page, 'quote', fixture, edit);
        await page.locator(variationSelect).selectOption({ label: 'Premium' });
        await expect(page.locator(field('unit_price'))).toHaveValue('19.99');
        await page.locator(field('unit_price')).fill('17.50');
        await page.getByRole('button', { name: /^Save/ }).click();
        await expectTypedPrice(page, 'quote', fixture);
    });

    // Issue #146: a price typed straight after a variation pick, saved
    // before the pick has settled, must not give way to the variation price.
    test(`quote ${edit ? 'edit' : 'create'} keeps a price typed while a variation pick is in flight`, async ({ page }) => {
        const fixture = await start(page);
        await readyVariationForm(page, 'quote', fixture, edit);
        const { sent, release } = await holdRowUpdate(page);
        await page.locator(variationSelect).selectOption({ label: 'Premium' });
        await sent;
        await page.locator(field('unit_price')).fill('17.50');
        await page.getByRole('button', { name: /^Save/ }).click();
        await page.waitForTimeout(150);
        release();
        await expectTypedPrice(page, 'quote', fixture);
    });
}

// Issue #146 as seen on a host: an earlier row request still in flight
// defers the variation pick, so the pick and the typed price reach the
// server together, after the price's debounce and with Save.
for (const family of ['quote', 'order', 'invoice', 'purchase-order']) {
    for (const edit of [false, true]) {
        test(`${family} ${edit ? 'edit' : 'create'} keeps a price typed with a deferred variation pick`, async ({ page }) => {
            const fixture = await start(page);
            await readyVariationForm(page, family, fixture, edit);
            const { sent, release } = await holdRowUpdate(page);
            await page.locator(field('comments')).fill('Earlier edit');
            await sent;
            await page.locator(variationSelect).selectOption({ label: 'Premium' });
            await page.locator(field('unit_price')).fill('17.50');
            await page.waitForTimeout(600);
            await page.getByRole('button', { name: /^Save/ }).click();
            await page.waitForTimeout(150);
            release();
            await expectTypedPrice(page, family, fixture);
        });
    }
}

test('a quantity put back while its change is in flight saves as put back', async ({ page }) => {
    const fixture = await start(page);
    await readyVariationForm(page, 'quote', fixture, false);
    const { sent, release } = await holdRowUpdate(page);
    await page.locator(quantityInput).fill('3');
    await sent;
    await page.locator(quantityInput).evaluate(input => {
        input.value = '2.5';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.closest('form').requestSubmit();
    });
    await page.waitForTimeout(150);
    release();
    // A new quote, not the fixture's existing one, holds the saved line.
    const result = async () => (await page.request.get(`/fixture/document/quote/${fixture.variationProduct}`)).json();
    await expect.poll(async () => (await result()).document.id).not.toBe(fixture.variationDocuments.quote);
    const saved = await result();
    expect(saved.lines[0].quantity).toBe(2.5);
    expect(saved.lines[0].amount).toBe(3085);
});

// Issue #147: on a two-line quote, a custom-field change followed by quick
// quantity typing must not put the quantities back before Save. The field
// goes to the server with the parent's next request, which also carries a
// copy of the product editor holding every row; when that request answers
// after newer quantities were typed, its older rows must not replace them.
test.describe('issue #147: custom field and quantities on a quote', () => {
    const quantity = index => `input[wire\\:model\\.live\\.debounce\\.500ms="products.${index}.quantity"]`;
    const projectCode = fixture => `input[wire\\:model="fields.${fixture.projectCode}"]`;
    const quoteResult = async (page, id) => (await page.request.get(`/fixture/quote-result/${id}`)).json();

    // Every Livewire request and response, attached to the test's report.
    function logLivewire(page) {
        const log = [];
        page.on('request', request => {
            if (request.method() !== 'POST' || !request.url().includes('/livewire')) return;
            log.push({ at: Date.now(), url: request.url(), request: request.postDataJSON() });
        });
        page.on('response', async response => {
            if (response.request().method() !== 'POST' || !response.url().includes('/livewire')) return;
            log.push({ at: Date.now(), url: response.url(), response: await response.json().catch(error => String(error)) });
        });
        return log;
    }

    // Hold the first request that carries a custom-field update until released.
    async function holdFieldUpdate(page) {
        let release;
        const held = new Promise(resolve => { release = resolve; });
        let started;
        const sent = new Promise(resolve => { started = resolve; });
        let holding = true;
        await page.route('**/livewire*/**', async route => {
            const body = route.request().method() === 'POST' ? route.request().postDataJSON() : null;
            if (holding && body?.components?.some(c => Object.keys(c.updates ?? {}).some(key => key.startsWith('fields.')))) {
                holding = false;
                started(body);
                await held;
            }
            await route.continue();
        });
        return { sent, release };
    }

    async function readyQuote(page, id) {
        await page.goto(`/fixture/form/quote/${id}`);
        await expect(page.locator('[data-crm-product-editor]')).toBeVisible();
        await page.evaluate(async () => {
            const form = document.querySelector('form[x-data="crmProductForm"]');
            const parent = Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id'));
            await parent.$set('organization_name', 'Browser customer', false);
        });
        await page.waitForTimeout(800);
    }

    async function settled(page) {
        await page.waitForLoadState('networkidle');
        await page.waitForTimeout(700);
        await page.waitForLoadState('networkidle');
    }

    async function saved(page, id, before) {
        await expect.poll(async () => (await quoteResult(page, id)).updated, { timeout: 10000 }).not.toBe(before.updated);
        return quoteResult(page, id);
    }

    for (const timing of ['before', 'after']) {
        test(`quantities typed while the custom-field request is pending survive its response arriving ${timing} Save`, async ({ page }, testInfo) => {
            const fixture = await start(page);
            const log = logLivewire(page);
            try {
                await readyQuote(page, fixture.twoLineQuote);
                await expect(page.locator(quantity(0))).toHaveValue('0.125');
                await expect(page.locator(quantity(1))).toHaveValue('1000');
                const before = await quoteResult(page, fixture.twoLineQuote);
                const { sent, release } = await holdFieldUpdate(page);
                // Project Code, then 2.5 and 3: their preview event sends the
                // field with the parent's request, which is held.
                await page.locator(projectCode(fixture)).fill('RETEST-1611-B');
                await page.locator(quantity(0)).fill('2.5');
                await page.locator(quantity(1)).fill('3');
                const field = await sent;
                expect(field.components.map(c => JSON.parse(c.snapshot).memo.name)).toContain('crm-model-products');
                // Typed while it is pending.
                await page.locator(quantity(0)).fill('1.25');
                await page.locator(quantity(1)).fill('2');
                await page.waitForTimeout(700);
                if (timing === 'before') {
                    release();
                    await settled(page);
                    await expect(page.locator(quantity(0))).toHaveValue('1.25');
                    await expect(page.locator(quantity(1))).toHaveValue('2');
                    await page.getByRole('button', { name: /^Save/ }).click();
                } else {
                    await page.getByRole('button', { name: /^Save/ }).click();
                    await page.waitForTimeout(150);
                    release();
                }
                const result = await saved(page, fixture.twoLineQuote, before);
                expect(result.projectCode).toBe('RETEST-1611-B');
                expect(result.quantities).toEqual([1.25, 2]);
                // 1.25 x 19.99 = 24.99 and 2 x 12.34 = 24.68; tax 2.50 + 2.47.
                expect(result.amounts).toEqual([2499, 2468]);
                expect([result.subtotal, result.tax, result.total]).toEqual([4967, 497, 5464]);
            } finally {
                await testInfo.attach('livewire-log', { body: JSON.stringify(log, null, 2), contentType: 'application/json' });
            }
        });
    }

    test('quantities alone on a two-line quote save as typed', async ({ page }) => {
        const fixture = await start(page);
        await readyQuote(page, fixture.twoLineQuote);
        const before = await quoteResult(page, fixture.twoLineQuote);
        await page.locator(quantity(0)).fill('2.5');
        await page.locator(quantity(1)).fill('3');
        await settled(page);
        await expect(page.locator(quantity(0))).toHaveValue('2.5');
        await expect(page.locator(quantity(1))).toHaveValue('3');
        await page.getByRole('button', { name: /^Save/ }).click();
        const result = await saved(page, fixture.twoLineQuote, before);
        expect(result.quantities).toEqual([2.5, 3]);
        // 2.5 x 19.99 = 49.98 and 3 x 12.34 = 37.02; tax 5.00 + 3.70.
        expect(result.amounts).toEqual([4998, 3702]);
        expect([result.subtotal, result.tax, result.total]).toEqual([8700, 870, 9570]);
    });

    test('a custom field and a quantity on a one-line quote save together', async ({ page }) => {
        const fixture = await start(page);
        await readyQuote(page, fixture.oneLineQuote);
        const before = await quoteResult(page, fixture.oneLineQuote);
        await page.locator(projectCode(fixture)).fill('RETEST-1611');
        await page.locator(quantity(0)).fill('7.5');
        await settled(page);
        await expect(page.locator(quantity(0))).toHaveValue('7.5');
        await page.getByRole('button', { name: /^Save/ }).click();
        const result = await saved(page, fixture.oneLineQuote, before);
        expect(result.projectCode).toBe('RETEST-1611');
        expect(result.quantities).toEqual([7.5]);
        // 7.5 x 19.99 = 149.93 (149.925, rounded half up), plus 10% tax.
        expect(result.amounts).toEqual([14993]);
        expect([result.subtotal, result.tax, result.total]).toEqual([14993, 1499, 16492]);
    });
});

// Issue #179: amounts are stored to 2 decimals. The mask cut a dinar price of
// 3.456 to 3.45 as it was typed, so nobody could tell; it has to stay in the
// field and be refused. Typed one key at a time, as the mask runs on each.
test.describe('issue #179: a third decimal of a dinar', () => {
    const tooFine = 'KWD amounts can have at most 2 decimal places';

    async function setCurrency(page, currency) {
        await page.evaluate(async currency => {
            const form = document.querySelector('form[x-data="crmProductForm"]');
            await Livewire.find(form.closest('[wire\\:id]').getAttribute('wire:id')).$set('currency', currency);
        }, currency);
    }

    async function retype(input, value) {
        // Not select-all: the field's keyup handler re-runs the mask, which
        // puts the caret back and drops the selection.
        await input.fill('');
        await input.pressSequentially(value, { delay: 40 });
    }

    for (const family of ['quote', 'order', 'invoice', 'purchase-order']) {
        test(`${family} shows and refuses it, then saves two decimals`, async ({ page }) => {
            const fixture = await start(page);
            const result = async () => (await page.request.get(`/fixture/document/${family}/${fixture.product}`)).json();
            const before = (await result()).document.id;
            await readyForm(page, family, fixture, false);
            await setCurrency(page, 'KWD');
            const price = page.locator(field('unit_price'));
            await expect(price).toHaveAttribute('data-decimals', '3');

            await retype(price, '3.456');
            await expect(price).toHaveValue('3.456');
            await expect(page.getByText(tooFine)).toBeVisible();
            await page.getByRole('button', { name: /^Save/ }).click();
            await page.waitForTimeout(800);
            await expect(price).toHaveValue('3.456');
            expect((await result()).document.id).toBe(before);

            await retype(price, '3.45');
            await page.locator(quantityInput).fill('10');
            await expect(page.getByText(tooFine)).toHaveCount(0);
            await expect(page.locator(amountInput)).toHaveValue('34.5');
            await page.getByRole('button', { name: /^Save/ }).click();
            await expect.poll(async () => (await result()).document.id).not.toBe(before);

            const saved = await result();
            expect(saved.document.currency).toBe('KWD');
            expect(saved.lines[0].price).toBe(345);
            expect(saved.lines[0].amount).toBe(3450);

            await page.goto(`/fixture/form/${family}/${saved.document.id}`);
            await expect(page.locator(field('unit_price'))).toHaveValue('3.45');
            await expect(page.getByText(tooFine)).toHaveCount(0);
        });
    }

    test('dollars still stop at two decimals, also once a dinar price is changed to them', async ({ page }) => {
        const fixture = await start(page);
        await readyForm(page, 'quote', fixture, false);
        const price = page.locator(field('unit_price'));
        await retype(price, '3.456');
        await expect(price).toHaveValue('3.45');

        await setCurrency(page, 'KWD');
        await expect(price).toHaveAttribute('data-decimals', '3');
        await retype(price, '3.456');
        await expect(page.getByText(tooFine)).toBeVisible();
        await setCurrency(page, 'USD');
        await expect(price).toHaveAttribute('data-decimals', '2');
        await expect(price).toHaveValue('3.46');
        await expect(page.getByText(tooFine)).toHaveCount(0);
        await retype(price, '7.891');
        await expect(price).toHaveValue('7.89');
    });

    test('a fraction of a yen is still seen and refused', async ({ page }) => {
        const fixture = await start(page);
        await readyForm(page, 'quote', fixture, false);
        await setCurrency(page, 'JPY');
        const price = page.locator(field('unit_price'));
        await retype(price, '18.49');
        await expect(price).toHaveValue('18.49');
        await expect(page.getByText('JPY has no decimals')).toBeVisible();
    });

    test('the Pay drawer shows and refuses it, then takes two decimals', async ({ page }) => {
        const fixture = await start(page);
        await readyForm(page, 'invoice', fixture, false);
        await setCurrency(page, 'KWD');
        await retype(page.locator(field('unit_price')), '3.45');
        await page.locator(quantityInput).fill('10');
        await expect(page.locator(amountInput)).toHaveValue('34.5');
        const invoice = async () => (await (await page.request.get(`/fixture/document/invoice/${fixture.product}`)).json()).document;
        const before = (await invoice()).id;
        await page.getByRole('button', { name: /^Save/ }).click();
        await expect.poll(async () => (await invoice()).id).not.toBe(before);

        await page.goto(`/fixture/invoice-pay/${(await invoice()).id}`);
        await page.getByRole('button', { name: 'Pay', exact: true }).first().click();
        const amount = page.locator('input[wire\\:model="amount"]');
        await expect(amount).toBeVisible();
        await expect(amount).toHaveValue('34.5');
        await retype(amount, '1.234');
        await expect(amount).toHaveValue('1.234');
        await amount.press('Enter');
        await expect(page.getByText(tooFine)).toBeVisible();
        expect((await invoice()).amount_paid ?? 0).toBe(0);
        await retype(amount, '1.23');
        await amount.press('Enter');
        await expect.poll(async () => (await invoice()).amount_paid).toBe(123);
    });

    test('the product form follows its currency select', async ({ page }) => {
        await start(page);
        await page.goto('/fixture/product-create');
        const price = page.locator('input[wire\\:model="unit_price"]');
        const currency = page.locator('[role=combobox][aria-label="Currency"]');
        const pick = async code => {
            await currency.click();
            await currency.fill(code);
            await currency.press('Enter');
        };
        await retype(price, '3.456');
        await expect(price).toHaveValue('3.45');
        await pick('KWD');
        await expect(price).toHaveAttribute('data-decimals', '3');
        await retype(price, '3.456');
        await expect(price).toHaveValue('3.456');
        await page.locator('input[wire\\:model="name"]').fill('Dinar product');
        await page.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByText(tooFine)).toBeVisible();
        await pick('USD');
        await expect(price).toHaveAttribute('data-decimals', '2');
        await expect(price).toHaveValue('3.46');
    });
});
