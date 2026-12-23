/**
 * Browser half of the Contributor stored-XSS regression (Patchstack,
 * WpTravelly <= 2.3.21). The PHP half is tests/editor-content-dependency-xss.php.
 *
 * On the tour and hotel edit screens assets/helper/js/mage-options-framework.js
 * started the field-dependency script on every .dependency-field, including
 * one saved in a FAQ answer or itinerary day, and
 * assets/admin/form-field-dependency.js passed each data-depends key to
 * jQuery, which builds elements from a string holding HTML. Before the fix:
 *   D1 a tour FAQ answer's dependency-field ran an <img onerror> on load (reported);
 *   D2 the same in an itinerary day, D3 in a hotel FAQ answer;
 *   D4 the same key outside saved text ran it too (the script itself);
 *   D5 a "like" value ran it.
 * Each payload bumps window.vhxss, so the test fails if any runs, and it checks
 * that a real dependency rule still works.
 *
 * Run with Playwright available (Chromium installed):
 *   node tests/editor-content-dependency-xss.cjs
 * Optional: TTBM_ROOT=<dir> tests another copy of the plugin's admin scripts,
 * TTBM_CHROME=<path> uses that Chrome binary.
 */
'use strict';
const path = require('node:path');
const { chromium } = require('playwright');

const root = process.env.TTBM_ROOT || path.resolve(__dirname, '..');
const wpIncludes = path.resolve(__dirname, '../../../../wp-includes/js/jquery');
const launchOptions = process.env.TTBM_CHROME ? { executablePath: process.env.TTBM_CHROME } : {};

const marker = 'window.vhxss=(window.vhxss||0)+1';
// The reporter's answer as 2.3.21 printed it inside the saved-text containers.
const dep = (type) => `<p class="dependency-field" data-depends="[{&quot;&lt;img src=x onerror=${marker}&gt;&quot;: {&quot;type&quot;: &quot;${type}&quot;, &quot;value&quot;: &quot;1&quot;}}]">VH faq text</p>`;
const tourFaq = `<div class="ttbm-faq-item"><div class="faq-content" data-collapse="#faq-content-0">${dep('equal')}</div></div>`;
const dayWise = `<div class="ttbm-daywise-item"><div class="daywise-content mB" data-collapse="#daywise-content-0">${dep('empty')}</div></div>`;
const hotelFaq = `<div class="ttbm-hotel-faq-item"><div class="faq-content mB" data-collapse="#faq-content-1">${dep('notempty')}</div></div>`;
// D4 / D5: the same payloads anywhere else on the page; D6 broken JSON.
const loose = `<div class="dependency-field" id="d4" data-depends='[{" &lt;img src=x onerror=${marker}&gt;":{"type":"empty"}}]'>d4</div>
<div class="dependency-field" id="d5" data-depends='[{"#dep_src":{"type":"equal","like":"&lt;img src=x onerror=${marker}&gt;","value":"x"}}]'>d5</div>
<div class="dependency-field" id="d6" data-depends='not json'>d6</div>`;
// L1: a real rule — shown while #dep_src is empty, hidden once it has a value.
const legit = `<input type="text" id="dep_src" value=""><div class="dependency-field" id="l1" data-depends='[{"#dep_src":{"type":"empty"}}]'>legit</div>`;

(async () => {
	const browser = await chromium.launch(launchOptions);
	const page = await browser.newPage();
	const errors = [];
	page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 160)));
	await page.setContent(`<!doctype html><html><head><meta charset="utf-8"><title>ttbm admin XSS</title></head><body>
${legit}${tourFaq}${dayWise}${hotelFaq}${loose}
</body></html>`);
	await page.addScriptTag({ path: path.join(wpIncludes, 'jquery.min.js') });
	// mage-options-framework.js also starts sortable and the colour picker.
	await page.addScriptTag({ content: 'jQuery.fn.sortable = function () { return this; }; jQuery.fn.wpColorPicker = function () { return this; };' });
	await page.addScriptTag({ path: path.join(root, 'assets/admin/form-field-dependency.js') });
	await page.addScriptTag({ path: path.join(root, 'assets/helper/js/mage-options-framework.js') });
	await page.waitForTimeout(500); // ready handlers + broken-image onerror
	const afterLoad = await page.evaluate(() => window.vhxss || 0);
	const l1Empty = await page.isVisible('#l1');
	await page.fill('#dep_src', 'filled');
	await page.keyboard.press('End');
	await page.waitForTimeout(300);
	const l1Filled = await page.isVisible('#l1');
	const total = await page.evaluate(() => window.vhxss || 0);
	const imgs = await page.evaluate(() => document.querySelectorAll('img').length);
	const textShown = await page.evaluate(() => document.querySelectorAll('.faq-content p, .daywise-content p').length);

	const results = [
		['D1-D5 no payload ran on load (tour FAQ, itinerary, hotel FAQ, loose key, like value)', afterLoad === 0, `vhxss=${afterLoad}`],
		['No payload ran after a field changed', total === 0, `vhxss=${total}`],
		['L1 real dependency rule: shown while source is empty', l1Empty === true, String(l1Empty)],
		['L1 real dependency rule: hidden once source has a value', l1Filled === false, String(l1Filled)],
		['Saved FAQ and itinerary text is left in place', textShown === 3, `${textShown} paragraphs`],
		['No attacker <img> element created', imgs === 0, `${imgs} img`],
		['No script error on the page', errors.length === 0, errors.join(' | ') || 'none'],
	];
	let failed = 0;
	for (const [name, ok, detail] of results) {
		if (!ok) failed++;
		console.log(`${ok ? 'PASS' : 'FAIL'}: ${name}${ok ? '' : ` — ${detail}`}`);
	}
	console.log(`${results.length - failed} passed, ${failed} failed`);
	await browser.close();
	process.exit(failed ? 1 : 0);
})().catch((e) => {
	console.error(e);
	process.exit(1);
});
