/**
 * Regression test for Select2 options taken from post content (WpTravelly <= 2.3.20).
 *
 * Select2 lets an element's data-* attributes override the options passed in code,
 * and it hands dropdownParent to jQuery(), which builds elements from an HTML string.
 * wp_kses_post() keeps class and data-* on a <span>, so the front-end scripts must
 * only start Select2 on the plugin's own <select> elements and must drop those
 * attributes first. Also covers two places that wrote plain text as HTML: the
 * top-search option labels and the attendee form title.
 *
 * Runs the real jQuery, Select2 and plugin scripts in jsdom. Every HTML parse that
 * carries the marker is recorded, whether or not a browser would run it.
 *
 *   npm install --prefix /tmp/ttbm-xss-check jsdom
 *   NODE_PATH=/tmp/ttbm-xss-check/node_modules node tests/front-end-select2-options.cjs
 * Optional: TTBM_ROOT=<plugin dir> to test another copy, TTBM_JQUERY=<file> when the
 * plugin is not inside a WordPress install.
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const root = process.env.TTBM_ROOT || path.join(__dirname, '..');
const jqueryJs = process.env.TTBM_JQUERY || path.join(__dirname, '../../../../wp-includes/js/jquery/jquery.min.js');
const read = (file) => fs.readFileSync(path.isAbsolute(file) ? file : path.join(root, file), 'utf8');

const MARK = 'TTBMXSS';
const payload = (id) => `<img src=x data-m="${MARK}-${id}" onerror="window.__${id}=1">`;
const attr = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

let passed = 0;
const failures = [];
function check(ok, message) {
	if (ok) {
		passed++;
	} else {
		failures.push(message);
	}
}

async function open(body, bodyClass) {
	const dom = new JSDOM(`<!doctype html><html><head></head><body class="${bodyClass || ''}">${body}</body></html>`, {
		url: 'https://shop.example.test/',
		runScripts: 'dangerously',
		pretendToBeVisual: true,
	});
	const { window } = dom;
	const hits = [];
	const record = (value) => {
		const m = String(value).match(new RegExp(`<img[^>]*${MARK}-(\\w+)`));
		if (m) {
			hits.push(m[1]);
		}
	};
	const desc = Object.getOwnPropertyDescriptor(window.Element.prototype, 'innerHTML');
	Object.defineProperty(window.Element.prototype, 'innerHTML', {
		configurable: true,
		get: desc.get,
		set(value) {
			record(value);
			return desc.set.call(this, value);
		},
	});
	window.ttbm_date_format = 'D d M , yy';
	window.ttbm_date_format_without_year = 'D d M';
	Object.assign(window, { ttbm_num_of_decimal: 2, ttbm_currency_symbol: '$', ttbm_currency_position: 'left', ttbm_currency_decimal: '.', ttbm_currency_thousands_separator: ',' });
	window.scrollTo = () => {};
	const errors = [];
	window.addEventListener('error', (e) => errors.push(e.message));
	const run = (code) => {
		const s = window.document.createElement('script');
		s.textContent = code;
		window.document.head.appendChild(s);
	};
	run(read(jqueryJs));
	run('jQuery.fn.datepicker = function () { return this; };');
	run(read('assets/select_2/select2.min.js'));
	run(read('assets/mp_style/ttbm_plugin_global.js'));
	run(read('assets/frontend/ttbm_price_calculation.js'));
	run(read('assets/frontend/filter_pagination.js'));
	await wait(450);
	return { window, $: window.jQuery, document: window.document, hits, errors };
}

const options = '<option value="">Please select</option><option value="1">One</option><option value="2">Two</option>';

(async () => {
	// 1. Post content: carriers that survive wp_kses_post().
	let p = await open(`
		<span id="a" class="ttbm_select2" data-dropdown-parent="${attr(payload('a'))}">x</span>
		<div class="ttbm_style"><span id="b" class="ttbm_select2" data-dropdown-parent="${attr(payload('b'))}">x</span>
			<textarea id="c" class="ttbm_select2" data-dropdown-parent="${attr(payload('c'))}"></textarea></div>
		<div class="ttbm-top-search-modern"><span id="d" class="ttbm-top-search-select" data-dropdown-parent="${attr(payload('d'))}">x</span></div>
		<div class="ttbm_style"><select id="own" class="ttbm_select2" data-placeholder="Pick one">${options}</select></div>`);
	for (const id of ['a', 'b', 'c', 'd']) {
		check(!p.hits.includes(id), `#${id}: data-dropdown-parent in post content was parsed as HTML on page load`);
		check(!p.document.getElementById(id).classList.contains('select2-hidden-accessible'), `#${id}: Select2 started on an element that is not a <select>`);
	}
	check(p.document.getElementById('own').classList.contains('select2-hidden-accessible'), 'the plugin\'s own <select> is still enhanced');
	check(p.document.querySelector('#own + .select2-container .select2-selection__placeholder')?.textContent === 'Pick one', 'data-placeholder still reaches Select2');

	// 2. A <select> that kses was extended to allow, or that a page builder printed.
	p = await open(`
		<div class="ttbm_style"><select id="e" class="ttbm_select2" data-dropdown-parent="${attr(payload('e'))}" data-ajax--url="https://evil.example.test/" data-keep="yes">${options}</select></div>
		<div class="ttbm-top-search-modern"><select id="f" name="location_filter" data-dropdown-parent="${attr(payload('f'))}" data-placeholder="${attr(payload('m'))}">${options}</select></div>
		<select id="g" class="ttbm_select2" data-dropdown-parent="${attr(payload('g'))}">${options}</select>`);
	for (const id of ['e', 'f', 'g']) {
		check(!p.hits.includes(id), `#${id}: data-dropdown-parent on a <select> was parsed as HTML`);
	}
	check(!p.hits.includes('m'), 'top search: data-placeholder was parsed as HTML');
	const e = p.document.getElementById('e');
	check(e.classList.contains('select2-hidden-accessible') && !e.hasAttribute('data-ajax--url'), 'remote data-ajax--* options are dropped, the select still works');
	check(e.getAttribute('data-keep') === 'yes', 'other data-* attributes are left alone');
	check(!p.document.getElementById('g').classList.contains('select2-hidden-accessible'), 'front end: a select outside the plugin\'s containers is left alone');

	// 3. wp-admin screens keep working outside .ttbm_style.
	p = await open(`<div class="wrap"><select id="h" class="ttbm_select2">${options}</select>
		<span id="i" class="ttbm_select2" data-dropdown-parent="${attr(payload('i'))}">x</span></div>`, 'wp-admin');
	check(p.document.getElementById('h').classList.contains('select2-hidden-accessible'), 'wp-admin: selects outside .ttbm_style are still enhanced');
	check(!p.hits.includes('i'), 'wp-admin: a content element is not enhanced either');

	// 4. Top search labels are text; layout and subtitles are unchanged.
	p = await open(`<div class="ttbm-top-search-modern"><div class="ttbm-top-search-field">
		<select id="loc" name="location_filter" class="ttbm-top-search-select">
			<option value="" data-subtitle="ANYWHERE">All Location</option>
			<option value="Rome &amp; Lazio" data-subtitle="Italy">Rome &amp; Lazio</option>
			<option value="bad" data-subtitle="${attr(payload('j'))}">${attr(payload('k'))}</option>
		</select></div></div>`);
	check(p.document.querySelector('#loc + .select2-container.ttbm-top-search-select2') !== null, 'top search: select is enhanced and keeps its class');
	p.$('#loc').select2('open');
	const rows = [...p.document.querySelectorAll('.select2-results__option')];
	check(rows.length === 3, `top search: three options listed (got ${rows.length})`);
	check(p.document.querySelector('body > .select2-container--open') !== null, 'top search: the dropdown still opens in <body>');
	check(rows[1]?.querySelector('.ttbm-search-opt > .ttbm-search-opt__title')?.textContent === 'Rome & Lazio', 'top search: title text');
	check(rows[1]?.querySelector('.ttbm-search-opt > .ttbm-search-opt__subtitle')?.textContent === 'Italy', 'top search: subtitle text');
	check(!p.hits.includes('j') && !p.hits.includes('k'), 'top search: a location name or subtitle was parsed as HTML');
	check(rows[2]?.textContent.includes('<img src=x'), 'top search: markup in a name is shown literally');
	p.$('#loc').val('bad').trigger('change');
	check(!p.hits.includes('k'), 'top search: the selected label was parsed as HTML');
	check(p.document.querySelector('#loc + .select2-container .ttbm-search-opt--compact') !== null, 'top search: compact class kept on the selected label');

	// 5. Attendee form title.
	const title = (name) => `<div class="ttbm_registration_area"><table><tbody>
		<tr class="ttbm_ticket_row" id="row"><td>t</td></tr>
		<tr class="ttbm_hidden_inputs"><td><input type="hidden" name="ticket_name[]" value="${attr(name)}"></td></tr>
		<tr><td colspan="3" class="ttbm_attendee_form_td"></td></tr></tbody></table>
		<div data-form-type><div class="ttbm_attendee_form_item"><span class="form_title_text"></span><span class="ttbm_attendee_title"></span></div></div></div>`;
	for (const [name, label] of [[payload('l'), 'markup'], ['Adult & Child', 'ampersand']]) {
		p = await open(title(name));
		// Only the title write is under test: hand the function a fixed target row.
		p.window.eval('ttbm_get_attendee_form_row = function () { return jQuery("#row").nextAll().last(); }; ttbm_get_attendee_append_target = function (t) { return t.find("td").first(); };');
		p.window.ttbm_multi_attendee_form(p.$('#row'), 1);
		await wait(400);
		const got = p.document.querySelector('.ttbm_attendee_form_td .form_title_text');
		check(got && got.textContent === name, `attendee title (${label}): shown as text (got ${got && JSON.stringify(got.textContent)})`);
		check(!p.hits.includes('l'), `attendee title (${label}): ticket name was parsed as HTML`);
	}

	// 6. No script starts Select2 on a bare class selector again.
	for (const file of ['assets/mp_style/ttbm_plugin_global.js', 'assets/frontend/filter_pagination.js', 'assets/admin/ttbm_admin_script.js', 'assets/admin/ttbm_admin_settings.js']) {
		check(!/find\('\.(add_)?ttbm_select2'\)/.test(read(file)), `${file}: Select2 is looked up by class only`);
	}

	console.log(`${passed} passed, ${failures.length} failed`);
	failures.forEach((f) => console.log('  FAIL ' + f));
	process.exit(failures.length ? 1 : 0);
})().catch((err) => {
	console.error(err);
	process.exit(1);
});
