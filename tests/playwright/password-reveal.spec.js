// Show/hide password controls on login, join and User Settings.
//
// Each control is a button that toggles with the keyboard, reports its state
// in aria-pressed, and sets the field back to type="password" before the form
// submits. Hovering also reveals on User Settings, so these tests use only the
// keyboard: a mouse click also hovers, so a click test could pass on the hover alone.

const { test, expect } = require('@playwright/test');
const { login } = require('./auth-helper.js');

// Login and join need an anonymous visitor. User Settings logs in itself.
test.use({ storageState: { cookies: [], origins: [] } });

async function expectHidden(page, control, fieldIds) {
    for (const id of fieldIds) {
        await expect(page.locator(`#${id}`)).toHaveAttribute('type', 'password');
    }
    await expect(control).toHaveAttribute('aria-pressed', 'false');
}

async function expectShown(page, control, fieldIds) {
    for (const id of fieldIds) {
        await expect(page.locator(`#${id}`)).toHaveAttribute('type', 'text');
    }
    await expect(control).toHaveAttribute('aria-pressed', 'true');
}

/** Enter shows the fields, Space hides them again. */
async function expectKeyboardToggle(page, control, fieldIds) {
    // A tabindex of -1 would take the button out of the keyboard order.
    await expect(control).toHaveJSProperty('tabIndex', 0);
    await expectHidden(page, control, fieldIds);

    await control.press('Enter');
    await expectShown(page, control, fieldIds);

    await control.press('Space');
    await expectHidden(page, control, fieldIds);
}

/**
 * Submit the form that holds #fieldId and return the input types as they are
 * after the page's own submit handlers. The POST is cancelled, so no data is
 * sent or written.
 */
async function typesAtSubmit(page, fieldId, fieldIds) {
    return page.evaluate(({ formField, ids }) => {
        const form = document.getElementById(formField).form;
        let types = null;
        // Added last, so it runs after the handlers that the page added.
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            types = ids.map((id) => document.getElementById(id).type);
        });
        // Empty required fields must not stop the submit event.
        form.noValidate = true;
        form.requestSubmit();
        return types;
    }, { formField: fieldId, ids: fieldIds });
}

async function expectResetOnSubmit(page, control, fieldIds) {
    await control.press('Enter');
    await expectShown(page, control, fieldIds);

    expect(await typesAtSubmit(page, fieldIds[0], fieldIds)).toEqual(fieldIds.map(() => 'password'));
    await expectHidden(page, control, fieldIds);
}

test.describe('Login page password toggle', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('usersc/login.php', { waitUntil: 'load' });
        await expect(page.locator('#togglePassword')).toBeVisible();
    });

    test('toggles with the keyboard and reports aria-pressed', async ({ page }) => {
        await expectKeyboardToggle(page, page.locator('#togglePassword'), ['password']);
    });

    test('hides the password again when the form submits', async ({ page }) => {
        await expectResetOnSubmit(page, page.locator('#togglePassword'), ['password']);
    });
});

test.describe('Join page password toggles', () => {
    test.beforeEach(async ({ page }) => {
        await page.goto('usersc/join.php', { waitUntil: 'load' });
    });

    for (const id of ['password', 'confirm']) {
        const selector = `.password-toggle[data-target="${id}"]`;

        test(`#${id} toggles with the keyboard and reports aria-pressed`, async ({ page }) => {
            await expectKeyboardToggle(page, page.locator(selector), [id]);
        });

        test(`#${id} is hidden again when the form submits`, async ({ page }) => {
            await expectResetOnSubmit(page, page.locator(selector), [id]);
        });
    }

    for (const id of ['password', 'confirm']) {
        test(`Tab goes from #${id} to its toggle`, async ({ page }) => {
            await page.locator(`#${id}`).focus();
            await page.keyboard.press('Tab');
            await expect(page.locator(`.password-toggle[data-target="${id}"]`)).toBeFocused();
        });
    }
});

test.describe('User Settings password controls', () => {
    test.skip(
        !(process.env.E2E_DEV_ADMIN_USERNAME && process.env.E2E_DEV_ADMIN_PASSWORD),
        'Set E2E_DEV_ADMIN_USERNAME and E2E_DEV_ADMIN_PASSWORD in .env.local to run the User Settings tests'
    );

    test.beforeEach(async ({ page }) => {
        await login(page);
        await page.goto('usersc/user_settings.php', { waitUntil: 'load' });
        await expect(page.locator('#addon1')).toBeVisible();
    });

    // #addon1 and #addon3 each control both new-password fields.
    for (const controlId of ['addon1', 'addon3']) {
        test(`#${controlId} toggles both new-password fields and leaves #old hidden`, async ({ page }) => {
            const control = page.locator(`#${controlId}`);
            await expectKeyboardToggle(page, control, ['password', 'confirm']);

            await control.press('Enter');
            await expectShown(page, control, ['password', 'confirm']);
            await expectHidden(page, page.locator('#addon6'), ['old']);
        });
    }

    test('the #old control toggles the old password alone', async ({ page }) => {
        const control = page.locator('#addon6');
        await expectKeyboardToggle(page, control, ['old']);

        await control.press('Enter');
        await expectShown(page, control, ['old']);
        await expectHidden(page, page.locator('#addon1'), ['password', 'confirm']);
    });

    test('hides the new passwords again when the form submits', async ({ page }) => {
        await expectResetOnSubmit(page, page.locator('#addon1'), ['password', 'confirm']);
    });

    test('hides the old password again when the form submits', async ({ page }) => {
        await expectResetOnSubmit(page, page.locator('#addon6'), ['old']);
    });
});
