/**
 * famma-core 0.3.59 — assets/js/ga4-ecommerce.js runs for real in a Node VM:
 * - the page queue is sent through gtag, a "once" event only once per session;
 * - an event pushed after loading leaves at once;
 * - without gtag nothing leaves and nothing is remembered;
 * - the express bridge maps AddToCart / InitiateCheckout to add_to_cart /
 *   begin_checkout, completes items from fammaGa4Items, ignores other events;
 * - the jQuery added_to_cart listener reads the button item and quantity.
 *
 * Usage : node scripts/tests-unit/test-ga4-ecommerce.js
 */
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const assert = require('node:assert/strict');

const code = fs.readFileSync(path.join(__dirname, '../../wp-content/plugins/famma-core/assets/js/ga4-ecommerce.js'), 'utf8');

function session() {
	const data = {};
	return { getItem: (k) => (k in data ? data[k] : null), setItem: (k, v) => { data[k] = String(v); }, data };
}

function run(opts) {
	const sent = [];
	const handlers = {};
	const win = {
		sessionStorage: opts.storage || session(),
		fammaGa4Queue: opts.queue,
		fammaGa4Items: opts.items,
		addEventListener() {},
	};
	if (false !== opts.gtag) {
		win.gtag = (cmd, name, params) => { sent.push({ cmd, name, params }); };
	}
	const doc = { body: {}, addEventListener() {} };
	win.jQuery = () => ({ on: (ev, fn) => { handlers[ev] = fn; } });
	vm.runInNewContext(code, { window: win, document: doc });
	return { win, sent, handlers };
}

let total = 0;
function check(label, fn) { fn(); total += 1; console.log('PASS ' + label); }

const view = { name: 'view_item', params: { currency: 'TND', value: 49, items: [{ item_id: '16', price: 49, quantity: 1 }] }, once: '' };
const buy = { name: 'purchase', params: { transaction_id: '4242', currency: 'TND', value: 98, items: [] }, once: 'famma_ga4_purchase_4242' };

check('file de la page envoyée par gtag("event", …)', () => {
	const { sent } = run({ queue: [view, buy] });
	assert.deepEqual(sent.map((s) => s.cmd + ':' + s.name), ['event:view_item', 'event:purchase']);
	assert.equal(sent[1].params.transaction_id, '4242');
});

check('purchase « une seule fois » : pas renvoyé au rechargement (même session)', () => {
	const storage = session();
	run({ queue: [buy], storage });
	assert.equal(storage.data.famma_ga4_purchase_4242, '1');
	const { sent } = run({ queue: [buy], storage });
	assert.equal(sent.length, 0);
});

check('événement poussé après le chargement : part tout de suite', () => {
	const { win, sent } = run({ queue: [] });
	win.fammaGa4Queue.push(view);
	assert.equal(sent.length, 1);
	assert.equal(sent[0].name, 'view_item');
});

check('sans gtag (balise bloquée) : rien ne part, rien n\'est retenu', () => {
	const storage = session();
	const { win } = run({ queue: [buy], storage, gtag: false });
	assert.equal(storage.data.famma_ga4_purchase_4242, undefined);
	assert.equal(win.fammaGa4('AddToCart', { value: 49, currency: 'TND', content_ids: ['16'] }, 'x'), false);
});

check('pont express : AddToCart → add_to_cart, article complété, prix payé', () => {
	const items = { 16: { item_id: '16', item_name: 'Ceinture Pro', item_category: 'Sport', price: 49 } };
	const { win, sent } = run({ queue: [], items });
	const ok = win.fammaGa4('AddToCart', { content_type: 'product', content_ids: ['16'], contents: [{ id: '16', quantity: 2 }], value: 90, currency: 'TND' }, 'famma_add_abc');
	assert.equal(ok, true);
	assert.equal(sent[0].name, 'add_to_cart');
	assert.deepEqual(JSON.parse(JSON.stringify(sent[0].params)), { items: [{ item_id: '16', quantity: 2, item_name: 'Ceinture Pro', item_category: 'Sport', price: 45 }], value: 90, currency: 'TND' });
	assert.equal(win.fammaGa4('AddToCart', { contents: [{ id: '16', quantity: 2 }], value: 90, currency: 'TND' }, 'famma_add_abc'), false, 'même identifiant : pas de doublon');
});

check('pont express : InitiateCheckout (profil minimal, sans contents) → begin_checkout', () => {
	const { win, sent } = run({ queue: [] });
	win.fammaGa4('InitiateCheckout', { content_ids: ['16'], value: 49, currency: 'TND' }, '');
	assert.equal(sent[0].name, 'begin_checkout');
	assert.deepEqual(JSON.parse(JSON.stringify(sent[0].params.items)), [{ item_id: '16', quantity: 1, price: 49 }]);
});

check('pont express : autre événement Meta ignoré', () => {
	const { win, sent } = run({ queue: [] });
	assert.equal(win.fammaGa4('ViewContent', { content_ids: ['16'], value: 49 }, ''), false);
	assert.equal(win.fammaGa4('AddToCart', null, ''), false);
	assert.equal(sent.length, 0);
});

check('écouteur added_to_cart : article du bouton × quantité', () => {
	const { handlers, sent } = run({ queue: [] });
	const attrs = { 'data-famma-ga4-item': JSON.stringify({ item_id: '16', item_name: 'Ceinture Pro', price: 49, quantity: 1 }), 'data-quantity': '3', 'data-famma-ga4-currency': 'TND' };
	const button = { getAttribute: (n) => (n in attrs ? attrs[n] : null) };
	handlers.added_to_cart({}, {}, '', [button]);
	assert.equal(sent[0].name, 'add_to_cart');
	assert.equal(sent[0].params.value, 147);
	assert.equal(sent[0].params.items[0].quantity, 3);
	assert.equal(sent[0].params.currency, 'TND');
	handlers.added_to_cart({}, {}, '', [{ getAttribute: () => null }]);
	assert.equal(sent.length, 1, 'bouton sans article : rien');
});

console.log('\nOK: ' + total + ' contrôles du script GA4 e-commerce.');
