// Regression test for issue #1817: the car history panel built image URLs from
// cars_hist.image snapshots and requested files that no longer exist. The
// server now lists those names in row.missing_images, and imagedisplay.js
// shows a placeholder for them without a request.
//
// history.php is stubbed, so the test needs no seeded car, only a login.

const { test, expect } = require('@playwright/test');
const { login } = require('./auth-helper.js');
const { CAR_ID_WITH_HISTORY } = require('./fixtures.js');

const MISSING = 'gone-photo.jpg';
const PRESENT = 'kept-photo.jpg';

const STUB_ROW = {
    operation: 'UPDATE',
    mtime: '2026-01-02 03:04:05',
    car_id: CAR_ID_WITH_HISTORY,
    year: '1968',
    type: '26',
    chassis: '1234',
    series: 'S4',
    variant: '',
    color: 'Red',
    engine: '',
    purchasedate: '',
    solddate: '',
    comments: '',
    image: JSON.stringify([MISSING, PRESENT]),
    missing_images: [MISSING],
    fname: 'Test',
    city: 'Town',
    state: 'CA',
    country: 'USA',
};

test.describe('Car history — missing image placeholder (issue #1817)', () => {
    // The history table drops the image column on narrow screens.
    test.use({ viewport: { width: 1600, height: 1000 } });

    test('shows a placeholder for a missing photo and does not request the file', async ({ page }) => {
        await login(page);

        const requested = [];
        page.on('request', (request) => requested.push(request.url()));
        // Match the path with a regex, so the route still matches if the URL gains a query string.
        await page.route(/\/app\/api\/cars\/history\.php/, (route) => route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify({ success: true, history: [STUB_ROW] }),
        }));

        await page.goto(`app/owner/cars/details.php?car_id=${CAR_ID_WITH_HISTORY}`, { waitUntil: 'networkidle' });
        await page.locator('#historyToggleBtn').click();

        const table = page.locator('#carHistoryTable');
        const photos = table.locator('img[data-car-photo]');
        await expect(photos).toHaveCount(2);

        const placeholder = table.locator('img[alt="Photo no longer available"]');
        await expect(placeholder).toHaveCount(1);
        await expect(placeholder).toBeVisible();
        await expect(placeholder).not.toHaveAttribute('srcset', /.*/);
        await expect(placeholder).toHaveAttribute('src', /app\/assets\/img\/elan-placeholder\.svg$/);

        // The present photo keeps its srcset.
        const kept = table.locator('img[data-car-photo]:not([alt="Photo no longer available"])');
        await expect(kept).toHaveAttribute('srcset', /kept-photo-resized-300\.jpg 300w/);

        // The missing file is never requested, under any resized name.
        expect(requested.filter((url) => url.includes('gone-photo'))).toEqual([]);

        // CSP blocks inline handlers, so none may appear in the rendered panel.
        const handlers = await page.locator('#historyDetails *').evaluateAll((els) =>
            els.flatMap((el) => el.getAttributeNames().filter((n) => n.startsWith('on'))));
        expect(handlers).toEqual([]);
    });
});
