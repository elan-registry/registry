const { test, expect } = require('@playwright/test');

/**
 * Regression guard for account enumeration during registration (#1406).
 *
 * usersc/join.php must show the identical generic failure response whether
 * or not the submitted email already belongs to an existing account — an
 * attacker must not be able to distinguish "email taken" from any other
 * validation failure by observing HTTP status, redirect target, or
 * rendered message text.
 *
 * This spec is scoped to response-shape only. It does not verify the
 * silent recovery-notification email is actually delivered — that's the
 * PHPUnit layer's job (tests/unit/auth/RegistrationRecoveryNotifierTest.php),
 * matching this project's existing practice of never sending real email
 * from a Playwright spec.
 *
 * usersc/join.php is the live registration handler — UserSpice's core
 * loader transparently redirects /users/join.php requests here when the
 * override exists, so this spec targets it directly to avoid an extra
 * redirect hop in each request.
 *
 * @group security
 * @group enumeration
 */

const JOIN_PAGE = 'usersc/join.php';

async function getCsrfFromJoinForm(page) {
  await page.goto(JOIN_PAGE, { waitUntil: 'domcontentloaded' });
  const token = await page.inputValue('input[name="csrf"]', { timeout: 3000 });
  expect(token, 'CSRF token must be present on the registration form').toBeTruthy();
  return token;
}

function uniqueEmail(label) {
  return `enum-test-${label}-${Date.now()}-${Math.floor(Math.random() * 100000)}@example.com`;
}

async function attemptRegistration(page, csrf, overrides = {}) {
  const form = {
    fname: 'Enum',
    lname: 'Test',
    email: uniqueEmail('unused'),
    password: 'CorrectHorseBatteryStaple1!',
    confirm: 'CorrectHorseBatteryStaple1!',
    csrf,
    ...overrides,
  };

  return page.request.post(JOIN_PAGE, {
    form,
    maxRedirects: 0,
  });
}

// A page load drains the session's flash message, so each failure needs its own
// session and must be read before anything else loads a page in it.
async function failRegistrationInOwnSession(browser, email) {
  const context = await browser.newContext();
  try {
    const page = await context.newPage();
    const csrf = await getCsrfFromJoinForm(page);
    const response = await attemptRegistration(page, csrf, {
      email,
      confirm: 'DoesNotMatchThePassword1!',
    });
    const status = response.status();
    const location = response.headers()['location'];
    const rendered = await context.request.get(new URL(location, page.url()).toString());
    return { status, location, body: await rendered.text() };
  } finally {
    await context.close();
  }
}

test.describe('Registration account enumeration (#1406)', () => {
  test('failed registration response is identical for an existing vs. a new email', async ({ page, browser }) => {
    // 1. Create a real account with a unique, throwaway email.
    const existingEmail = uniqueEmail('existing');
    const csrf = await getCsrfFromJoinForm(page);
    const signupResponse = await attemptRegistration(page, csrf, { email: existingEmail });

    // Successful registration redirects to users/complete.php; a FAILED
    // registration also redirects (back to currentPage()), so a bare 3xx
    // status check would pass vacuously even if step 1 never actually
    // created an account — assert the redirect target itself.
    expect(signupResponse.status(), 'Initial signup must succeed (redirect)').toBeGreaterThanOrEqual(300);
    expect(signupResponse.status(), 'Initial signup must succeed (redirect)').toBeLessThan(400);
    expect(
      signupResponse.headers()['location'],
      'Initial signup must redirect to users/complete.php — a failure redirect back to the join page would mean step 1 never created the account, making the rest of this test vacuous'
    ).toContain('users/complete.php');

    // 2. Attempt registration again with the SAME (now-existing) email, but
    //    an intentionally invalid field — exercises the failure branch with
    //    an email that DOES exist.
    const existingEmailFailure = await failRegistrationInOwnSession(browser, existingEmail);

    // 3. Attempt registration with a fresh, definitely-unused email and the
    //    same invalid field — exercises the failure branch with an email
    //    that does NOT exist.
    const newEmailFailure = await failRegistrationInOwnSession(browser, uniqueEmail('fresh'));

    // Both failures must be indistinguishable: same status, same redirect target.
    expect(existingEmailFailure.status).toBe(newEmailFailure.status);
    expect(existingEmailFailure.location).toBe(newEmailFailure.location);

    // Confirm the rendered flash-message text is byte-identical — the actual
    // enumeration vector this issue closes.
    const existingEmailBody = existingEmailFailure.body;
    const newEmailBody = newEmailFailure.body;

    // Extract just the flash-message text rather than comparing full pages
    // byte-for-byte (session-specific tokens/timestamps elsewhere in the
    // page would make a full-body comparison flaky). join.php's registration
    // failure renders as a server-side modal (usersc/views/_join.php,
    // #1406) rather than the default client-side toast, so the message is
    // present directly in the raw HTML body — no JS execution needed to
    // read it.
    const flashMessageRegex = /<div class="alert alert-danger mb-0">([\s\S]*?)<\/div>/;
    const existingEmailMessage = existingEmailBody.match(flashMessageRegex)?.[1];
    const newEmailMessage = newEmailBody.match(flashMessageRegex)?.[1];

    expect(existingEmailMessage, 'Existing-email failure must render a flash message').toBeTruthy();
    expect(newEmailMessage, 'New-email failure must render a flash message').toBeTruthy();
    // A rate-limit message is also identical for both, so pin the generic text.
    expect(existingEmailMessage).toContain('Check your inbox');
    expect(existingEmailMessage).toBe(newEmailMessage);
  });

  test('registering with an already-used email does not disclose existence via response text', async ({ page, browser }) => {
    const existingEmail = uniqueEmail('existing2');
    const csrf = await getCsrfFromJoinForm(page);
    const signupResponse = await attemptRegistration(page, csrf, { email: existingEmail });
    expect(
      signupResponse.headers()['location'],
      'Initial signup must succeed, or the email below does not exist yet'
    ).toContain('users/complete.php');

    const failure = await failRegistrationInOwnSession(browser, existingEmail);
    const body = failure.body.toLowerCase();

    // An error page also has none of the terms below, so require the real message.
    expect(body, 'The failure must render the generic message').toContain('check your inbox');

    const disclosureTerms = ['already exists', 'already registered', 'already in use', 'already taken'];
    for (const term of disclosureTerms) {
      expect(body, `Response must not disclose email existence via the phrase "${term}"`).not.toContain(term);
    }
  });
});
