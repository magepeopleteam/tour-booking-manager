/**
 * Regression test: the shared ticket pool (PRO "Shared Quantity") must limit the
 * quantity steppers on the front end in both ticket layouts.
 *
 * With Shared Quantity on, every ticket type sells from one pool (say 200), so
 * picking 199 VIP must leave at most 1 Normal. The default theme renders the
 * tickets as table rows (.ttbm_ticket_row) and the Smart theme as cards
 * (.ttbm_smart_ticket_card); both carry data-shared-capacity-enabled /
 * data-shared-available-qty. Before the fix the stepper logic only looked for
 * .ttbm_ticket_row, so on the Smart theme each card kept its own max of 200 and
 * VIP 200 + Normal 50 could be picked (the cart then silently dropped tickets).
 *
 * Run (jsdom on NODE_PATH; jQuery is WordPress' own copy):
 *   npm install --prefix /tmp/ttbm-js-check jsdom
 *   NODE_PATH=/tmp/ttbm-js-check/node_modules node tests/front-end-shared-capacity.cjs
 * Optional: TTBM_PRICE_JS=<file> to test another copy of ttbm_price_calculation.js,
 * TTBM_JQUERY=<file> when the plugin is not inside a WordPress install.
 */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..');
const priceJs = process.env.TTBM_PRICE_JS || path.join(root, 'assets/frontend/ttbm_price_calculation.js');
const jqueryJs = process.env.TTBM_JQUERY || path.join(root, '../../../wp-includes/js/jquery/jquery.min.js');

let passed = 0;
const failures = [];
function check(cond, msg) {
	if (cond) {
		passed++;
	} else {
		failures.push(msg);
	}
}

const qtyInput = (index, price, max) => `
	<div class="groupContent qtyIncDec">
		<div class="decQty"></div>
		<label><input type="text" class="formControl inputIncDec" data-price="${price}" name="ticket_qty[${index}]" value="0" min="0" max="${max}"></label>
		<div class="incQty"></div>
	</div>`;

// Markup mirrors templates/ticket/regular_ticket.php and regular_ticket_smart.php.
const tableLayout = (id, shared, pool) => `
<div class="ttbm_registration_area" id="${id}">
	<table class="mp_tour_ticket_type"><tbody>
		<tr class="ttbm_ticket_row ttbm_stock_in_stock" data-ticket-name="VIP" data-shared-capacity-enabled="${shared}" data-shared-available-qty="${shared ? pool : ''}">
			<td class="ttbm-select-quantity">${qtyInput(0, 100, pool)}</td>
		</tr>
		<tr class="ttbm_ticket_row ttbm_stock_in_stock" data-ticket-name="Normal" data-shared-capacity-enabled="${shared}" data-shared-available-qty="${shared ? pool : ''}">
			<td class="ttbm-select-quantity">${qtyInput(1, 20, pool)}</td>
		</tr>
	</tbody></table>
	<input type="hidden" id="ttbm_total_price"><span class="tour_price"></span><span class="tour_qty"></span>
</div>`;
const smartLayout = (id, shared, pool) => `
<div class="ttbm_registration_area" id="${id}">
	<div class="ttbm_smart_ticket_list">
		<div class="ttbm_smart_ticket_card ttbm_stock_in_stock" data-ticket-name="VIP" data-shared-capacity-enabled="${shared}" data-shared-available-qty="${shared ? pool : ''}">
			<div class="ttbm_smart_ticket_card__main"><div class="ttbm_smart_ticket_card__qty">${qtyInput(0, 100, pool)}</div></div>
		</div>
		<div class="ttbm_smart_ticket_card ttbm_stock_in_stock" data-ticket-name="Normal" data-shared-capacity-enabled="${shared}" data-shared-available-qty="${shared ? pool : ''}">
			<div class="ttbm_smart_ticket_card__main"><div class="ttbm_smart_ticket_card__qty">${qtyInput(1, 20, pool)}</div></div>
		</div>
	</div>
	<input type="hidden" id="ttbm_total_price"><span class="tour_price"></span><span class="tour_qty"></span>
</div>`;

const dom = new JSDOM(`<!doctype html><html><head></head><body>
	${tableLayout('table', 1, 200)}
	${smartLayout('smart', 1, 200)}
	${tableLayout('table_off', 0, 200)}
	${smartLayout('smart_off', 0, 200)}
	${smartLayout('smart_preset', 1, 50)}
</body></html>`, { runScripts: 'dangerously', pretendToBeVisual: true });
const { window } = dom;
const { document } = window;
window.ttbm_price_format = (n) => String(n);
window.scrollTo = () => {};
const scriptErrors = [];
window.addEventListener('error', (e) => scriptErrors.push(e.message));
for (const file of [jqueryJs, priceJs]) {
	const s = document.createElement('script');
	s.textContent = fs.readFileSync(file, 'utf8');
	document.head.appendChild(s);
}
const $ = window.jQuery;

const input = (area, i) => $(`#${area} input[name="ticket_qty[${i}]"]`);
// Same path the change handler and the +/- buttons take.
const setQty = (area, i, v) => window.mpTourTicketQty(input(area, i), v);
const state = (area) => [0, 1].map((i) => `${input(area, i).val()}/${input(area, i).attr('max')}`).join(' ');

for (const area of ['table', 'smart']) {
	setQty(area, 0, 199);
	check(input(area, 1).attr('max') === '1', `${area}: VIP 199 leaves Normal max 1 (got ${state(area)})`);
	setQty(area, 1, 5);
	check(input(area, 1).val() === '1', `${area}: Normal 5 is clamped to 1 after VIP 199 (got ${state(area)})`);
	check(input(area, 0).attr('max') === '199', `${area}: VIP max follows the pool once Normal is 1 (got ${state(area)})`);

	setQty(area, 1, 0);
	setQty(area, 0, 0);
	setQty(area, 1, 199);
	setQty(area, 0, 3);
	check(input(area, 0).val() === '1', `${area}: Normal 199 leaves VIP at most 1 (got ${state(area)})`);

	setQty(area, 0, 0);
	setQty(area, 1, 0);
	setQty(area, 0, 200);
	setQty(area, 1, 50);
	check(input(area, 1).val() === '0' && input(area, 1).attr('max') === '0', `${area}: VIP 200 leaves no Normal (got ${state(area)})`);

	setQty(area, 0, 150);
	check(input(area, 1).attr('max') === '50', `${area}: lowering VIP to 150 frees 50 Normal (got ${state(area)})`);
	setQty(area, 1, 50);
	check(input(area, 0).val() === '150' && input(area, 1).val() === '50', `${area}: VIP 150 + Normal 50 fills the pool (got ${state(area)})`);
}

// Without Shared Quantity each ticket type keeps its own capacity.
for (const area of ['table_off', 'smart_off']) {
	setQty(area, 0, 200);
	setQty(area, 1, 200);
	check(input(area, 0).val() === '200' && input(area, 1).val() === '200', `${area}: non-shared ticket types stay independent (got ${state(area)})`);
}

// Page-load sync (also run after the AJAX date reload) corrects preset values over the pool.
input('smart_preset', 0).val('40');
input('smart_preset', 1).val('40');
window.ttbmSyncSharedCapacityInputs($('#smart_preset'));
const presetTotal = Number(input('smart_preset', 0).val()) + Number(input('smart_preset', 1).val());
check(presetTotal <= 50, `smart_preset: sync keeps preset quantities within the pool of 50 (got ${state('smart_preset')})`);

check(scriptErrors.length === 0, `no script errors (${scriptErrors.join(' | ')})`);

console.log(`${passed}/${passed + failures.length} checks passed`);
if (failures.length) {
	for (const f of failures) {
		console.log(`FAIL ${f}`);
	}
	process.exit(1);
}
