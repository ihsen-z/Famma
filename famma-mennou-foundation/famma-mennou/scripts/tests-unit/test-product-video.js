/**
 * famma-core 0.3.58 — assets/js/product-video.js runs for real in a Node VM:
 * - nothing changes while the player is far from the screen;
 * - near the screen (1 000 px margin), the player gets back preload=metadata
 *   and loses data-famma-preload, then is no longer observed;
 * - without IntersectionObserver, every player is restored at once;
 * - a page without a deferred player creates no observer.
 *
 * Usage : node scripts/tests-unit/test-product-video.js
 */
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const assert = require('node:assert/strict');

const code = fs.readFileSync(path.join(__dirname, '../../wp-content/plugins/famma-core/assets/js/product-video.js'), 'utf8');

function player() {
	const attrs = { 'data-famma-preload': 'metadata' };
	return {
		preload: 'none',
		getAttribute: (n) => (n in attrs ? attrs[n] : null),
		removeAttribute: (n) => { delete attrs[n]; },
		has: (n) => n in attrs,
	};
}

function run(players, withObserver) {
	const observers = [];
	const sandbox = {
		document: { querySelectorAll: (sel) => { assert.equal(sel, 'video[data-famma-preload]'); return players; } },
		window: {},
	};
	if (withObserver) {
		sandbox.IntersectionObserver = function (cb, opts) {
			const o = { cb, opts, watched: new Set(), observe(el) { this.watched.add(el); }, unobserve(el) { this.watched.delete(el); } };
			observers.push(o);
			return o;
		};
		sandbox.window.IntersectionObserver = sandbox.IntersectionObserver;
	}
	vm.runInNewContext(code, sandbox);
	return observers;
}

let total = 0;
function check(label, fn) { fn(); total += 1; console.log('PASS ' + label); }

check('lecteur loin de l\'écran : inchangé', () => {
	const p = player();
	const [o] = run([p], true);
	assert.equal(o.opts.rootMargin, '1000px 0px');
	assert.ok(o.watched.has(p));
	o.cb([{ isIntersecting: false, target: p }]);
	assert.equal(p.preload, 'none');
	assert.ok(p.has('data-famma-preload'));
});

check('lecteur à l\'approche : preload rendu, attribut retiré, plus observé', () => {
	const p = player();
	const [o] = run([p], true);
	o.cb([{ isIntersecting: true, target: p }]);
	assert.equal(p.preload, 'metadata');
	assert.equal(p.has('data-famma-preload'), false);
	assert.equal(o.watched.has(p), false);
});

check('sans IntersectionObserver : tout rendu d\'emblée', () => {
	const a = player();
	const b = player();
	const observers = run([a, b], false);
	assert.equal(observers.length, 0);
	assert.equal(a.preload, 'metadata');
	assert.equal(b.preload, 'metadata');
});

check('page sans lecteur différé : aucun observateur', () => {
	assert.equal(run([], true).length, 0);
});

console.log('RESULT ' + total + '/' + total + ' contrôles du script vidéo réussis.');
