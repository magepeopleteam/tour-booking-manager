/**
 * Regression test for stored DOM XSS through data-* attributes read by the
 * front-end scripts (Patchstack, AndrewN, WpTravelly <= 2.3.19).
 *
 * A Contributor's post may contain any registered [ttbm-...] shortcode, which
 * loads assets/mp_style/ttbm_plugin_global.js, plus markup that wp_kses_post
 * keeps (class and data-* on div/span/textarea). Before the fix:
 *   S1 ttbm_content_text_change() wrote data-open-text / data-close-text with
 *      .html(); the .ttbmTabsNext ready handler calls it on page load (0 clicks).
 *   S2 the same ready handler fills a textarea from data-value and fires
 *      "change"; the [data-input-text] handler copied the value into
 *      [data-input-change] with .html() (0 clicks).
 *   S3 collapse_close_inside() passed data-collapse-close-inside to $(), which
 *      builds elements from an HTML string (1 click).
 *   S4/S5 both [data-href] click handlers sent the value to window.location,
 *      so a javascript: URL ran (1 click).
 *   Read-more: the toggle re-parsed its spans with .html() (hardening).
 *   OSM map: Leaflet bindPopup() rendered data-location as HTML (hardening).
 *
 * Every innerHTML write is spied on, so any attacker string that reaches an
 * HTML parser fails the test whether or not a browser would run it.
 *
 * Run (jsdom on NODE_PATH; jQuery is WordPress' own copy):
 *   npm install --prefix /tmp/ttbm-xss-check jsdom
 *   NODE_PATH=/tmp/ttbm-xss-check/node_modules node tests/front-end-data-attribute-xss.cjs
 * Optional: TTBM_GLOBAL_JS=<file> to test another copy of ttbm_plugin_global.js,
 * TTBM_JQUERY=<file> when the plugin is not inside a WordPress install.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { JSDOM, VirtualConsole } = require('jsdom');

const root = path.join(__dirname, '..');
const globalJs = process.env.TTBM_GLOBAL_JS || path.join(root, 'assets/mp_style/ttbm_plugin_global.js');
const scriptJs = path.join(root, 'assets/frontend/ttbm_script.js');
const jqueryJs = process.env.TTBM_JQUERY || path.join(root, '../../../wp-includes/js/jquery/jquery.min.js');

const MARK = 'TTBMXSS';
const payload = (flag) => `<img src=x onerror="window.${flag}=1;/*${MARK}*/">`;
const attr = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

let passed = 0;
const failures = [];
function check(cond, msg) {
	if (cond) {
		passed++;
	} else {
		failures.push(msg);
	}
}

const body = `
<div class="ttbm_style" id="content">
  <div id="s1"><div class="ttbmTabsNext"><div class="tabListsNext">
    <div data-tabs-target-next="tb2" data-open-text="${attr(payload('__s1'))}" data-close-text="${attr(payload('__s1c'))}"><span data-text>Tab A</span></div>
    <div data-tabs-target-next="tb1"><span data-text>Tab B</span></div>
  </div><div class="tabsContentNext"><div data-tabs-next="tb1">one</div><div data-tabs-next="tb2">two</div></div></div></div>
  <div id="s2"><div class="ttbmTabsNext"><div class="tabListsNext">
    <div data-tabs-target-next="tc2"><span data-text>Tab A</span><textarea data-value="${attr(payload('__s2'))}" data-input-text="k2"></textarea></div>
    <div data-tabs-target-next="tc1"><span data-text>Tab B</span></div>
  </div><div class="tabsContentNext"><div data-tabs-next="tc1">one</div><div data-tabs-next="tc2">two</div></div></div>
  <span id="s2mirror" data-input-change="k2"></span></div>
  <div id="s3btn" data-collapse-target="c3" data-collapse-close-inside="${attr(payload('__s3'))}">open</div><div data-collapse="c3">c3</div>
  <div id="s3ok" data-collapse-target="c4" data-collapse-close-inside="#s3scope">open</div>
  <div id="s3scope"><div data-collapse="c5" class="mActive">c5</div></div><div data-collapse="c4">c4</div>
  <div id="s4btn" data-href="javascript:window.__s4=1;void 0">go</div>
  <div id="l1"><div class="ttbm_load_more_text_area">
    <span data-read-close>Short <strong id="l1short">intro</strong> ....</span>
    <span data-read-open class="dNone">Full <strong id="l1full">description</strong> &amp; <em>details</em></span>
    <div data-read data-open-text="Load More" data-close-text="Less More"><span data-text>Load More</span></div>
  </div></div>
  <div id="amp" data-text-change data-open-text="Mehr &amp; laden" data-close-text="Weniger"><span data-text>Mehr &amp; laden</span></div>
  <input id="l2in" data-input-text="tn"> <span id="l2mirror" data-input-change="tn">Adult</span>
</div>
<div id="s5btn" class="bg_image_area" data-href="javascript:window.__s5=1;void 0">go</div>`;

const navigations = [];
const virtualConsole = new VirtualConsole();
virtualConsole.on('jsdomError', (e) => {
	const m = String(e && e.message);
	if (/navigation/i.test(m)) {
		navigations.push(m);
	}
});
const dom = new JSDOM(`<!doctype html><html><head></head><body>${body}</body></html>`, {
	url: 'https://shop.example.test/sample-post/?p=23&preview=true',
	runScripts: 'dangerously',
	pretendToBeVisual: true,
	virtualConsole,
});
const { window } = dom;
const { document } = window;

// Spy: any innerHTML write that carries the attacker marker.
const sinkHits = [];
const desc = Object.getOwnPropertyDescriptor(window.Element.prototype, 'innerHTML');
Object.defineProperty(window.Element.prototype, 'innerHTML', {
	configurable: true,
	get: desc.get,
	set(v) {
		if (String(v).includes(MARK)) {
			sinkHits.push(String(v).slice(0, 80));
		}
		return desc.set.call(this, v);
	},
});

window.ttbm_date_format = 'D d M , yy';
window.ttbm_date_format_without_year = 'D d M';
window.scrollTo = () => {};
for (const file of [jqueryJs, globalJs]) {
	const s = document.createElement('script');
	s.textContent = fs.readFileSync(file, 'utf8');
	document.head.appendChild(s);
}
const $ = window.jQuery;

(async () => {
	document.dispatchEvent(new window.Event('DOMContentLoaded'));
	await new Promise((r) => setTimeout(r, 400));

	// S1 / S2: 0-click sinks on page load.
	const s1 = document.querySelector('#s1 [data-tabs-target-next="tb2"] [data-text]');
	check(s1.textContent === payload('__s1'), 'S1: data-open-text is written as text');
	check(s1.querySelector('img') === null, 'S1: no <img> element from data-open-text');
	const s2 = document.getElementById('s2mirror');
	check(s2.textContent === payload('__s2'), 'S2: data-value mirror is written as text');
	check(s2.querySelector('img') === null, 'S2: no <img> element in [data-input-change]');
	check(sinkHits.length === 0, `0-click: no attribute reached innerHTML (${sinkHits.join(' | ')})`);

	// S1 close branch: second toggle writes data-close-text as text too.
	$('#s1 [data-tabs-target-next="tb2"]').each(function () { window.ttbm_content_text_change($(this)); });
	check(s1.textContent === payload('__s1c'), 'S1: data-close-text is written as text');

	// S3: selector attribute never parsed as HTML; a real selector still works.
	$('#s3btn').trigger('click');
	check(sinkHits.length === 0, 'S3: data-collapse-close-inside is not parsed as HTML');
	$('#s3ok').trigger('click');
	await new Promise((r) => setTimeout(r, 400));
	check(!$('#s3scope [data-collapse="c5"]').hasClass('mActive'), 'S3: a selector in data-collapse-close-inside still closes its panels');

	// S4 / S5: javascript: hrefs are refused by both click handlers.
	navigations.length = 0;
	$('#s4btn').trigger('click');
	$('#s5btn').trigger('click');
	await new Promise((r) => setTimeout(r, 50));
	check(!window.__s4 && !window.__s5, 'S4/S5: javascript: data-href did not run');
	check(navigations.length === 0, `S4/S5: no navigation attempted (${navigations.join(' | ')})`);

	const safe = window.ttbm_safe_href;
	check(typeof safe === 'function', 'ttbm_safe_href() exists');
	if (typeof safe === 'function') {
		const cases = [
			['https://shop.example.test/tour/rome/', 'https://shop.example.test/tour/rome/'],
			['http://shop.example.test/tour/?a=1&b=2', 'http://shop.example.test/tour/?a=1&b=2'],
			['/tour/rome/', 'https://shop.example.test/tour/rome/'],
			['tour/rome/', 'https://shop.example.test/sample-post/tour/rome/'],
			['#tickets', 'https://shop.example.test/sample-post/?p=23&preview=true#tickets'],
			['javascript:alert(1)', ''],
			['JaVaScRiPt:alert(1)', ''],
			['  javascript:alert(1)', ''],
			['java\tscript:alert(1)', ''],
			['java\nscript:alert(1)', ''],
			['\u0001javascript:alert(1)', ''],
			['data:text/html,<script>alert(1)</script>', ''],
			['vbscript:msgbox(1)', ''],
			['', ''],
			[undefined, ''],
			[null, ''],
		];
		for (const [input, want] of cases) {
			check(safe(input) === want, `ttbm_safe_href(${JSON.stringify(input)}) === ${JSON.stringify(want)} (got ${JSON.stringify(safe(input))})`);
		}
	}

	// Read-more: same nodes move, nothing is re-parsed, label toggles.
	const shortEl = document.getElementById('l1short');
	const fullEl = document.getElementById('l1full');
	$('#l1 [data-read]').trigger('click');
	const close = document.querySelector('#l1 [data-read-close]');
	const open = document.querySelector('#l1 [data-read-open]');
	check(close.contains(fullEl) && open.contains(shortEl), 'Load More: full text node moved into the visible span');
	check(close.querySelector('em') !== null && close.textContent.includes('description & details'), 'Load More: formatted description kept');
	check(document.querySelector('#l1 [data-text]').textContent === 'Less More', 'Load More: label switches to close text');
	$('#l1 [data-read]').trigger('click');
	check(close.contains(shortEl) && open.contains(fullEl), 'Load More: second click restores the short text');
	check(document.querySelector('#l1 [data-text]').textContent === 'Load More', 'Load More: label switches back');

	// Labels with an entity now compare correctly (the old .html() compare saw "&amp;").
	$('#amp').trigger('click');
	check(document.querySelector('#amp [data-text]').textContent === 'Weniger', 'Label with "&": first click shows the close text');
	$('#amp').trigger('click');
	check(document.querySelector('#amp [data-text]').textContent === 'Mehr & laden', 'Label with "&": second click shows the open text');

	// Ticket name mirror (admin ticket type rows) shows the typed text literally.
	$('#l2in').val('Adult & <b>VIP</b>').trigger('keyup');
	const mirror = document.getElementById('l2mirror');
	check(mirror.textContent === 'Adult & <b>VIP</b>' && mirror.querySelector('b') === null, 'Ticket name mirror shows typed text, not markup');
	$('#l2in').val('Child').trigger('change');
	check(mirror.textContent === 'Child', 'Ticket name mirror follows change events');

	// OSM popup: Leaflet receives an element whose text is the label.
	const src = fs.readFileSync(scriptJs, 'utf8');
	const start = src.indexOf('function initOSMMap(');
	let depth = 0;
	let end = -1;
	for (let i = src.indexOf('{', start); i < src.length; i++) {
		if (src[i] === '{') depth++;
		if (src[i] === '}' && --depth === 0) { end = i + 1; break; }
	}
	check(start > -1 && end > start, 'initOSMMap() found in ttbm_script.js');
	const osmDom = new JSDOM(`<div id="osmap_canvas" data-lati="41.9" data-longdi="12.5" data-location="${attr(payload('__osm'))}"></div>`);
	let popupArg;
	const chain = { addTo() { return chain; }, bindPopup(c) { popupArg = c; return chain; } };
	const ctx = {
		document: osmDom.window.document,
		ttbmT: (k, d) => d,
		L: { map: () => ({ setView() { return this; } }), tileLayer: () => chain, marker: () => chain },
	};
	vm.runInNewContext(src.slice(start, end) + '\ninitOSMMap();', ctx);
	check(popupArg && typeof popupArg === 'object' && popupArg.nodeType === 1, 'OSM: bindPopup() gets an element, not an HTML string');
	check(popupArg && popupArg.textContent === payload('__osm') && !popupArg.querySelector('img'), 'OSM: data-location is the popup text');

	// Static guards against the old sinks coming back.
	const g = fs.readFileSync(globalJs, 'utf8');
	for (const bad of ['.html(openText)', '.html(closeText)', '.html(open_text)', '.html(close_text)', '.html(input_value)', '$(parent_target_close)']) {
		check(!g.includes(bad), `ttbm_plugin_global.js no longer contains ${bad}`);
	}
	check(!/bindPopup\(\s*location\s*\)/.test(src), 'ttbm_script.js no longer passes data-location to bindPopup()');

	console.log(`${passed} passed, ${failures.length} failed`);
	if (failures.length) {
		failures.forEach((f) => console.log('  FAIL ' + f));
		process.exit(1);
	}
	window.close();
})().catch((e) => {
	console.error(e);
	process.exit(1);
});
