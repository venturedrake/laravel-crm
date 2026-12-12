import { test, expect } from '@playwright/test';

// Issue #165: on a 390px screen the product page was ~432px wide, so the whole
// page scrolled sideways. Below `lg` the page grid and its two columns had no
// column template, so each got one implicit `auto` track, whose minimum is its
// items' min-content width. The variations table's width flowed up through its
// `overflow-x-auto` wrapper, which never got a bounded width to scroll inside.

const viewports = [
    { width: 320, height: 844 },
    { width: 390, height: 844 },
    { width: 1280, height: 900 },
];

// Measures the page's scroll width, every card against the viewport, and the
// table scrollers, with the elements past the right edge for a readable failure.
function measure() {
    const visible = element => element.getClientRects().length > 0;
    const describe = element => (element.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 30);
    const cards = [...document.querySelectorAll('.card')].filter(visible).map(card => {
        const rect = card.getBoundingClientRect();

        return {
            title: describe(card.querySelector('.card-body > div, .card-title') || card),
            left: Math.round(rect.left),
            right: Math.round(rect.right),
            top: Math.round(rect.top),
            inside: rect.left >= -1 && rect.right <= window.innerWidth + 1,
        };
    });
    const scrollers = [...document.querySelectorAll('.overflow-x-auto')].filter(visible).map(scroller => ({
        title: describe(scroller.closest('.card').querySelector('.card-body > div, .card-title') || scroller),
        scrollWidth: scroller.scrollWidth,
        clientWidth: scroller.clientWidth,
        right: Math.round(scroller.getBoundingClientRect().right),
    }));
    const wide = [...document.querySelectorAll('body *')].filter(visible)
        .filter(element => element.getBoundingClientRect().right > window.innerWidth + 1)
        .map(element => `${element.tagName.toLowerCase()}.${[...element.classList].slice(0, 4).join('.')} (${Math.round(element.getBoundingClientRect().right)}px) "${describe(element)}"`)
        .slice(0, 8);

    return { cards, scrollers, scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth, wide };
}

for (const viewport of viewports) {
    test(`product page fits the screen at ${viewport.width}px`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.request.get('/fixture/start');
        const { product } = await (await page.request.get('/fixture/product-narrow')).json();
        await page.goto(`/fixture/show/product/${product}`);
        await expect(page.getByText('Large-Bore-High-Pressure-Configuration')).toBeVisible();

        const result = await page.evaluate(measure);
        const where = `product page at ${viewport.width}px`;

        // Details, Prices, Variations.
        expect(result.cards.length, where).toBeGreaterThanOrEqual(3);
        expect.soft(result.scrollWidth, `${where}: page scrolls sideways; past the edge: ${result.wide.join(', ')}`).toBeLessThanOrEqual(result.innerWidth);
        for (const card of result.cards) {
            expect.soft(card.inside, `${where}: card "${card.title}" (${card.left}-${card.right}px) leaves the screen`).toBe(true);
        }
        for (const scroller of result.scrollers) {
            expect.soft(scroller.right, `${where}: the "${scroller.title}" table scroller leaves the screen`).toBeLessThanOrEqual(result.innerWidth + 1);
        }

        if (viewport.width === 320) {
            // The variations table is wider than the card, so it scrolls
            // inside its own wrapper rather than widening the page.
            const variations = page.locator('.card', { hasText: 'Large-Bore-High-Pressure' }).locator('.overflow-x-auto');
            const sizes = await variations.evaluate(element => ({ scrollWidth: element.scrollWidth, clientWidth: element.clientWidth }));
            expect(sizes.scrollWidth, `${where}: the variations table should overflow its scroller`).toBeGreaterThan(sizes.clientWidth);
            const scrolled = await variations.evaluate(element => {
                element.scrollLeft = element.scrollWidth;

                return element.scrollLeft;
            });
            expect(scrolled, `${where}: the variations table cannot be scrolled`).toBeGreaterThan(0);
        }

        if (viewport.width >= 1280) {
            // Desktop keeps its two columns: Prices to the right of Details.
            const box = name => page.locator('.card', { has: page.getByText(name, { exact: true }) }).first().boundingBox();
            const details = await box('Details');
            const prices = await box('Prices');
            expect(prices.x, `${where}: Prices is no longer beside Details`).toBeGreaterThan(details.x + details.width);
            expect(Math.round(prices.y), `${where}: Prices is no longer level with Details`).toBe(Math.round(details.y));
        }
    });
}
