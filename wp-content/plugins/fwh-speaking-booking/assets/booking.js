/* FWH Speaking Booking - public booking widget. Vanilla JS, no dependencies. */
(function () {
	'use strict';

	var cfg = window.fwhSbConfig;
	var root = document.getElementById('fwh-sb-app');
	if (!cfg || !root) { return; }
	var body = root.querySelector('.fwh-sb-body');

	var ALIASES = {
		'Asia/Calcutta': 'Asia/Kolkata', 'Asia/Saigon': 'Asia/Ho_Chi_Minh', 'Asia/Katmandu': 'Asia/Kathmandu',
		'Asia/Rangoon': 'Asia/Yangon', 'Asia/Dacca': 'Asia/Dhaka', 'America/Buenos_Aires': 'America/Argentina/Buenos_Aires',
		'Europe/Kiev': 'Europe/Kyiv', 'Pacific/Samoa': 'Pacific/Pago_Pago'
	};

	var state = {
		days: {},           // Toronto start date 'YYYY-MM-DD' -> [ { t: 'HH:MM' Toronto, utc: ISO of the first session } ]
		tz: detectTz(),     // the visitor's own time zone, used to show times
		monthKey: null,     // 'YYYY-MM'
		day: null,          // chosen Toronto start date
		slot: null,         // chosen { t, utc }
		preview: null,      // server summary of the plan for the chosen start date and time
		enter: {},          // which blocks animate in on the next render
		pop: false          // animate the newly selected day/time
	};
	var els = {};
	var start = function () {};
	var fmtCache = {};

	function detectTz() {
		var tz = '';
		try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) { tz = ''; }
		tz = ALIASES[tz] || tz;
		try { new Intl.DateTimeFormat(undefined, { timeZone: tz }); } catch (e) { tz = ''; }
		return tz || 'America/Toronto';
	}

	function fmt(key, tz, opts) {
		var k = key + '|' + tz;
		if (!fmtCache[k]) { fmtCache[k] = new Intl.DateTimeFormat(undefined, Object.assign({ timeZone: tz }, opts)); }
		return fmtCache[k];
	}
	function dayKey(iso, tz) {
		if (!fmtCache['key|' + tz]) {
			fmtCache['key|' + tz] = new Intl.DateTimeFormat('en-CA', { timeZone: tz, year: 'numeric', month: '2-digit', day: '2-digit' });
		}
		return fmtCache['key|' + tz].format(new Date(iso));
	}
	function timeLabel(iso, tz) { return fmt('t', tz, { hour: 'numeric', minute: '2-digit', hour12: true }).format(new Date(iso)); }
	function longLabel(iso, tz) {
		return fmt('l', tz, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }).format(new Date(iso));
	}

	function money() {
		if (!(cfg.price > 0)) { return ''; }
		try {
			return new Intl.NumberFormat(undefined, { style: 'currency', currency: cfg.currency }).format(cfg.price);
		} catch (e) {
			return cfg.price.toFixed(2) + ' ' + cfg.currency;
		}
	}

	function reduceMotion() {
		return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
	}

	/** Gently bring a newly revealed block into view (inside the modal this scrolls the panel). */
	function nudge(node) {
		if (!node || !node.scrollIntoView) { return; }
		try { node.scrollIntoView({ behavior: reduceMotion() ? 'auto' : 'smooth', block: 'nearest' }); } catch (e) { /* ignore */ }
	}

	/** Restart a one-shot CSS animation class on a node. */
	function play(node, cls) {
		if (!node) { return; }
		node.classList.remove(cls);
		void node.offsetWidth;
		node.classList.add(cls);
	}

	function checkIcon() {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 52 52');
		svg.setAttribute('class', 'fwh-sb-check');
		svg.setAttribute('aria-hidden', 'true');
		var ring = document.createElementNS(ns, 'circle');
		ring.setAttribute('cx', '26'); ring.setAttribute('cy', '26'); ring.setAttribute('r', '24'); ring.setAttribute('class', 'fwh-sb-check-ring');
		var tick = document.createElementNS(ns, 'path');
		tick.setAttribute('d', 'M15 27l8 8 14-16'); tick.setAttribute('class', 'fwh-sb-check-tick');
		svg.appendChild(ring); svg.appendChild(tick);
		return svg;
	}

	function el(tag, attrs, text) {
		var n = document.createElement(tag);
		if (attrs) { Object.keys(attrs).forEach(function (k) { n.setAttribute(k, attrs[k]); }); }
		if (text != null) { n.textContent = text; }
		return n;
	}
	function clear(n) { while (n.firstChild) { n.removeChild(n.firstChild); } }

	function addDays(ymd, n) {
		var p = ymd.split('-');
		var d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2] + n));
		return d.toISOString().slice(0, 10);
	}

	function api(path) {
		return fetch(cfg.restUrl + path, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } })
			.then(function (r) {
				if (!r.ok) { throw new Error('http ' + r.status); }
				return r.json();
			});
	}

	function loadSlots() {
		var calls = [];
		for (var from = cfg.from; from <= cfg.to; from = addDays(from, 31)) {
			var to = addDays(from, 30);
			if (to > cfg.to) { to = cfg.to; }
			calls.push(api('plan-availability?from=' + from + '&to=' + to));
		}
		return Promise.all(calls).then(function (results) {
			var all = {};
			results.forEach(function (res) {
				Object.keys(res.days || {}).forEach(function (d) { all[d] = res.days[d]; });
			});
			return all;
		});
	}

	/** Longer label for a Toronto start date such as 'Mon 23 Nov 2026'. */
	function dateLabel(ymd) {
		var p = ymd.split('-');
		return new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(+p[0], +p[1] - 1, +p[2])));
	}
	function zoneName(iso) {
		var abbr = '';
		try {
			var parts = new Intl.DateTimeFormat('en', { timeZone: state.tz, timeZoneName: 'short' }).formatToParts(new Date(iso));
			parts.forEach(function (x) { if (x.type === 'timeZoneName') { abbr = x.value; } });
		} catch (e) { abbr = ''; }
		return state.tz.replace(/_/g, ' ') + (abbr ? ' (' + abbr + ')' : '');
	}

	function build() {
		clear(body);
		els.steps = el('ol', { 'class': 'fwh-sb-steps', 'aria-label': 'Booking progress' });
		['Start date', 'Time', 'Details'].forEach(function (label, i) {
			var li = el('li', null);
			li.appendChild(el('span', { 'class': 'fwh-sb-step-dot', 'aria-hidden': 'true' }, String(i + 1)));
			li.appendChild(el('span', { 'class': 'fwh-sb-step-label' }, label));
			els.steps.appendChild(li);
		});
		body.appendChild(els.steps);
		body.appendChild(el('p', { 'class': 'fwh-sb-plan' }, (cfg.planName || 'Monthly Speaking Plan') + ': ' + (cfg.durationLabel || (cfg.duration + ' minutes')) + ', Monday to Saturday, ' + cfg.planDays + ' days. One price, one payment.'));
		els.status = el('p', { 'class': 'fwh-sb-status', role: 'status' });
		els.cal = el('div', { 'class': 'fwh-sb-cal' });
		els.slots = el('div', { 'class': 'fwh-sb-slots' });
		els.form = el('div', { 'class': 'fwh-sb-form' });
		// Calendar and times, one under the other, both full width.
		els.pick = el('div', { 'class': 'fwh-sb-pick' });
		els.pick.appendChild(els.cal); els.pick.appendChild(els.slots);
		[els.status, els.pick, els.form].forEach(function (n) { body.appendChild(n); });
	}

	function showLoading(msg) {
		clear(els.cal); clear(els.slots); clear(els.form);
		els.status.textContent = '';
		var box = el('div', { 'class': 'fwh-sb-loading' });
		box.appendChild(el('span', { 'class': 'fwh-sb-spinner', 'aria-hidden': 'true' }));
		box.appendChild(el('span', null, msg));
		els.cal.appendChild(box);
		var skel = el('div', { 'class': 'fwh-sb-skel', 'aria-hidden': 'true' });
		for (var i = 0; i < 35; i++) { skel.appendChild(el('span', { style: '--i:' + (i % 7) })); }
		els.cal.appendChild(skel);
		body.setAttribute('aria-busy', 'true');
	}

	function showLoadError() {
		body.removeAttribute('aria-busy');
		clear(els.cal); clear(els.slots); clear(els.form);
		els.status.textContent = '';
		var box = el('div', { 'class': 'fwh-sb-errorbox', role: 'alert' });
		box.appendChild(el('p', null, 'Sorry, we could not load the available times.'));
		var retry = el('button', { type: 'button', 'class': 'fwh-sb-secondary' }, 'Try again');
		retry.addEventListener('click', start);
		box.appendChild(retry);
		els.cal.appendChild(box);
		retry.focus();
	}

	function slotsByDay() { return state.days; }

	function updateSteps() {
		if (!els.steps) { return; }
		var step = state.slot ? 3 : (state.day ? 2 : 1);
		Array.prototype.forEach.call(els.steps.children, function (li, i) {
			li.classList.toggle('is-active', i === step - 1);
			li.classList.toggle('is-done', i < step - 1);
			if (i === step - 1) { li.setAttribute('aria-current', 'step'); } else { li.removeAttribute('aria-current'); }
		});
	}

	/** Play entrance animations only on the blocks that are new this render. */
	function finishRender() {
		var map = { cal: els.cal, slots: els.slots, form: els.form };
		Object.keys(map).forEach(function (k) {
			// Only blocks that are new this render carry the class, so later re-renders never replay it.
			if (state.enter[k] && map[k].firstChild) { play(map[k], 'is-enter'); } else { map[k].classList.remove('is-enter'); }
		});
		if (state.pop) {
			Array.prototype.forEach.call(body.querySelectorAll('.fwh-sb-day.is-selected, .fwh-sb-slot.is-selected'), function (n) { play(n, 'is-pop'); });
		}
		state.enter = {}; state.pop = false;
	}

	function render() {
		updateSteps();
		body.removeAttribute('aria-busy');
		var map = slotsByDay();
		var days = Object.keys(map).sort();
		clear(els.cal); clear(els.slots); clear(els.form);
		if (!days.length) {
			els.status.textContent = 'No plan start dates are available right now. Please check back soon.';
			return;
		}
		els.status.textContent = '';
		var months = [];
		days.forEach(function (d) { var m = d.slice(0, 7); if (months.indexOf(m) === -1) { months.push(m); } });
		if (!state.monthKey || months.indexOf(state.monthKey) === -1) { state.monthKey = months[0]; }
		renderCalendar(map, months);
		if (state.day && map[state.day]) { renderSlots(map[state.day]); }
		else { els.slots.appendChild(el('p', { 'class': 'fwh-sb-placeholder' }, 'Pick a start date to see the available times.')); }
		if (state.slot) { renderForm(); }
		finishRender();
	}

	function renderCalendar(map, months) {
		var idx = months.indexOf(state.monthKey);
		var p = state.monthKey.split('-');
		var y = +p[0], m = +p[1];
		var head = el('div', { 'class': 'fwh-sb-calhead' });
		var prev = el('button', { type: 'button', 'class': 'fwh-sb-nav', 'aria-label': 'Previous month' }, '‹');
		var next = el('button', { type: 'button', 'class': 'fwh-sb-nav', 'aria-label': 'Next month' }, '›');
		prev.disabled = idx <= 0; next.disabled = idx >= months.length - 1;
		prev.addEventListener('click', function () { state.monthKey = months[idx - 1]; state.enter = { cal: true }; render(); });
		next.addEventListener('click', function () { state.monthKey = months[idx + 1]; state.enter = { cal: true }; render(); });
		var title = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(y, m - 1, 1)));
		head.appendChild(prev); head.appendChild(el('strong', { 'aria-live': 'polite' }, title)); head.appendChild(next);
		els.cal.appendChild(head);

		var grid = el('div', { 'class': 'fwh-sb-grid', role: 'group', 'aria-label': title });
		['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach(function (d) { grid.appendChild(el('span', { 'class': 'fwh-sb-dow', 'aria-hidden': 'true' }, d)); });
		var offset = (new Date(Date.UTC(y, m - 1, 1)).getUTCDay() + 6) % 7;
		for (var i = 0; i < offset; i++) { grid.appendChild(el('span')); }
		var count = new Date(Date.UTC(y, m, 0)).getUTCDate();
		var enabled = [];
		for (var d = 1; d <= count; d++) {
			var key = state.monthKey + '-' + (d < 10 ? '0' + d : d);
			var has = !!map[key];
			var b = el('button', { type: 'button', 'class': 'fwh-sb-day' + (key === state.day ? ' is-selected' : '') + (key === todayKey() ? ' is-today' : ''), 'data-day': key }, String(d));
			b.disabled = !has;
			if (has) {
				b.setAttribute('aria-label', new Intl.DateTimeFormat(undefined, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(y, m - 1, d))) + ', plan can start');
				b.setAttribute('aria-pressed', key === state.day ? 'true' : 'false');
				b.setAttribute('tabindex', '-1');
				b.addEventListener('click', onDay);
				b.addEventListener('keydown', onDayKey);
				enabled.push(b);
			}
			grid.appendChild(b);
		}
		// Roving tabindex: one tab stop for the whole grid, arrow keys move inside it.
		var stop = enabled.filter(function (n) { return n.getAttribute('data-day') === state.day; })[0] || enabled[0];
		if (stop) { stop.setAttribute('tabindex', '0'); }
		els.cal.appendChild(grid);
	}

	function todayKey() { return dayKey(new Date().toISOString(), 'America/Toronto'); }

	function onDayKey(ev) {
		var step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[ev.key];
		if (!step) { return; }
		var days = Array.prototype.slice.call(els.cal.querySelectorAll('.fwh-sb-day:not(:disabled)'));
		var all = Array.prototype.slice.call(els.cal.querySelectorAll('.fwh-sb-day'));
		var from = all.indexOf(ev.currentTarget);
		var target = null;
		if (Math.abs(step) === 1) {
			target = days[days.indexOf(ev.currentTarget) + step];
		} else if (all[from + step] && !all[from + step].disabled) {
			target = all[from + step];
		}
		if (target) {
			ev.preventDefault();
			ev.currentTarget.setAttribute('tabindex', '-1');
			target.setAttribute('tabindex', '0');
			target.focus();
		}
	}

	function onDay(ev) {
		state.day = ev.currentTarget.getAttribute('data-day');
		state.slot = null; state.preview = null;
		state.enter = { slots: true }; state.pop = true;
		render();
		var first = els.slots.querySelector('button');
		if (first) { first.focus({ preventScroll: true }); }
		nudge(els.slots);
	}

	function renderSlots(list) {
		els.slots.appendChild(el('h3', null, 'Available times'));
		var parts = [cfg.planName || 'Monthly Speaking Plan', cfg.durationLabel || (cfg.duration + ' minutes')];
		if (money()) { parts.push(money()); }
		els.slots.appendChild(el('p', { 'class': 'fwh-sb-note' }, parts.join(' · ')));
		els.slots.appendChild(el('p', { 'class': 'fwh-sb-note' }, 'First session on ' + dateLabel(state.day) + ' (Toronto date). Times shown in your time zone: ' + zoneName(list[0].utc) + '.'));
		// Group long lists into Morning / Afternoon / Evening so a time is quick to find.
		var groups = [];
		list.forEach(function (e) {
			var name = dayPart(e.utc, state.tz), g = groups[groups.length - 1];
			if (!g || g.name !== name) { g = { name: name, items: [] }; groups.push(g); }
			g.items.push(e);
		});
		var showHeads = list.length > 6 && groups.length > 1;
		var idx = 0;
		var all = el('div', { 'class': 'fwh-sb-slotgroups', role: 'group', 'aria-label': 'Available times' });
		groups.forEach(function (g) {
			var box = el('div', { 'class': 'fwh-sb-slotgroup' });
			if (showHeads) { box.appendChild(el('h4', null, g.name)); }
			var wrap = el('div', { 'class': 'fwh-sb-slotlist' });
			g.items.forEach(function (e) {
				var sel = state.slot && state.slot.t === e.t;
				var sameDay = dayKey(e.utc, state.tz) === dayKey(e.utc, 'America/Toronto') || dayKey(e.utc, state.tz) === state.day;
				var label = timeLabel(e.utc, state.tz) + (sameDay ? '' : ' (+1 day)');
				var b = el('button', { type: 'button', 'class': 'fwh-sb-slot' + (sel ? ' is-selected' : ''), 'aria-pressed': sel ? 'true' : 'false', 'data-time': e.t }, label);
				b.style.setProperty('--i', String(Math.min(idx++, 12)));
				b.addEventListener('click', function () { chooseTime(e); });
				wrap.appendChild(b);
			});
			box.appendChild(wrap); all.appendChild(box);
		});
		// Arrow keys move between times.
		all.addEventListener('keydown', function (ev) {
			var step = (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') ? 1 : (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') ? -1 : 0;
			if (!step) { return; }
			var btns = Array.prototype.slice.call(all.querySelectorAll('.fwh-sb-slot'));
			var at = btns.indexOf(document.activeElement);
			if (at === -1) { return; }
			ev.preventDefault();
			var next = btns[at + step];
			if (next) { next.focus(); }
		});
		els.slots.appendChild(all);
	}

	/** Pick a time: ask the server for the plan's end date, session count and dates, then show the summary and form. */
	function chooseTime(e) {
		state.slot = e; state.preview = null; state.enter = { form: true }; state.pop = true;
		render();
		nudge(els.form);
		api('plan-availability?start=' + encodeURIComponent(state.day) + '&time=' + encodeURIComponent(e.t)).then(function (res) {
			if (!state.slot || state.slot.t !== e.t) { return; }
			state.preview = res; state.enter = {}; render();
			var f = els.form.querySelector('input'); if (f) { f.focus({ preventScroll: true }); }
		}).catch(function () {
			if (!state.slot || state.slot.t !== e.t) { return; }
			refreshSlots('That start date and time is no longer available, please pick another.');
		});
	}

	function dayPart(iso, tz) {
		var h = parseInt(fmt('H', tz, { hour: 'numeric', hourCycle: 'h23' }).format(new Date(iso)), 10);
		return h < 12 ? 'Morning' : (h < 17 ? 'Afternoon' : 'Evening');
	}

	/** True when the student's own time of day is not the same for every session (clock changes). */
	function timeShifts(sessions) {
		if (!sessions || !sessions.length) { return false; }
		var first = timeLabel(sessions[0], state.tz);
		return sessions.some(function (iso) { return timeLabel(iso, state.tz) !== first; });
	}

	function field(id, label, type, extra, hint) {
		var wrap = el('p', { 'class': 'fwh-sb-field' });
		wrap.appendChild(el('label', { 'for': id }, label + ' *'));
		var attrs = Object.assign({ id: id, name: id, type: type, required: 'required', 'aria-required': 'true' }, extra || {});
		if (hint) { attrs['aria-describedby'] = id + '-hint'; }
		wrap.appendChild(el('input', attrs));
		if (hint) { wrap.appendChild(el('span', { 'class': 'fwh-sb-hint', id: id + '-hint' }, hint)); }
		return wrap;
	}

	function renderForm() {
		els.form.appendChild(el('h3', null, 'Your plan'));
		var box = el('div', { 'class': 'fwh-sb-summary' });
		if (!state.preview) {
			box.appendChild(el('p', null, 'Loading plan details…'));
			els.form.appendChild(box);
			return;
		}
		var pv = state.preview;
		var rows = [
			['Plan', cfg.planName || 'Monthly Speaking Plan'],
			['Start date', dateLabel(pv.start)],
			['End date', dateLabel(pv.end)],
			['Sessions', pv.count + ' (Monday to Saturday, ' + (cfg.durationLabel || (cfg.duration + ' minutes')) + ' each)'],
			['Your time', timeLabel(pv.sessions[0], state.tz) + ', ' + zoneName(pv.sessions[0])],
			['Price', money() ? money() + ' (one payment for the whole plan)' : 'One payment']
		];
		var dl = el('dl', { 'class': 'fwh-sb-sumlist' });
		rows.forEach(function (r) {
			var item = el('div', { 'class': 'fwh-sb-sumrow' + (r[0] === 'Price' ? ' is-price' : '') });
			item.appendChild(el('dt', null, r[0]));
			item.appendChild(el('dd', null, r[1]));
			dl.appendChild(item);
		});
		box.appendChild(dl);
		if (timeShifts(pv.sessions)) { box.appendChild(el('p', { 'class': 'fwh-sb-hint fwh-sb-shift' }, 'Times may shift by one hour after a clock change in Canada.')); }
		els.form.appendChild(box);
		els.form.appendChild(el('h3', { 'class': 'fwh-sb-details-title' }, 'Your details'));
		var form = el('form', { novalidate: 'novalidate' });
		form.appendChild(field('fwh-sb-name', 'Full name', 'text', { autocomplete: 'name', maxlength: '190' }));
		form.appendChild(field('fwh-sb-email', 'Email', 'email', { autocomplete: 'email', maxlength: '190' }));
		form.appendChild(field('fwh-sb-phone', 'Phone with country code', 'tel', { autocomplete: 'tel', placeholder: '+1 416 555 0123', maxlength: '25' }, 'Start with + and your country code, e.g. +91 98765 43210'));
		var hp = el('p', { 'class': 'fwh-sb-hp', 'aria-hidden': 'true' });
		hp.appendChild(el('label', { 'for': 'fwh-sb-website' }, 'Leave this field empty'));
		hp.appendChild(el('input', { id: 'fwh-sb-website', name: 'website', type: 'text', tabindex: '-1', autocomplete: 'off' }));
		form.appendChild(hp);
		var err = el('p', { 'class': 'fwh-sb-error', role: 'alert', id: 'fwh-sb-error' });
		var submit = el('button', { type: 'submit', 'class': 'fwh-sb-submit' }, 'Continue to payment');
		form.appendChild(err); form.appendChild(submit);
		form.appendChild(el('p', { 'class': 'fwh-sb-hint' }, 'You will pay once, securely by card, on the next page (Stripe). Your sessions are held for a few minutes while you pay.'));
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var v = readForm(form);
			Array.prototype.forEach.call(form.querySelectorAll('input'), function (i) { i.removeAttribute('aria-invalid'); });
			err.textContent = v.error || '';
			if (v.error) {
				var bad = form.elements[v.field];
				if (bad) { bad.setAttribute('aria-invalid', 'true'); bad.focus(); play(bad.parentNode, 'is-shake'); }
				play(err, 'is-shake');
				return;
			}
			submit.disabled = true;
			submit.classList.add('is-loading');
			submit.textContent = 'Please wait\u2026';
			book(v.data).then(function (res) {
				if (!res || typeof res.checkout_url !== 'string' || res.checkout_url.indexOf('https://') !== 0) {
					throw new Error('We could not start the payment. Please try again.');
				}
				window.location.href = res.checkout_url;
			}).catch(function (e) {
				err.textContent = e.message;
				play(err, 'is-shake');
				submit.classList.remove('is-loading');
				submit.disabled = false;
				submit.textContent = 'Continue to payment';
				if (e.status === 409) { refreshSlots(e.message); }
			});
		});
		els.form.appendChild(form);
	}

	function book(d) {
		var payload = {
			start_date: state.day, slot_time: state.slot.t, name: d.name, email: d.email, phone: d.phone,
			student_tz: state.tz, website: d.website,
			page_url: window.location.origin + window.location.pathname
		};
		return fetch(cfg.restUrl + 'book', {
			method: 'POST', credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify(payload)
		}).then(function (r) {
			return r.json().catch(function () { return {}; }).then(function (j) {
				if (!r.ok) {
					var e = new Error(j && j.message ? j.message : 'We could not complete your booking just now. Please try again in a moment or contact us.');
					e.status = r.status;
					throw e;
				}
				return j;
			});
		});
	}

	function refreshSlots(message) {
		state.slot = null; state.preview = null;
		loadSlots().then(function (days) {
			state.days = days;
			render();
			if (message) { els.status.textContent = message; }
		}).catch(function () {});
	}

	function params() {
		var out = {};
		window.location.search.replace(/^\?/, '').split('&').forEach(function (kv) {
			var p = kv.split('=');
			if (p[0]) { out[decodeURIComponent(p[0])] = decodeURIComponent((p[1] || '').replace(/\+/g, ' ')); }
		});
		return out;
	}

	function cleanUrl() {
		try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* ignore */ }
	}

	function showReturn(q) {
		clear(body);
		var box = el('div', { 'class': 'fwh-sb-return', role: 'status' });
		body.appendChild(box);
		var started = Date.now();
		box.appendChild(el('span', { 'class': 'fwh-sb-spinner', 'aria-hidden': 'true' }));
		box.appendChild(el('h3', null, 'Confirming your payment'));
		box.appendChild(el('p', null, 'Please keep this page open\u2026'));

		function done(title, msg, restart, ok) {
			clear(box);
			if (ok) { box.appendChild(checkIcon()); }
			box.appendChild(el('h3', null, title));
			box.appendChild(el('p', null, msg));
			if (restart) {
				var b = el('button', { type: 'button', 'class': 'fwh-sb-submit' }, 'Choose another time');
				b.addEventListener('click', function () { cleanUrl(); if (cfg.remote) { main(); } else { window.location.reload(); } });
				box.appendChild(b);
			}
		}
		function poll() {
			api('booking-status?ref=' + encodeURIComponent(q.ref) + '&session_id=' + encodeURIComponent(q.session_id)).then(function (res) {
				if (res.status === 'paid') {
					var tz = res.student_tz || state.tz;
					var when = timeLabel(res.start, tz) + ', ' + tz.replace(/_/g, ' ');
					done('Payment received', 'Your ' + (res.plan_name || 'plan') + ' is booked: ' + res.sessions + ' sessions from ' + (res.start_date ? dateLabel(res.start_date) : '') + ' to ' + (res.end_date ? dateLabel(res.end_date) : '') + ', Monday to Saturday at ' + when + '. Booking reference ' + q.ref + '. We are sending your confirmation email with the meeting link and every session date.', false, true);
					return;
				}
				if (res.status === 'expired' || res.status === 'cancelled') {
					done('Payment not completed', 'Your payment was not completed and the time has been released.', true);
					return;
				}
				next();
			}).catch(next);
		}
		function next() {
			if (Date.now() - started > 120000) {
				done('Still confirming', 'We have not received confirmation yet. If you paid, you will get an email shortly' + (cfg.contactEmail ? '; otherwise contact ' + cfg.contactEmail + ' quoting ' + q.ref : '') + '.', false);
				return;
			}
			window.setTimeout(poll, 3000);
		}
		poll();
	}

	function readForm(form) {
		var d = {
			name: form.elements['fwh-sb-name'].value.trim(),
			email: form.elements['fwh-sb-email'].value.trim(),
			phone: form.elements['fwh-sb-phone'].value.trim(),
			website: form.elements['website'].value
		};
		if (!d.name) { return { error: 'Please enter your name.', field: 'fwh-sb-name' }; }
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(d.email)) { return { error: 'Please enter a valid email address.', field: 'fwh-sb-email' }; }
		if (!/^\+\d[\d\s\-()]{6,19}$/.test(d.phone)) { return { error: 'Please enter your phone number starting with the country code, e.g. +1 416 555 0123.', field: 'fwh-sb-phone' }; }
		return { data: d };
	}

	function main() {
		var q = params();
		if (q.fwh_sb_return === 'success' && q.ref && q.session_id) {
			showReturn(q);
			return;
		}
		state.days = {}; state.day = null; state.slot = null; state.preview = null; state.monthKey = null;
		build();
		var cancelled = q.fwh_sb_return === 'cancel';
		if (cancelled) { cleanUrl(); }

		start = function () {
			showLoading('Loading available times\u2026');
			loadSlots().then(function (days) {
				state.days = days;
				state.enter = { cal: true };
				render();
				if (cancelled) {
					els.status.textContent = 'Payment cancelled. Your time has been released; please choose a time again.';
				}
			}).catch(showLoadError);
		};
		start();
	}



	if (cfg.remote) {
		// Opened from the top bar: the page may be cached, so fetch fresh settings, nonce and dates.
		clear(body);
		body.appendChild(el('div', { 'class': 'fwh-sb-loading' }, null));
		body.firstChild.appendChild(el('span', { 'class': 'fwh-sb-spinner', 'aria-hidden': 'true' }));
		body.firstChild.appendChild(el('span', null, 'Loading\u2026'));
		fetch(cfg.restUrl + 'config', { credentials: 'same-origin' })
			.then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
			.then(function (c) { Object.keys(c).forEach(function (k) { cfg[k] = c[k]; }); state.tz = detectTz(); main(); })
			.catch(function () {
				clear(body);
				var box = el('div', { 'class': 'fwh-sb-errorbox', role: 'alert' });
				box.appendChild(el('p', null, 'Sorry, booking is not available right now. Please try again later.'));
				body.appendChild(box);
			});
	} else {
		main();
	}
})();
