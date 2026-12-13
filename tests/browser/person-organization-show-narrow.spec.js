import { test, expect } from '@playwright/test';

// Issue #169: on a 390px screen the person and organization pages were ~533px
// wide, so the whole page scrolled sideways. Same cause as #165 (the product
// page): below `lg` the page grid and its columns had no column template, so
// each got one implicit `auto` track, whose minimum is its items' min-content
// width. Mary's activity tab strip (seven nowrap labels, ~522px) set that
// minimum, so its own `overflow-x-auto` never got a bounded width to scroll
// inside; a long related contact's name did the same in its card.

const viewports = [
    { width: 320, height: 844 },
    { width: 390, height: 844 },
    { width: 1280, height: 900 },
];

// Measures the page's scroll width, every card and the tab strip against the
// viewport, with the elements past the right edge for a readable failure.
// Off-canvas drawers and the tab labels scrolled inside the strip are left out
// of that list: neither widens the page.
function measure() {
    const visible = element => element.getClientRects().length > 0;
    const describe = element => (element.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 30);
    const cards = [...document.querySelectorAll('.card')].filter(visible)
        .filter(card => !card.closest('.drawer'))
        .map(card => {
            const rect = card.getBoundingClientRect();

            return {
                title: describe(card.querySelector('.card-body > div, .card-title') || card),
                left: Math.round(rect.left),
                right: Math.round(rect.right),
                inside: rect.left >= -1 && rect.right <= window.innerWidth + 1,
            };
        });
    const tabs = document.querySelector('.tabs');
    const wide = [...document.querySelectorAll('body *')].filter(visible)
        .filter(element => !element.closest('.drawer, .tabs'))
        .filter(element => element.getBoundingClientRect().right > window.innerWidth + 1)
        .map(element => `${element.tagName.toLowerCase()}.${[...element.classList].slice(0, 4).join('.')} (${Math.round(element.getBoundingClientRect().right)}px) "${describe(element)}"`)
        .slice(0, 8);

    return {
        cards,
        tabsRight: Math.round(tabs.getBoundingClientRect().right),
        scrollWidth: document.documentElement.scrollWidth,
        innerWidth: window.innerWidth,
        wide,
    };
}

for (const type of ['person', 'organization']) {
    for (const viewport of viewports) {
        test(`${type} page fits the screen at ${viewport.width}px`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await page.request.get('/fixture/start');
            const ids = await (await page.request.get('/fixture/contact-narrow')).json();
            await page.goto(`/fixture/show/${type}/${ids[type]}`);
            await expect(page.getByText('procurement.department.head@consolidated-hydraulic-engineering.example.com').first()).toBeVisible();
            // The related contact, named in the other record.
            await expect(page.getByRole('link', { name: type === 'person' ? 'Consolidated-International' : 'Wolverhampton-Cholmondeley' })).toBeVisible();
            const tabs = page.locator('.tabs');
            await expect(tabs.locator('label.tab')).toHaveCount(7);

            const result = await page.evaluate(measure);
            const where = `${type} page at ${viewport.width}px`;

            // Details, Related people, Related organizations, and the activity cards.
            expect(result.cards.length, where).toBeGreaterThanOrEqual(3);
            expect.soft(result.scrollWidth, `${where}: page scrolls sideways; past the edge: ${result.wide.join(', ')}`).toBeLessThanOrEqual(result.innerWidth);
            for (const card of result.cards) {
                expect.soft(card.inside, `${where}: card "${card.title}" (${card.left}-${card.right}px) leaves the screen`).toBe(true);
            }
            expect.soft(result.tabsRight, `${where}: the activity tab strip leaves the screen`).toBeLessThanOrEqual(result.innerWidth + 1);

            // The related contact's remove button stays inside its card.
            const remove = page.locator('.card', { hasText: type === 'person' ? 'Consolidated-International' : 'Wolverhampton-Cholmondeley' })
                .locator('button.btn-error').first();
            const removeBox = await remove.boundingBox();
            expect.soft(removeBox.x + removeBox.width, `${where}: the related contact's remove button leaves the screen`).toBeLessThanOrEqual(result.innerWidth + 1);

            if (viewport.width === 320) {
                // The tab labels are wider than the screen, so they scroll
                // inside the strip rather than widening the page.
                const sizes = await tabs.evaluate(element => ({ scrollWidth: element.scrollWidth, clientWidth: element.clientWidth }));
                expect(sizes.scrollWidth, `${where}: the tab labels should overflow the strip`).toBeGreaterThan(sizes.clientWidth);
                const scrolled = await tabs.evaluate(element => {
                    element.scrollLeft = element.scrollWidth;

                    return element.scrollLeft;
                });
                expect(scrolled, `${where}: the tab strip cannot be scrolled`).toBeGreaterThan(0);

                // The last tab is reachable and still switches the panel.
                await tabs.locator('label.tab', { hasText: /^\s*Files\s*$/ }).click();
                await expect(tabs.locator('label.tab.tab-active')).toHaveText(/Files/);
                await expect(page.locator('.tab-content:visible')).toHaveCount(1);
                await expect(page.locator('.tab-content:visible').getByText('Follow up on the quarterly')).toHaveCount(0);
            }

            if (viewport.width >= 1280) {
                // Desktop keeps its two columns: the activity tabs beside Details.
                const details = await page.locator('.card', { has: page.getByText('Details', { exact: true }) }).first().boundingBox();
                const strip = await tabs.boundingBox();
                expect(strip.x, `${where}: the activity tabs are no longer beside Details`).toBeGreaterThan(details.x + details.width);
            }
        });
    }
}
