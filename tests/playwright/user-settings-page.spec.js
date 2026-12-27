// Coverage for usersc/user_settings.php (issue #1253).
//
// The page is the upstream users/user_settings.php plus marked custom parts. It calls
// forceReauth(), so it sends a session to users/reauth.php when its last
// sign-in or confirmation is older than the reauth window (15 minutes by
// default). Each test here logs in first, so the reauth window is still open.

const { test, expect } = require('@playwright/test');
const { ensureLoggedIn } = require('./auth-helper.js');

test.describe('User settings page — #1253', () => {

  test.beforeEach(async ({ page }) => {
    await ensureLoggedIn(page);
  });

  test('renders the settings form with expected fields', async ({ page }) => {
    await page.goto('usersc/user_settings.php', { waitUntil: 'domcontentloaded' });

    const currentUrl = page.url();
    test.skip(
      currentUrl.includes('login') || currentUrl.includes('Please Log In'),
      'Session not established locally — skipping user settings assertions'
    );

    expect(currentUrl).toContain('user_settings.php');

    await expect(page.locator('h1:has-text("Update your user settings")')).toBeVisible();

    // Form fields — id-based selectors match usersc/user_settings.php's rendered markup.
    // The registry has no username field on this page.
    await expect(page.locator('#username')).toHaveCount(0);
    await expect(page.locator('#fname')).toBeVisible();
    await expect(page.locator('#lname')).toBeVisible();
    await expect(page.locator('#email')).toBeVisible();

    await expect(page.locator('input[type="submit"]')).toBeVisible();

    // The registry shows no profile pictures. Upstream has a Gravatar picture and a notice here.
    await expect(page.locator('img[src*="gravatar.com"], .gravitar-message')).toHaveCount(0);

    // Password checklist from users/includes/password_meter.php.
    await expect(page.locator('#passwordhelp')).toBeVisible();
  });

  // Upstream has each button before its input. The registry pages have it after.
  for (const id of ['password', 'confirm']) {
    test(`the show button comes after #${id} in the tab order`, async ({ page }) => {
      await page.goto('usersc/user_settings.php', { waitUntil: 'load' });
      await page.locator(`#${id}`).focus();
      await page.keyboard.press('Tab');
      await expect(page.locator(`#${id} + .password_view_control`)).toBeFocused();
    });
  }

  test('renders the location picker', async ({ page }) => {
    await page.goto('usersc/user_settings.php', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#location-picker-settings-input')).toBeVisible();
    await expect(page.locator('#website')).toBeVisible();
  });

  // #2891: account-location-picker.js fills the real picker. The test only reads,
  // and needs a test account that has a stored location.
  test('the location picker shows the stored location', async ({ page }) => {
    await page.goto('usersc/user_settings.php', { waitUntil: 'load' });

    const data = JSON.parse(await page.locator('#location-picker-settings').getAttribute('data-picker'));
    expect(data.city, 'The test account has no stored city').toBeTruthy();
    expect(data.country, 'The test account has no stored country').toBeTruthy();

    await expect(page.locator('#location-picker-settings-input'))
      .toHaveValue([data.city, data.state, data.country].filter(Boolean).join(', '));
    await expect(page.locator('#location-picker-settings-selected'))
      .toBeVisible({ visible: Boolean(data.lat && data.lon) });
  });

  // #1512: the picker's select path on User Settings, which loads the same
  // location-picker.min.js as the join form. The search is stubbed.
  test('selecting a stubbed search result fills the hidden location fields', async ({ page }) => {
    const rome = {
      city: 'Rome', state: 'Lazio', country: 'Italy',
      lat: '41.8933203', lon: '12.4829321', display: 'Rome, Lazio, Italy',
    };
    await page.route('**/app/api/shared/location-search.php', async (route) => {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ success: true, results: [rome] }),
      });
    });
    await page.goto('usersc/user_settings.php', { waitUntil: 'domcontentloaded' });
    test.skip(
      page.url().includes('login') || page.url().includes('Please Log In'),
      'Session not established locally — skipping user settings assertions'
    );

    const input = page.locator('#location-picker-settings-input');
    await input.fill('Rome');
    const option = page.locator('#location-picker-settings-results [role="option"]');
    await expect(option).toHaveCount(1);
    await option.click();

    await expect(input).toHaveValue(rome.display);
    await expect(page.locator('#location-picker-settings-lat')).toHaveValue(rome.lat);
    await expect(page.locator('#location-picker-settings-lon')).toHaveValue(rome.lon);
    await expect(page.locator('#location-picker-settings-city')).toHaveValue(rome.city);
    await expect(page.locator('#location-picker-settings-country')).toHaveValue(rome.country);
  });

});
