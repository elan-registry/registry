'use strict';

/**
 * Unit tests for carousel(), load_picture() and the photo error fallback in
 * app/assets/js/imagedisplay.js (issue #1817). Pages load the committed
 * imagedisplay.min.js, so each case runs against both files.
 *
 * The file is a browser script, so the test runs it in a vm context. The
 * stub for document.addEventListener captures the fallback listener.
 *
 * Run with: node --test tests/playwright-imagedisplay.test.js
 */

const { test, describe } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ASSET_DIR = path.join(__dirname, '..', 'app', 'assets', 'js');
const PLACEHOLDER = '/app/assets/img/elan-placeholder.svg';

/**
 * Run one imagedisplay file in a stub context.
 *
 * @param {string} fileName File name in app/assets/js/
 * @returns {{context: object, listeners: Array}}
 */
function load(fileName) {
    const source = fs.readFileSync(path.join(ASSET_DIR, fileName), 'utf8');
    const listeners = [];
    const context = vm.createContext({
        img_root: '/userimages/',
        ELAN_CONFIG: { THUMBNAIL_SIZE: 100, RESPONSIVE_SIZE: 300 },
        document: { addEventListener: (type, fn, capture) => listeners.push({ type, fn, capture }) },
    });
    context.window = context;
    vm.runInContext(source, context);
    assert.equal(typeof context.carousel, 'function', `${fileName} must define carousel()`);
    return { context, listeners };
}

/** A minimal img element for the fallback listener. */
function fakeImg(attrs) {
    const a = { ...attrs };
    return {
        tagName: 'IMG',
        style: {},
        attrs: a,
        hasAttribute: (n) => n in a,
        setAttribute: (n, v) => { a[n] = String(v); },
        removeAttribute: (n) => { delete a[n]; },
    };
}

for (const fileName of ['imagedisplay.js', 'imagedisplay.min.js']) {
    describe(`imagedisplay (${fileName})`, () => {
        const { context, listeners } = load(fileName);
        const carousel = (row, id) => context.carousel(row, id);

        test('single present image keeps its real URL', () => {
            const html = carousel({ id: 5, image: JSON.stringify(['a.jpg']), missing_images: [] });
            assert.match(html, /src="\/userimages\/5\/a-resized-100\.jpg"/);
            assert.match(html, /data-car-photo/);
            assert.doesNotMatch(html, /elan-placeholder/);
        });

        test('single missing image shows the placeholder without srcset', () => {
            const html = carousel({ id: 5, image: 'a.jpg', missing_images: ['a.jpg'] });
            assert.ok(html.includes(`src="${PLACEHOLDER}"`), html);
            assert.doesNotMatch(html, /srcset|sizes=/);
            assert.doesNotMatch(html, /a-resized/);
            assert.match(html, /alt="Photo no longer available"/);
            assert.match(html, /data-car-photo/);
        });

        test('multi-image mix: only the missing one loses srcset (CSV image)', () => {
            const html = carousel({ id: 7, image: 'a.jpg,b.jpg', missing_images: ['b.jpg'] });
            assert.equal((html.match(/<img /g) || []).length, 2);
            assert.equal((html.match(/srcset=/g) || []).length, 1);
            assert.match(html, /a-resized-300\.jpg 300w/);
            assert.doesNotMatch(html, /b-resized/);
            assert.equal((html.match(/elan-placeholder/g) || []).length, 1);
            assert.equal((html.match(/data-car-photo/g) || []).length, 2);
        });

        test('multi-image JSON image with car id argument', () => {
            const html = carousel({ car_id: 9, image: '["a.jpg","b.jpg"]', missing_images: ['a.jpg'] }, 9);
            assert.match(html, /\/userimages\/9\/b-resized-100\.jpg/);
            assert.doesNotMatch(html, /a-resized/);
        });

        test('absent or non-array missing_images renders normally', () => {
            for (const missing of [undefined, null, 'a.jpg']) {
                const html = carousel({ id: 5, image: 'a.jpg,b.jpg', missing_images: missing });
                assert.doesNotMatch(html, /elan-placeholder/);
                assert.equal((html.match(/srcset=/g) || []).length, 2);
            }
        });

        test('load_picture() without the missing flag still works', () => {
            const html = context.load_picture('a.jpg', true, true);
            assert.match(html, /a-resized-100\.jpg/);
        });

        describe('error fallback listener', () => {
            test('is registered once, as a capture-phase error listener', () => {
                assert.equal(listeners.length, 1);
                assert.equal(listeners[0].type, 'error');
                assert.equal(listeners[0].capture, true);
            });

            test('swaps src once and clears srcset and sizes', () => {
                const img = fakeImg({ 'data-car-photo': '', src: '/x.jpg', srcset: 'a 1w', sizes: '5vw' });
                listeners[0].fn({ target: img });
                assert.equal(img.attrs.src, PLACEHOLDER);
                assert.ok(!('srcset' in img.attrs) && !('sizes' in img.attrs));
                assert.ok('data-fallback' in img.attrs);
            });

            test('does not loop when the placeholder also fails', () => {
                const img = fakeImg({ 'data-car-photo': '', src: '/x.jpg' });
                listeners[0].fn({ target: img });
                img.attrs.src = 'changed-after-first-swap';
                listeners[0].fn({ target: img });
                assert.equal(img.attrs.src, 'changed-after-first-swap');
            });

            test('ignores img without data-car-photo', () => {
                const img = fakeImg({ src: '/logo.png' });
                listeners[0].fn({ target: img });
                assert.equal(img.attrs.src, '/logo.png');
                assert.ok(!('data-fallback' in img.attrs));
            });
        });
    });
}
