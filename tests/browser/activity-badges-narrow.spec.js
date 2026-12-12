import { test, expect } from '@playwright/test';

// Issue #164: on narrow screens the date badges on task, call, meeting and
// lunch cards spilled out of their cards. DaisyUI's .badge has a fixed height
// and no nowrap, so a squeezed badge wrapped its text past its own box, and
// the badge row could not wrap, so it pushed the card (and on the
// organization and person pages, the whole page) wider than the screen.

const viewports = [
    { width: 320, height: 844 },
    { width: 390, height: 844 },
    { width: 1280, height: 900 },
];

const tabs = [
    { name: 'Activity', titles: ['Follow up on the quarterly', 'Quarterly pricing review calls', 'Quarterly pricing review meetings', 'Quarterly pricing review lunches'] },
    { name: 'Tasks', titles: ['Follow up on the quarterly'] },
    { name: 'Calls', titles: ['Quarterly pricing review calls'] },
    { name: 'Meetings', titles: ['Quarterly pricing review meetings'] },
    { name: 'Lunches', titles: ['Quarterly pricing review lunches'] },
];

// Measures every visible badge and task "requested by / assigned to" line in
// the visible tab panel against its own card, plus the page's scroll width.
function measure() {
    const visible = element => element.getClientRects().length > 0;
    const panel = [...document.querySelectorAll('.tab-content')].find(visible);
    const inside = (inner, outer) => inner.left >= outer.left - 1 && inner.right <= outer.right + 1
        && inner.top >= outer.top - 1 && inner.bottom <= outer.bottom + 1;
    const describe = element => (element.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60);

    const cards = [...panel.querySelectorAll('.card')];
    const badges = [...panel.querySelectorAll('.card .badge')].filter(visible).map(badge => {
        const card = badge.closest('.card');
        const rect = badge.getBoundingClientRect();

        return {
            text: describe(badge),
            card: cards.indexOf(card),
            insideCard: inside(rect, card.getBoundingClientRect()),
            spill: badge.scrollHeight - badge.clientHeight,
            height: Math.round(rect.height),
            top: Math.round(rect.top),
        };
    });
    const people = [...panel.querySelectorAll('.card small')].filter(visible).map(small => ({
        text: describe(small),
        insideCard: inside(small.getBoundingClientRect(), small.closest('.card').getBoundingClientRect()),
    }));
    // Elements reaching past the viewport, for a readable failure message.
    const wide = [...document.querySelectorAll('body *')].filter(visible)
        .filter(element => element.getBoundingClientRect().right > window.innerWidth + 1)
        .map(element => `${element.tagName.toLowerCase()}.${[...element.classList].slice(0, 4).join('.')} "${describe(element).slice(0, 30)}"`)
        .slice(0, 8);

    return { badges, people, scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth, wide };
}

for (const type of ['organization', 'person']) {
    for (const viewport of viewports) {
        test(`${type} activity badges stay inside their cards at ${viewport.width}px`, async ({ page }) => {
            await page.setViewportSize(viewport);
            await page.request.get('/fixture/start');
            const ids = await (await page.request.get('/fixture/activity-narrow')).json();
            await page.goto(`/fixture/show/${type}/${ids[type]}`);
            // Known, separate overflow: Mary's tab strip (seven nowrap labels,
            // ~522px) sets the min-content width of the show page's single
            // `auto` grid track on mobile, so it widens the page on its own.
            // Take its intrinsic width out so the page-width check below still
            // catches anything else, the activity cards included.
            await page.addStyleTag({ content: '.tabs { contain: inline-size; }' });

            for (const tab of tabs) {
                await page.locator('label.tab', { hasText: new RegExp(`^\\s*${tab.name}\\s*$`) }).click();
                // Wait for the switch: the Activity panel holds every title
                // too, so a title alone does not prove the tab changed.
                const panel = page.locator('.tab-content:visible');
                await expect(panel).toHaveCount(1);
                await expect(panel.getByText(/ created a /)).toHaveCount(tab.name === 'Activity' ? 4 : 0);
                // The record tabs are lazy and load once on screen, which on
                // a tall page at 320px is below the fold.
                await panel.evaluate(element => element.scrollIntoView());
                for (const title of tab.titles) {
                    await expect(panel.locator('.card', { hasText: title }).first()).toBeVisible();
                }

                const result = await page.evaluate(measure);
                const where = `${type} ${tab.name} tab at ${viewport.width}px`;

                // Task: status, start, due. Call, meeting, lunch: start, finish.
                expect(result.badges.length, where).toBeGreaterThanOrEqual(tab.name === 'Activity' ? 9 : 2);
                for (const badge of result.badges) {
                    expect.soft(badge.insideCard, `${where}: badge "${badge.text}" leaves its card`).toBe(true);
                    expect.soft(badge.spill, `${where}: badge "${badge.text}" text spills out of a ${badge.height}px badge`).toBeLessThanOrEqual(1);
                }
                for (const line of result.people) {
                    expect.soft(line.insideCard, `${where}: "${line.text}" leaves its card`).toBe(true);
                }
                expect.soft(result.scrollWidth, `${where}: page scrolls sideways; past the edge: ${result.wide.join(', ')}`).toBeLessThanOrEqual(result.innerWidth);

                // Desktop in a record's own tab is unchanged: each card's badges
                // share one row, each on one line at DaisyUI's badge-sm height.
                // (The Activity tab is excluded: its half-width, indented cards
                // squeezed the badges on desktop too.)
                if (viewport.width >= 1280 && tab.name !== 'Activity') {
                    for (const badge of result.badges) {
                        expect.soft(badge.height, `${where}: badge "${badge.text}" wrapped on desktop`).toBeLessThanOrEqual(20);
                        const first = result.badges.find(other => other.card === badge.card);
                        expect.soft(badge.top, `${where}: badge "${badge.text}" moved to its own row on desktop`).toBe(first.top);
                    }
                }
            }
        });
    }
}
