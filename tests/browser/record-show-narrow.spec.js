import { test, expect } from '@playwright/test';

// Issue #180: at 390px and 320px the order, quote, lead, deal, invoice,
// delivery and purchase order pages scrolled sideways, and at 320px so did the
// dashboard and the feature page. Same cause as #165 and #169: below `lg` the
// page grid and its columns had no column template, so each got one implicit
// `auto` track, whose minimum is its items' min-content width. On the record
// pages Mary's activity tab strip (seven to ten nowrap labels) set it; on the
// dashboard and the feature page the Chart.js canvases, which start 300px wide.
// The line-item tables and the header's row of buttons came next.

const viewports = [
    { width: 320, height: 844 },
    { width: 390, height: 844 },
    { width: 1280, height: 900 },
];

// `tabs`: the activity tabs. `table`: the title of the line-item card, and
// whether the table is wider than a 320px screen (the delivery's two columns
// are not).
const pages = {
    order: { tabs: 10, table: { title: 'Order items (2)', overflows: true } },
    quote: { tabs: 8, table: { title: 'Quote items (2)', overflows: true } },
    lead: { tabs: 7 },
    deal: { tabs: 7, table: { title: 'Products (2)', overflows: true } },
    invoice: { tabs: 7, table: { title: 'Invoice lines (1)', overflows: true } },
    delivery: { tabs: 7, table: { title: 'Delivery items (1)', overflows: false } },
    'purchase-order': { tabs: 7, table: { title: 'Purchase order lines (1)', overflows: true } },
    dashboard: { charts: 4, columns: ['Upcoming Tasks', 'Recent Activity'] },
    feature: { charts: 2, columns: ['Details', 'Activity'] },
};

// Measures the page's scroll width, every card, every button in the header and
// the tab strip against the viewport, with the elements past the right edge for
// a readable failure. Content scrolled inside a strip or a table is left out of
// that list, and so are the off-canvas drawers: none of them widens the page.
function measure() {
    const width = document.documentElement.clientWidth;
    const visible = element => element.getClientRects().length > 0 && getComputedStyle(element).visibility !== 'hidden';
    const describe = element => (element.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 30);
    const box = (element, name) => {
        const rect = element.getBoundingClientRect();

        return { name, left: Math.round(rect.left), right: Math.round(rect.right), inside: rect.left >= -1 && rect.right <= width + 1 };
    };
    const cards = [...document.querySelectorAll('.card')].filter(visible).filter(card => !card.closest('.drawer'))
        .map(card => box(card, `card "${describe(card.querySelector('.card-body > div, .card-title') || card)}"`));
    const buttons = [...document.querySelectorAll('.crm-content > div:first-child :is(a, button, select)')].filter(visible)
        .filter(button => !button.closest('.drawer, dialog'))
        .map(button => box(button, `header button "${describe(button) || button.getAttribute('href') || button.getAttribute('wire:click.prevent') || button.className}"`));
    const strips = [...document.querySelectorAll('.tabs')].filter(visible).map(strip => box(strip, 'the activity tab strip'));
    const wide = [...document.querySelectorAll('body *')].filter(visible)
        .filter(element => !element.parentElement.closest('.drawer, dialog, .tabs, .overflow-x-auto'))
        .filter(element => element.getBoundingClientRect().right > width + 1)
        .map(element => `${element.tagName.toLowerCase()}.${[...element.classList].slice(0, 4).join('.')} (${Math.round(element.getBoundingClientRect().right)}px) "${describe(element)}"`)
        .slice(0, 8);

    return { cards, buttons, strips, wide, scrollWidth: document.documentElement.scrollWidth, clientWidth: width };
}

// A box whose content is wider than it is scrolls it, rather than widening the page.
async function expectScrolls(locator, what) {
    const sizes = await locator.evaluate(element => {
        element.scrollLeft = element.scrollWidth;
        const scrolled = element.scrollLeft;
        element.scrollLeft = 0;

        return { scrollWidth: element.scrollWidth, clientWidth: element.clientWidth, scrolled };
    });
    expect(sizes.scrollWidth, `${what} should be wider than its box`).toBeGreaterThan(sizes.clientWidth);
    expect(sizes.scrolled, `${what} cannot be scrolled`).toBeGreaterThan(0);
}

const card = (page, title) => page.locator('.card', { has: page.getByText(title, { exact: true }) }).first();

for (const [type, expected] of Object.entries(pages)) {
    for (const viewport of viewports) {
        test(`${type} page fits the screen at ${viewport.width}px`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await page.request.get('/fixture/start');
            const records = await (await page.request.get('/fixture/record-narrow')).json();
            await page.goto(type === 'dashboard' ? '/fixture/dashboard' : `/fixture/show/${type}/${records[type].id}`);
            const where = `${type} page at ${viewport.width}px`;

            const tabs = page.locator('.tabs');
            if (expected.tabs) {
                await expect(tabs.locator('label.tab')).toHaveCount(expected.tabs);
            }
            if (expected.charts) {
                await page.waitForFunction(count => {
                    const canvases = [...document.querySelectorAll('canvas')];

                    return canvases.length === count && canvases.every(canvas => window.Chart.getChart(canvas));
                }, expected.charts);
                // The charts follow the size of their card on the next frames.
                await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
            }

            const result = await page.evaluate(measure);
            expect(result.cards.length, where).toBeGreaterThanOrEqual(2);
            expect(result.buttons.length, where).toBeGreaterThanOrEqual(1);
            expect.soft(result.scrollWidth, `${where}: page scrolls sideways; past the edge: ${result.wide.join(', ')}`).toBeLessThanOrEqual(result.clientWidth);
            for (const { name, left, right, inside } of [...result.cards, ...result.buttons, ...result.strips]) {
                expect.soft(inside, `${where}: ${name} (${left}-${right}px) leaves the screen`).toBe(true);
            }

            if (type === 'order') {
                // Both addresses, in full, inside the Details card. The text is
                // measured, not its element, which text can run out of.
                for (const [label, street] of [['Billing Address', 'Accounts Payable, Level 42'], ['Shipping Address', 'Receiving Dock 17']]) {
                    const row = card(page, 'Details').locator('div.flex-row', { has: page.getByText(label, { exact: true }) });
                    await expect(row).toContainText(street);
                    const inside = await row.evaluate(element => {
                        const outer = element.closest('.card').getBoundingClientRect();
                        const range = document.createRange();
                        range.selectNodeContents(element.querySelector('span'));

                        return [...range.getClientRects()].every(rect => rect.left >= outer.left && rect.right <= outer.right);
                    });
                    expect.soft(inside, `${where}: the ${label} runs out of its card`).toBe(true);
                }
            }

            if (viewport.width === 320) {
                if (expected.table) {
                    const scroller = card(page, expected.table.title).locator('.overflow-x-auto', { has: page.locator('table') });
                    await expect(scroller, `${where}: the line items have no scroller`).toHaveCount(1);
                    if (expected.table.overflows) {
                        await expectScrolls(scroller, `${where}: the line-item table`);
                    }
                }
                if (expected.tabs) {
                    await expectScrolls(tabs, `${where}: the tab strip`);

                    // The last tab is reachable and still switches the panel.
                    await tabs.locator('label.tab', { hasText: /^\s*Files\s*$/ }).click();
                    await expect(tabs.locator('label.tab.tab-active')).toHaveText(/Files/);
                    await expect(page.locator('.tab-content:visible')).toHaveCount(1);
                }
            }

            if (viewport.width >= 1280) {
                // Desktop keeps its two columns.
                const left = await card(page, expected.columns?.[0] ?? 'Details').boundingBox();
                const right = await (expected.columns ? card(page, expected.columns[1]) : tabs).boundingBox();
                expect(right.x, `${where}: the two columns are no longer side by side`).toBeGreaterThan(left.x + left.width);
            }
        });
    }
}
