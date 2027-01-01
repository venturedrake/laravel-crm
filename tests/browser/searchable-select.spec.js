import { test, expect, chromium } from '@playwright/test';

// Issue #172: country and currency are searchable selects. The list has options
// only while it is open, and each select binds to its row once, so a
// deleted address row must not leave the next one writing to it.
const country = (page, index) => page.locator(`input[id$="-addresses-${index}-country"]`);
const options = page => page.locator('[role=option]');
const field = (page, model) => page.locator(`[wire\\:model="${model}"]`);

async function result(page, name) {
    return (await page.request.get(`/fixture/organization-result/${encodeURIComponent(name)}`)).json();
}

function collectErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));

    return errors;
}

test('a country is found by typing, saved and shown again', async ({ page }) => {
    const errors = collectErrors(page);
    await page.request.get('/fixture/start');
    const name = `Searchable org ${Date.now()}`;

    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    await expect(options(page)).toHaveCount(0);

    await input.click();
    await expect(options(page)).toHaveCount(250);
    await expect(page.getByRole('option', { name: 'United States', exact: true })).toBeInViewport();
    await input.pressSequentially('swi');
    await expect(options(page)).toHaveText(['Switzerland']);
    await options(page).click();
    await expect(input).toHaveValue('Switzerland');
    await expect(options(page)).toHaveCount(0);

    // The last search is gone when the list opens again.
    await input.click();
    await expect(options(page)).toHaveCount(250);

    // Accents are optional, and what is typed is never read as a pattern.
    await input.fill('reunion');
    await expect(options(page)).toHaveText(['Réunion']);
    await input.fill('cocos (');
    await expect(options(page)).toHaveText(['Cocos (Keeling) Islands']);
    await input.fill('nowhere');
    await expect(page.getByText('No results found', { exact: true })).toBeVisible();

    // Leaving without a choice keeps the country.
    await field(page, 'name').click();
    await expect(input).toHaveValue('Switzerland');

    await field(page, 'name').fill(name);
    await field(page, 'addresses.0.line1').fill('Bahnhofstrasse 1');
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result(page, name)).addresses).toEqual([{ line1: 'Bahnhofstrasse 1', country: 'Switzerland' }]);

    const { id } = await result(page, name);
    await page.goto(`/fixture/organization/${id}`);
    await expect(country(page, 0)).toHaveValue('Switzerland');
    expect(errors).toEqual([]);
});

test('the list works from the keyboard', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');

    // Tabbing in selects the text, so typing replaces it.
    await field(page, 'addresses.0.code').focus();
    await page.keyboard.press('Tab');
    await expect(input).toBeFocused();
    await expect(options(page)).toHaveCount(0);
    await page.keyboard.type('land');
    await page.keyboard.press('ArrowDown');
    const active = await input.getAttribute('aria-activedescendant');
    const second = await page.locator(`#${active}`).textContent();
    expect(second).toBe(await options(page).nth(1).textContent());
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue(second);

    await page.keyboard.type('germ');
    await page.keyboard.press('Escape');
    await expect(options(page)).toHaveCount(0);
    await expect(input).toHaveValue(second);

    // Tab moves on to the next field rather than into the list.
    await page.keyboard.press('ArrowDown');
    await expect(options(page)).toHaveCount(250);
    await page.keyboard.press('Tab');
    await expect(options(page)).toHaveCount(0);
    await expect(input).not.toBeFocused();
    await expect(input).toHaveValue(second);
});

test('after a row is deleted the next one still saves its own country', async ({ page }) => {
    const errors = collectErrors(page);
    await page.request.get('/fixture/start');
    const name = `Two address org ${Date.now()}`;

    await page.goto('/fixture/organization');
    await field(page, 'name').fill(name);
    await field(page, 'addresses.0.line1').fill('First street');
    await page.locator('[wire\\:click="addAddress"]').click();
    await field(page, 'addresses.1.line1').fill('Second street');
    await country(page, 1).fill('swe');
    await page.keyboard.press('Enter');
    await expect(country(page, 0)).toHaveValue('United States');
    await expect(country(page, 1)).toHaveValue('Sweden');
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result(page, name)).addresses).toEqual([
        { line1: 'First street', country: 'United States' }, { line1: 'Second street', country: 'Sweden' },
    ]);

    const { id } = await result(page, name);
    await page.goto(`/fixture/organization/${id}`);
    await expect(country(page, 1)).toHaveValue('Sweden');
    await page.locator('[wire\\:click="deleteAddress(0)"]').click();
    await expect(country(page, 0)).toHaveCount(0);
    await expect(country(page, 1)).toHaveValue('Sweden');
    await country(page, 1).fill('swi');
    await page.keyboard.press('Enter');
    await expect(country(page, 1)).toHaveValue('Switzerland');
    await field(page, 'addresses.1.line1').fill('Bahnhofstrasse 1');
    await page.locator('button[type="submit"]').click();
    await expect.poll(async () => (await result(page, name)).addresses).toEqual([{ line1: 'Bahnhofstrasse 1', country: 'Switzerland' }]);
    expect(errors).toEqual([]);
});

test('a document currency reaches its lines as soon as it is picked', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    // The second is in the "create product" dialog, which has its own id.
    const currencies = page.locator('[role=combobox][aria-label="Currency"]');
    const ids = await currencies.evaluateAll(inputs => inputs.map(input => input.id));
    expect(ids).toHaveLength(2);
    expect(new Set(ids).size).toBe(2);
    const currency = currencies.first();
    await expect(currency).toHaveValue('US Dollar (USD)');
    await currency.fill('CHF');
    await expect(options(page)).toHaveText(['Swiss Franc (CHF)']);
    const lineCurrency = () => page.evaluate(() => window.Livewire.all().find(component => component.name.includes('model-products')).snapshot.data.currency);
    expect(await lineCurrency()).toBe('USD');
    await page.keyboard.press('Enter');
    await expect.poll(lineCurrency).toBe('CHF');
    await expect(currency).toHaveValue('Swiss Franc (CHF)');
});

test('Escape closes the list first and the create-product drawer second', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    const editor = page.locator('[data-crm-product-editor]');
    await expect(page.locator('[role=combobox][aria-label="Currency"]').first()).toHaveValue('US Dollar (USD)');
    await editor.evaluate(element => window.Livewire.find(element.closest('[wire\\:id]').getAttribute('wire:id')).$set('showCreateProduct', true));
    const drawer = editor.locator('.drawer-toggle');
    const name = editor.locator('input[wire\\:model="name"]');
    await expect(drawer).toBeChecked();
    await expect(name).toBeVisible();
    await name.fill('Half typed');

    const currency = editor.locator('[role=combobox][aria-label="Currency"]');
    await currency.click();
    await expect(options(page)).not.toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(options(page)).toHaveCount(0);
    await expect(drawer).toBeChecked();
    await expect(currency).toBeFocused();
    await expect(name).toHaveValue('Half typed');

    await page.keyboard.press('Escape');
    await expect(drawer).not.toBeChecked();
});

for (const stored of ['', 'AU']) {
    test(`a stored country that is ${stored ? 'not in the list' : 'missing'} does not stop a save`, async ({ page }) => {
        await page.request.get('/fixture/start');
        const ids = await (await page.request.get(`/fixture/stored-country/${stored}`)).json();
        const saved = async () => (await page.request.get(`/fixture/stored-country-result/${ids.organization}/${ids.order}`)).json();

        await page.goto(`/fixture/organization/${ids.organization}`);
        await expect(country(page, 0)).toHaveValue(stored);

        // Nothing is highlighted, so Enter has nothing to take.
        await country(page, 0).click();
        await expect(options(page)).toHaveCount(250);
        await expect(country(page, 0)).not.toHaveAttribute('aria-activedescendant');
        await page.keyboard.press('Enter');
        await page.keyboard.press('Escape');
        await expect(country(page, 0)).toHaveValue(stored);

        await field(page, 'description').fill('Changed');
        await page.locator('button[type="submit"]').click();
        await expect.poll(async () => (await saved()).description).toBe('Changed');

        // The browser cannot point at a field in a closed tab, so a check
        // that failed there would stop the save without a word.
        await page.goto(`/fixture/form/order/${ids.order}`);
        await expect(country(page, 'shipping')).toHaveValue(stored);
        await expect(country(page, 'shipping')).toBeHidden();
        await field(page, 'reference').fill('Changed');
        await page.locator('button[type="submit"]').click();
        await expect.poll(async () => (await saved()).reference).toBe('Changed');

        expect(await saved()).toMatchObject({ country: stored || null, countries: ['Australia', stored || null] });
    });
}

test('address autofill sets the country', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    await expect(country(page, 0)).toHaveValue('United States');
    const bound = () => page.evaluate(() => window.Livewire.all().find(component => component.name.includes('organization')).$wire.addresses[0]);

    // What Chrome does to each field when an address is picked: it sets the
    // value and sends focus, input and change, without moving the focus there.
    await field(page, 'addresses.0.line1').click();
    await country(page, 0).evaluate(input => {
        input.dispatchEvent(new FocusEvent('focus'));
        input.value = 'Australia';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await expect.poll(async () => (await bound()).country).toBe('Australia');
    await expect(options(page)).toHaveCount(0);
    await expect(field(page, 'addresses.0.line1')).toBeFocused();
    await field(page, 'name').click();
    await expect(country(page, 0)).toHaveValue('Australia');
});

for (const stored of ['United States', '']) {
    test(`address autofill sets the country in another language when it was ${stored || 'missing'}`, async ({ page }) => {
        await page.request.get('/fixture/start');
        const ids = await (await page.request.get(`/fixture/stored-country/${stored}`)).json();
        const saved = async () => (await page.request.get(`/fixture/stored-country-result/${ids.organization}/${ids.order}`)).json();
        await page.goto(`/fixture/organization/${ids.organization}`);
        const input = country(page, 0);
        await expect(input).toHaveValue(stored);

        // A German Chrome types its own name for the country in the text field
        // and picks the option in the select, unless that has it already.
        await field(page, 'addresses.0.line1').click();
        await input.evaluate(input => {
            const send = (element, value) => {
                element.value = value;
                for (const type of ['input', 'change']) element.dispatchEvent(new Event(type, { bubbles: true }));
            };
            const select = document.getElementById(`${input.id}-autofill`);
            send(input, 'Afghanistan (de)');
            if (select.value !== 'Afghanistan') send(select, 'Afghanistan');
            send(input, 'Afghanistan (de)');
        });
        await expect(input).toHaveValue('Afghanistan');
        await expect(options(page)).toHaveCount(0);
        await expect(field(page, 'addresses.0.line1')).toBeFocused();

        await field(page, 'description').fill('Changed');
        await page.locator('button[type="submit"]').click();
        await expect.poll(saved).toMatchObject({ description: 'Changed', country: 'Afghanistan' });
    });
}

test('the autofill of Chrome sets the country in a row between two others', async ({ baseURL, browserName }) => {
    test.skip(browserName !== 'chromium', 'Only Chromium lets a test start its autofill.');
    // The headless shell that the other tests run in has no autofill.
    const browser = await chromium.launch({ channel: 'chromium' });
    const page = await browser.newPage({ baseURL });
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    for (const row of [1, 2]) {
        await page.locator('[wire\\:click="addAddress"]').click();
        await expect(country(page, row)).toHaveValue('United States');
    }

    const selector = '[wire\\:model="addresses.1.line1"]';
    await page.locator(selector).click();
    const cdp = await page.context().newCDPSession(page);
    const { root } = await cdp.send('DOM.getDocument', { depth: 0 });
    const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector });
    const { node } = await cdp.send('DOM.describeNode', { nodeId });
    const fields = Object.entries({
        ADDRESS_HOME_STREET_ADDRESS: 'Dlouha 1', ADDRESS_HOME_LINE1: 'Dlouha 1', ADDRESS_HOME_CITY: 'Praha', ADDRESS_HOME_ZIP: '11000', ADDRESS_HOME_COUNTRY: 'CZ',
    }).map(([name, value]) => ({ name, value }));
    await cdp.send('Autofill.trigger', { fieldId: node.backendNodeId, address: { fields } });

    // An English Chrome types "Czechia" in the text field, which is not an
    // option, so this is the select's work.
    await expect(page.locator(selector)).toHaveValue('Dlouha 1');
    await expect(country(page, 1)).toHaveValue('Czech Republic');
    await expect(country(page, 0)).toHaveValue('United States');
    await expect(country(page, 2)).toHaveValue('United States');
    await browser.close();
});

test('a full name typed is taken on leaving, but never over an option that was clicked', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');

    await input.click();
    await page.keyboard.type('niger');
    await expect(options(page)).toHaveText(['Niger', 'Nigeria']);
    await options(page).last().click();
    await expect(input).toHaveValue('Nigeria');
    await expect(options(page)).toHaveCount(0);
    await expect(input).toBeFocused();
    await expect(input).toHaveValue('Nigeria');

    await input.click();
    await page.keyboard.type('niger');
    await page.keyboard.press('Escape');
    await page.keyboard.press('Tab');
    await expect(input).toHaveValue('Nigeria');

    await input.click();
    await page.keyboard.type('niger');
    await page.keyboard.press('Tab');
    await expect(input).toHaveValue('Niger');
});

for (const family of ['order', 'invoice', 'purchase-order']) {
    test(`a list that opens upwards on the ${family} form is not covered by other fields`, async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 440 });
        await page.request.get('/fixture/start');
        await page.goto(`/fixture/form/${family}`);
        const currency = page.locator('[role=combobox][aria-label="Currency"]').first();
        await expect(currency).toHaveValue('US Dollar (USD)');
        await currency.evaluate(input => window.scrollBy(0, input.getBoundingClientRect().bottom - window.innerHeight + 20));
        await currency.click();
        await page.keyboard.type('dollar');
        await expect(options(page).first()).toHaveText('Australian Dollar (AUD)');
        const list = page.locator('[role=listbox]:visible');
        await expect.poll(async () => (await list.boundingBox()).y).toBeLessThan((await currency.boundingBox()).y - 100);

        const covered = await list.evaluate(element => {
            const box = element.getBoundingClientRect();

            return [...element.querySelectorAll('[role=option]')].filter(option => {
                const { left, top, width, height } = option.getBoundingClientRect();
                const y = top + height / 2;

                return y > Math.max(box.top, 0) && y < box.bottom && document.elementFromPoint(left + width / 2, y) !== option;
            }).map(option => option.textContent);
        });
        expect(covered).toEqual([]);
        await options(page).nth(3).click();
        await expect(currency).not.toHaveValue('US Dollar (USD)');
    });
}

// Types each text in turn and lists those that Enter would not take as typed.
const wronglyHighlighted = (input, key) => input.evaluate(async (element, key) => {
    const wrong = [];
    for (const option of window.Alpine.$data(element).options) {
        const text = key === 'id' ? option.id : option.name.replace(/ \([A-Z]{3}\)$/, '');
        element.value = text;
        element.dispatchEvent(new Event('input', { bubbles: true }));
        await window.Alpine.nextTick();
        const active = document.getElementById(element.getAttribute('aria-activedescendant'))?.textContent;
        if (active !== option.name) wrong.push(`${text}: ${active}`);
    }

    return wrong;
}, key);

test('Enter takes the option whose name or code was typed, not one that contains it', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    await input.click();
    await page.keyboard.type('india');
    await expect(options(page)).toHaveText(['British Indian Ocean Territory', 'India']);
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue('India');
    expect(await wronglyHighlighted(input, 'name')).toEqual([]);

    await page.goto('/fixture/form/invoice');
    const currency = page.locator('[role=combobox][aria-label="Currency"]').first();
    await expect(currency).toHaveValue('US Dollar (USD)');
    await currency.fill('rub');
    await page.keyboard.press('Enter');
    await expect(currency).toHaveValue('Russian Ruble (RUB)');
    expect(await wronglyHighlighted(currency, 'id')).toEqual([]);
    expect(await wronglyHighlighted(currency, 'name')).toEqual([]);
});

test('leaving with another option highlighted does not take the name typed', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');

    await input.click();
    await page.keyboard.type('niger');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Tab');
    await expect(input).toHaveValue('United States');

    // Back on the name typed, it is taken again.
    await input.click();
    await page.keyboard.type('niger');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowUp');
    await page.keyboard.press('Tab');
    await expect(input).toHaveValue('Niger');
});

test('Enter keeps the option when the search is emptied', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');

    for (const keys of [['Space'], ['Backspace'], ['s', 'Backspace']]) {
        await field(page, 'addresses.0.code').focus();
        await page.keyboard.press('Tab');
        await expect(input).toBeFocused();
        for (const key of keys) await page.keyboard.press(key);
        await expect(options(page)).toHaveCount(250);
        await page.keyboard.press('Enter');
        await expect(options(page)).toHaveCount(0);
        await expect(input).toHaveValue('United States');
    }
});

test('a pointer resting on the list does not hold the arrow keys back', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    const active = async () => page.locator(`#${await input.getAttribute('aria-activedescendant')}`).textContent();

    await input.click();
    await page.keyboard.type('land');
    await expect(options(page).first()).toHaveText('Åland Islands');
    // Safari sends a mousemove from the same place after the list has scrolled.
    for (let step = 0; step < 4; step++) {
        await page.keyboard.press('ArrowDown');
        await options(page).nth(1).dispatchEvent('mousemove', { screenX: 300, screenY: 300 });
    }
    expect(await active()).toBe(await options(page).nth(4).textContent());

    const { x, y } = await options(page).nth(5).boundingBox();
    await page.mouse.move(x + 20, y + 10);
    await page.mouse.move(x + 25, y + 12);
    await expect.poll(active).toBe(await options(page).nth(5).textContent());
});

test('Tab goes on from the field after a pick with the mouse in the create-product drawer', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    const editor = page.locator('[data-crm-product-editor]');
    await expect(page.locator('[role=combobox][aria-label="Currency"]').first()).toHaveValue('US Dollar (USD)');
    await editor.evaluate(element => window.Livewire.find(element.closest('[wire\\:id]').getAttribute('wire:id')).$set('showCreateProduct', true));
    await expect(editor.locator('input[wire\\:model="name"]')).toBeVisible();

    const currency = editor.locator('[role=combobox][aria-label="Currency"]');
    await currency.click();
    await page.keyboard.type('CHF');
    await options(page).click();
    await expect(currency).toHaveValue('Swiss Franc (CHF)');
    await expect(options(page)).toHaveCount(0);
    await page.keyboard.press('Tab');
    await expect(editor.locator('select[wire\\:model="user_owner_id"]')).toBeFocused();
});

test('a tap on an option leaves the field, so that a phone closes its keyboard', async ({ browser, baseURL }) => {
    const context = await browser.newContext({ baseURL, hasTouch: true });
    const page = await context.newPage();
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    await input.tap();
    await page.keyboard.type('swi');
    await options(page).tap();
    await expect(input).toHaveValue('Switzerland');
    await page.waitForTimeout(200);
    await expect(input).not.toBeFocused();
    await context.close();
});

test('the name the field started with can be typed again after another was picked', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');

    // The browser sends no `change` for text the field held when it got focus.
    await field(page, 'addresses.0.code').focus();
    await page.keyboard.press('Tab');
    await page.keyboard.type('canada');
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue('Canada');
    // The text is selected a moment after the pick, for typing to replace it.
    await expect.poll(() => input.evaluate(element => element.selectionEnd - element.selectionStart)).toBe('Canada'.length);
    await page.keyboard.type('United States');
    await page.keyboard.press('Tab');
    await expect(input).not.toBeFocused();
    await expect(input).toHaveValue('United States');
});

test('Tab from an open list goes to the next field', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    const currency = page.locator('[role=combobox][aria-label="Currency"]').first();
    await expect(currency).toHaveValue('US Dollar (USD)');

    // A browser makes a list that scrolls a stop of its own for Tab.
    for (const open of [() => currency.click(), () => page.keyboard.press('ArrowDown'), () => page.keyboard.type('dollar')]) {
        await field(page, 'reference').focus();
        await page.keyboard.press('Tab');
        await expect(currency).toBeFocused();
        await open();
        await expect(options(page).nth(10)).toBeAttached();
        await page.keyboard.press('Tab');
        await expect(field(page, 'issue_date')).toBeFocused();
        await expect(options(page)).toHaveCount(0);
        await expect(currency).toHaveValue('US Dollar (USD)');
    }
});

test('Tab pressed right after Enter, Escape or a click keeps the focus on the next field', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    const currency = page.locator('[role=combobox][aria-label="Currency"]').first();
    await expect(currency).toHaveValue('US Dollar (USD)');

    const actions = {
        'Enter on a closed list': () => page.keyboard.press('Enter'),
        'Enter on an option': async () => { await page.keyboard.type('CHF'); await expect(options(page)).toHaveCount(1); return page.keyboard.press('Enter'); },
        'Escape': async () => { await page.keyboard.type('CHF'); await expect(options(page)).toHaveCount(1); return page.keyboard.press('Escape'); },
        'a click': async () => { await page.keyboard.type('CHF'); await expect(options(page)).toHaveCount(1); return options(page).click(); },
    };
    for (const [name, act] of Object.entries(actions)) {
        await field(page, 'reference').focus();
        await page.keyboard.press('Tab');
        await expect(currency).toBeFocused();
        // As fast as it can be: this timer is set before any that the select
        // sets when it handles the same event.
        await page.evaluate(() => {
            const leave = event => {
                if (event.type === 'click' ? ! event.target.matches('[role=option]') : ! ['Enter', 'Escape'].includes(event.key)) return;
                for (const type of ['keydown', 'click']) window.removeEventListener(type, leave, true);
                setTimeout(() => document.querySelector('[wire\\:model="issue_date"]').focus());
            };
            for (const type of ['keydown', 'click']) window.addEventListener(type, leave, true);
        });
        await act();
        await page.waitForTimeout(150);
        await expect(field(page, 'issue_date'), name).toBeFocused();
    }
});

test('a name with a curly apostrophe is found with a plain one', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/form/invoice');
    const currency = page.locator('[role=combobox][aria-label="Currency"]').first();
    await expect(currency).toHaveValue('US Dollar (USD)');
    for (const text of ["pa'anga", 'pa’anga']) {
        await currency.fill(text);
        await expect(options(page)).toHaveText(['Pa’anga (TOP)']);
    }
});

test('the keys that an input method takes do not work the list', async ({ page }) => {
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    await input.click();
    await page.keyboard.type('chi');
    const active = await input.getAttribute('aria-activedescendant');
    await expect(page.locator(`#${active}`)).toHaveText('Chile');

    // Chrome sends the first of each on a Mac, and Safari the second.
    for (const key of ['ArrowDown', 'Escape', 'Enter']) {
        for (const isComposing of [true, false]) {
            await input.evaluate((element, init) => element.dispatchEvent(new KeyboardEvent('keydown', init)), { key, isComposing, keyCode: 229, bubbles: true, cancelable: true });
        }
    }
    await page.waitForTimeout(100);
    await expect(input).toHaveValue('chi');
    await expect(input).toHaveAttribute('aria-activedescendant', active);
    await page.keyboard.type('na');
    await page.keyboard.press('Enter');
    await expect(input).toHaveValue('China');
});

test('the active option has an outline in a contrast theme, and only there', async ({ page, browserName }) => {
    test.skip(browserName === 'webkit', 'WebKit has no forced colours.');
    await page.request.get('/fixture/start');
    await page.goto('/fixture/organization');
    const input = country(page, 0);
    await expect(input).toHaveValue('United States');
    await input.click();
    await page.keyboard.type('land');
    await page.keyboard.press('ArrowDown');
    const outlined = () => options(page).evaluateAll(items => items.flatMap((item, index) => {
        const { outlineStyle, outlineWidth, outlineOffset } = getComputedStyle(item);

        return outlineStyle === 'none' ? [] : [`${index}: ${outlineStyle} ${outlineWidth} ${outlineOffset}`];
    }));

    expect(await outlined()).toEqual([]);
    await page.emulateMedia({ forcedColors: 'active' });
    await expect.poll(outlined).toEqual(['1: solid 2px -2px']);
    await page.keyboard.press('ArrowDown');
    await expect.poll(outlined).toEqual(['2: solid 2px -2px']);
});
