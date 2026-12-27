'use strict';

/**
 * Unit tests for app/assets/js/account-location-picker.js (issue #2891): the
 * script that starts the LocationPicker on the account settings page and fills
 * it with the saved location. Pages load the committed .min.js, so each case
 * runs against both files.
 *
 * The file is a browser script, so the test runs it in a vm context. The
 * LocationPicker stub creates the picker fields in its constructor, as the real
 * one does, so a fill that runs before construction fails.
 *
 * Run with: node --test tests/playwright-account-location-picker.test.js
 */

const { test, describe } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ASSET_DIR = path.join(__dirname, '..', 'app', 'assets', 'js');
const PICKER_ID = 'location-picker-settings';
const TEXT = 'Portland, Oregon, United States';

const FULL = {
    csrfToken: 'token-123',
    urlRoot: '/registry/',
    city: 'Portland',
    state: 'Oregon',
    country: 'United States',
    lat: 45.5152,
    lon: -122.6784,
};

/** What the picker shows before the script fills anything. */
const EMPTY = {
    input: '',
    city: '',
    state: '',
    country: '',
    lat: '',
    lon: '',
    'selected-text': '',
    coords: '',
    selectedHidden: true,
};

/** The picker shows only the saved text, with nothing selected. */
const TEXT_ONLY = { ...EMPTY, input: TEXT };

/** A minimal element with the members that the script uses. */
function fakeElement(classes = []) {
    const set = new Set(classes);
    return {
        value: '',
        textContent: '',
        classList: {
            remove: (name) => set.delete(name),
            contains: (name) => set.has(name),
        },
    };
}

/**
 * Run one script file in a stub page and fire document ready.
 *
 * @param {string} fileName File name in app/assets/js/
 * @param {object|null} settings Page data, or null for a page with no container
 * @returns {{pickers: object[], shown: function(): object}}
 */
function run(fileName, settings) {
    const source = fs.readFileSync(path.join(ASSET_DIR, fileName), 'utf8');
    const elements = new Map();
    const pickers = [];
    const ready = [];

    if (settings !== null) {
        elements.set(PICKER_ID, {
            getAttribute: (name) => (name === 'data-picker' ? JSON.stringify(settings) : null),
        });
    }

    const document = { getElementById: (id) => elements.get(id) ?? null };
    const context = vm.createContext({
        document,
        $: (target) => {
            assert.equal(target, document);
            return { ready: (fn) => ready.push(fn) };
        },
        LocationPicker: function LocationPicker(options) {
            // Copy into this realm so that deepEqual can compare it.
            pickers.push({ ...options });
            for (const field of Object.keys(EMPTY).filter((key) => key !== 'selectedHidden')) {
                elements.set(`${options.containerId}-${field}`, fakeElement());
            }
            elements.set(`${options.containerId}-selected`, fakeElement(['d-none']));
        },
    });

    vm.runInContext(source, context);
    assert.equal(ready.length, 1, `${fileName} must register one ready handler`);
    ready[0]();

    const shown = () => {
        const get = (field) => elements.get(`${PICKER_ID}-${field}`);
        return {
            input: get('input').value,
            city: get('city').value,
            state: get('state').value,
            country: get('country').value,
            lat: get('lat').value,
            lon: get('lon').value,
            'selected-text': get('selected-text').textContent,
            coords: get('coords').textContent,
            selectedHidden: get('selected').classList.contains('d-none'),
        };
    };

    return { pickers, shown };
}

const FILL_CASES = [
    { name: 'no city fills nothing', data: { city: '' }, expected: EMPTY },
    { name: 'no country fills nothing', data: { country: '' }, expected: EMPTY },
    { name: 'no coordinates fills only the input text', data: { lat: null, lon: null }, expected: TEXT_ONLY },
    { name: 'no latitude fills only the input text', data: { lat: null }, expected: TEXT_ONLY },
    { name: 'no longitude fills only the input text', data: { lon: null }, expected: TEXT_ONLY },
    {
        name: 'no state leaves no empty part in the text',
        data: { state: '', lat: null, lon: null },
        expected: { ...EMPTY, input: 'Portland, United States' },
    },
    {
        // The page sends the coordinates as strings, so "0" is a value.
        name: 'string 0 coordinates fill the selection box',
        data: { lat: '0', lon: '0' },
        expected: {
            input: TEXT,
            city: 'Portland',
            state: 'Oregon',
            country: 'United States',
            lat: '0',
            lon: '0',
            'selected-text': TEXT,
            coords: '0, 0',
            selectedHidden: false,
        },
    },
    {
        name: 'full location fills the input, hidden fields and selection box',
        data: {},
        expected: {
            input: TEXT,
            city: 'Portland',
            state: 'Oregon',
            country: 'United States',
            lat: 45.5152,
            lon: -122.6784,
            'selected-text': TEXT,
            coords: '45.5152, -122.6784',
            selectedHidden: false,
        },
    },
];

for (const fileName of ['account-location-picker.js', 'account-location-picker.min.js']) {
    describe(`account location picker (${fileName})`, () => {
        test('builds one required GPS picker from the page data', () => {
            const { pickers } = run(fileName, FULL);

            assert.deepEqual(pickers, [{
                containerId: PICKER_ID,
                csrfToken: 'token-123',
                urlRoot: '/registry/',
                showGPS: true,
                required: true,
            }]);
        });

        for (const { name, data, expected } of FILL_CASES) {
            test(name, () => {
                const { pickers, shown } = run(fileName, { ...FULL, ...data });

                assert.equal(pickers.length, 1);
                assert.deepEqual(shown(), expected);
            });
        }

        test('page without the container does nothing', () => {
            let page;
            assert.doesNotThrow(() => { page = run(fileName, null); });

            assert.deepEqual(page.pickers, []);
        });
    });
}
