/* Customer booking form: who → service by category → options → date and time → details → confirm. No dependencies. */
(function () {
	'use strict';

	let instance = 0;

	/**
	 * One query string, however the route was joined. Without pretty permalinks the REST base is
	 * "…/index.php?rest_route=/cnwsbooking/v1/form", so a path like "/times?date=…" would add a second "?".
	 */
	function restUrl(url) {
		const at = url.indexOf('?');
		return at < 0 ? url : url.slice(0, at + 1) + url.slice(at + 1).replace(/\?/g, '&');
	}

	function el(tag, attributes, children) {
		const node = document.createElement(tag);
		Object.keys(attributes || {}).forEach(function (name) {
			const value = attributes[name];
			if (null === value || undefined === value || false === value) {
				return;
			}
			if ('text' === name) {
				node.textContent = value;
			} else if ('className' === name) {
				node.className = value;
			} else if (0 === name.indexOf('on')) {
				node.addEventListener(name.slice(2).toLowerCase(), value);
			} else {
				node.setAttribute(name, true === value ? '' : value);
			}
		});
		(children || []).forEach(function (child) {
			if (child) {
				node.append(child);
			}
		});
		return node;
	}

	function format(template) {
		const values = Array.prototype.slice.call(arguments, 1);
		let index = 0;
		return String(template).replace(/%(\d+\$)?[ds]/g, function (match, position) {
			const value = position ? values[parseInt(position, 10) - 1] : values[index++];
			return undefined === value ? '' : String(value);
		});
	}

	function commandId() {
		if (window.crypto && window.crypto.randomUUID) {
			return window.crypto.randomUUID();
		}
		return 'cnws-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
	}

	// Modules extend the form with window.CNWSBookingForm.extend( extension ) before the page has loaded; see
	// docs/public-api-1.1.md for the hooks. Every hook is optional and gets the form as its first argument.
	const extensions = [];

	// The search bar's choice: ?cnwsbooking_service=…&cnwsbooking_date=… in the address.
	function presetFromAddress() {
		const query = new URLSearchParams(window.location.search);
		return { service: query.get('cnwsbooking_service') || '', date: query.get('cnwsbooking_date') || '' };
	}

	function BookingForm(root, preset) {
		this.root = root;
		this.preset = preset || presetFromAddress();
		this.config = JSON.parse(root.getAttribute('data-cnwsbooking-form') || '{}');
		this.s = this.config.strings || {};
		this.id = 'cnwsbooking-' + (++instance);
		this.loadedAt = Date.now();
		this.config.nonce = '';
		this.extensions = extensions.slice();
		this.state = this.freshState();
		this.screen = 'service';
		this.live = el('p', { className: 'cnwsbooking-form__live', 'aria-live': 'polite' });
		this.body = el('div', { className: 'cnwsbooking-form__body' });
		this.body.append(el('p', { className: 'cnwsbooking-form__hint', text: this.s.loading }));
		root.replaceChildren(el('h2', { className: 'cnwsbooking-form__title', text: this.s.title }), this.live, this.body);
		const self = this;
		this.startSession().then(function () { self.loadServices(); }).catch(function () {
			self.body.replaceChildren(el('p', { className: 'cnwsbooking-form__error', role: 'alert', text: self.s.error }));
		});
	}

	BookingForm.prototype.freshState = function () {
		const keep = this.state || {};
		return { services: keep.services || [], service: null, detail: null, answers: {}, party: 1, date: keep.date || '', time: '', ends: '', times: [], contact: keep.contact || { name: '', email: '', phone: '' }, fields: {}, command: commandId() };
	};

	// The page may come from a cache, so the nonce and today's date are fetched fresh, never read from the HTML.
	BookingForm.prototype.startSession = function () {
		const self = this;
		return fetch(restUrl(this.config.rest + '/session'), { credentials: 'same-origin', cache: 'no-store' }).then(function (response) {
			if (!response.ok) {
				throw new Error('session');
			}
			return response.json();
		}).then(function (session) {
			self.config.nonce = session.nonce || '';
			self.config.today = session.today || '';
			if (!self.state.date || self.state.date < self.config.today) {
				self.state.date = self.config.today;
			}
		});
	};

	// A form left open past the nonce lifetime is refused once (401 for visitors, 403 when logged in); it then fetches a new session and tries again.
	BookingForm.prototype.request = function (path, options, retried) {
		const self = this;
		const settings = Object.assign({ method: 'GET', credentials: 'same-origin', headers: {} }, options || {});
		settings.headers = Object.assign({}, settings.headers, { 'X-CNWSBooking-Nonce': this.config.nonce });
		// A module's own routes are passed as full URLs; they get the same nonce header.
		return fetch(restUrl(/^https?:/.test(path) ? path : this.config.rest + path), settings).then(function (response) {
			if ((401 === response.status || 403 === response.status) && !retried) {
				return self.startSession().then(function () { return self.request(path, options, true); });
			}
			return response.json().catch(function () { return {}; }).then(function (payload) {
				return { ok: response.ok, status: response.status, data: payload || {} };
			});
		});
	};

	BookingForm.prototype.post = function (path, body) {
		return this.request(path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {}) });
	};

	// Call one hook on every extension and return their answers.
	BookingForm.prototype.hook = function (name) {
		const args = [this].concat(Array.prototype.slice.call(arguments, 1));
		return this.extensions.filter(function (extension) { return 'function' === typeof extension[name]; }).map(function (extension) {
			return extension[name].apply(extension, args);
		});
	};

	// An extension's own screen: { title, render, submit, back, first, applies }. A view with `applies( form )` takes
	// over a screen only when that says so, so two modules on one form keep their own services.
	BookingForm.prototype.view = function (screen) {
		const self = this;
		const found = this.extensions.filter(function (extension) {
			const view = extension.views && extension.views[screen];
			return view && (!view.applies || view.applies(self));
		})[0];
		return found ? found.views[screen] : null;
	};

	// Services and the extensions' data load together; the first screen is an extension's or the service list.
	BookingForm.prototype.loadServices = function () {
		const self = this;
		Promise.all([this.request('/services')].concat(this.hook('load'))).then(function (responses) {
			self.state.services = responses[0].ok ? (responses[0].data.services || []) : [];
			// A form placed for some providers, such as one trade, offers only their services.
			const providers = self.config.providers || [];
			if (providers.length) {
				self.state.services = self.state.services.filter(function (service) { return providers.indexOf(String(service.key).split(':')[0]) > -1; });
			}
			if (!self.state.services.length) {
				self.body.replaceChildren(el('p', { text: self.s.unavailable }));
				return;
			}
			self.applyPreset();
			self.show(self.firstScreen());
		}).catch(function () {
			self.body.replaceChildren(el('p', { className: 'cnwsbooking-form__error', role: 'alert', text: self.s.error }));
		});
	};

	// A preset date from today on is used as it is; a known service makes the form skip its list once.
	BookingForm.prototype.applyPreset = function () {
		const preset = this.preset || {};
		const service = this.state.services.filter(function (item) { return item.key === preset.service; })[0] || null;
		if (/^\d{4}-\d{2}-\d{2}$/.test(preset.date || '') && preset.date >= this.config.today) {
			this.state.date = preset.date;
		}
		if (service) {
			this.state.service = service;
			this.skipServices = true;
		}
		this.preset = null;
	};

	BookingForm.prototype.firstScreen = function () {
		return this.hook('first').filter(Boolean)[0] || 'service';
	};

	// An extension knows the customer (for example from a code): the contact comes from their card.
	BookingForm.prototype.known = function () {
		return this.hook('known').some(Boolean);
	};

	// Uncounted screens of the extensions before the service list, such as "Who is coming".
	BookingForm.prototype.prelude = function () {
		return [].concat.apply([], this.hook('screens'));
	};

	BookingForm.prototype.needsContact = function () {
		// Before the service is known the step is counted, so the step numbers do not jump when its fields arrive.
		return !this.known() || !this.state.detail || (this.state.detail.fields || []).length > 0;
	};

	// The numbered booking steps; an extension's screens before them are not counted.
	BookingForm.prototype.screens = function () {
		const list = this.prelude().concat(['service']);
		if (this.state.detail && this.state.detail.steps.length) {
			list.push('options');
		}
		list.push('time');
		if (this.needsContact()) {
			list.push('contact');
		}
		// An extension may answer a built-in step on its own screen: `skips( form )` names the steps to leave out.
		const skipped = [].concat.apply([], this.hook('skips'));
		return list.concat(['confirm']).filter(function (name) { return -1 === skipped.indexOf(name); });
	};

	// focus: a selector to focus instead of the heading, so a choice that redraws the screen keeps the keyboard where it was.
	BookingForm.prototype.show = function (screen, message, focus) {
		// The service came with the link: go straight past the list, after any screens an extension shows first.
		if ('service' === screen && this.skipServices) {
			const self = this;
			this.skipServices = false;
			this.loadDetail().then(function (ok) {
				const list = self.screens();
				self.show(ok ? list[list.indexOf('service') + 1] : 'service', ok ? message : '', focus);
			});
			return;
		}
		// What was said about one screen, such as the court and time just picked, does not follow to the next.
		if (this.screen !== screen) {
			this.live.textContent = '';
		}
		this.screen = screen;
		const prelude = this.prelude();
		const screens = this.screens().filter(function (name) { return -1 === prelude.indexOf(name); });
		const position = screens.indexOf(screen);
		const view = this.view(screen);
		const titles = { service: this.s.stepService, options: this.state.detail && this.state.detail.steps[0] ? this.state.detail.steps[0].label : '', time: this.s.stepTime, contact: this.known() ? this.s.stepExtra : this.s.stepContact, confirm: this.s.stepConfirm };
		const heading = el('h3', { className: 'cnwsbooking-form__step-title', tabindex: '-1', text: view ? view.title(this) : titles[screen] });
		const progress = position >= 0 ? el('p', { className: 'cnwsbooking-form__progress', text: format(this.s.progress, position + 1, screens.length) }) : null;
		const errors = el('div', { className: 'cnwsbooking-form__errors', role: 'alert', id: this.id + '-errors' });
		const form = el('form', { className: 'cnwsbooking-form__step cnwsbooking-form__step--' + screen, novalidate: true, 'aria-describedby': this.id + '-errors' });
		this.errors = errors;
		form.append(view ? view.render(this, form) : this['render_' + screen](form));
		form.addEventListener('submit', this.next.bind(this));
		this.body.replaceChildren.apply(this.body, [progress, heading, errors, form].filter(Boolean));
		if (message) {
			errors.append(el('p', { text: message }));
		}
		(focus && form.querySelector(focus) || heading).focus();
	};

	BookingForm.prototype.actions = function (nextLabel, nextDisabled, extra) {
		const self = this;
		const view = this.view(this.screen);
		// No way back from step 1: an extension's screens before it, such as a sign-in code, are not steps of their own.
		const prelude = this.prelude();
		const steps = this.screens().filter(function (name) { return -1 === prelude.indexOf(name); });
		const first = -1 !== prelude.indexOf(this.screen) || !!(view && view.first) || steps[0] === this.screen;
		const back = first ? null : el('button', { type: 'button', className: 'cnwsbooking-form__button cnwsbooking-form__button--secondary', text: this.s.back, onClick: function () { self.back(); } });
		const next = el('button', { type: 'submit', className: 'cnwsbooking-form__button', text: nextLabel || this.s.next, disabled: !!nextDisabled });
		this.nextButton = next;
		return el('div', { className: 'cnwsbooking-form__actions' }, [back, extra || null, next]);
	};

	BookingForm.prototype.linkButton = function (text, onClick) {
		return el('button', { type: 'button', className: 'cnwsbooking-form__link', text: text, onClick: onClick });
	};

	BookingForm.prototype.choiceList = function (name, legend, options, current, onChange) {
		const self = this;
		const list = el('div', { className: 'cnwsbooking-form__choices' });
		options.forEach(function (option, index) {
			const id = self.id + '-' + name + '-' + index;
			const input = el('input', { type: 'radio', name: self.id + '-' + (option.group || name), id: id, value: option.value, checked: option.value === current, onChange: function () { onChange(option.value); } });
			const text = el('span', { className: 'cnwsbooking-form__choice-text' }, [el('span', { className: 'cnwsbooking-form__choice-label', text: option.label }), option.meta ? el('span', { className: 'cnwsbooking-form__choice-meta', text: option.meta }) : null, option.description ? el('span', { className: 'cnwsbooking-form__choice-description', text: option.description }) : null]);
			list.append(el('div', { className: 'cnwsbooking-form__choice' }, [input, el('label', { for: id }, [text])]));
		});
		return el('fieldset', { className: 'cnwsbooking-form__fieldset', id: this.id + '-fieldset-' + name }, [el('legend', { className: 'screen-reader-text', text: legend }), list]);
	};

	BookingForm.prototype.loadDetail = function () {
		const self = this;
		if (this.nextButton) {
			this.nextButton.disabled = true;
		}
		return this.request('/service?' + new URLSearchParams({ service: this.state.service.key }).toString()).then(function (response) {
			if (!response.ok) {
				if (self.nextButton) {
					self.nextButton.disabled = false;
				}
				self.fail(response.data.message || self.s.error);
				return false;
			}
			self.state.detail = response.data;
			self.state.answers = {};
			self.state.fields = {};
			self.state.party = 1;
			self.state.time = '';
			return true;
		}).catch(function () {
			if (self.nextButton) {
				self.nextButton.disabled = false;
			}
			self.fail(self.s.error);
			return false;
		});
	};

	// Services grouped under their category; each category opens on its own so a long list stays short.
	BookingForm.prototype.render_service = function () {
		const self = this;
		const current = this.state.service ? this.state.service.key : '';
		const pick = function (value) {
			self.state.service = self.state.services.filter(function (service) { return service.key === value; })[0] || null;
		};
		const option = function (service) {
			return { value: service.key, label: service.name, group: 'service', meta: [service.duration_minutes ? format(self.s.minutes, service.duration_minutes) : '', service.price || ''].filter(Boolean).join(' · '), description: service.description };
		};
		const groups = [];
		this.state.services.forEach(function (service) {
			const name = service.category || '';
			let group = groups.filter(function (item) { return item.name === name; })[0];
			if (!group) {
				group = { name: name, order: '' === name ? 99999 : (service.category_order || 0), services: [] };
				groups.push(group);
			}
			group.services.push(service);
		});
		groups.sort(function (left, right) { return left.order - right.order; });
		if (groups.length < 2) {
			return el('div', {}, [this.choiceList('service', this.s.stepService, this.state.services.map(option), current, pick), this.actions()]);
		}
		const wrapper = el('div', { className: 'cnwsbooking-form__categories' });
		groups.forEach(function (group, index) {
			// A short list opens completely; a long one opens only the category of the chosen service.
			const open = self.state.services.length <= 6 || group.services.some(function (service) { return service.key === current; });
			const list = self.choiceList('service-' + index, group.name || self.s.otherServices, group.services.map(option), current, pick);
			wrapper.append(el('details', { className: 'cnwsbooking-form__category', open: open }, [
				el('summary', {}, [el('span', { className: 'cnwsbooking-form__category-name', text: group.name || self.s.otherServices }), el('span', { className: 'cnwsbooking-form__choice-meta', text: format(group.services.length > 1 ? self.s.choices : self.s.oneChoice, group.services.length) })]),
				list
			]));
		});
		return el('div', {}, [wrapper, this.actions()]);
	};

	BookingForm.prototype.render_options = function () {
		const self = this;
		const wrapper = el('div', {});
		this.state.detail.steps.forEach(function (step, index) {
			const options = step.options.map(function (option) { return { value: option.value, label: option.label, description: option.description }; });
			const group = self.choiceList('step-' + step.id, step.label, options, self.state.answers[step.id] || '', function (value) { self.state.answers[step.id] = value; });
			if (index > 0 || step.description) {
				group.prepend(el('p', { className: 'cnwsbooking-form__hint', text: (index > 0 ? step.label + '. ' : '') + (step.description || '') }));
			}
			wrapper.append(group);
		});
		wrapper.append(this.actions());
		return wrapper;
	};

	BookingForm.prototype.render_time = function () {
		const self = this;
		const wrapper = el('div', {});
		const max = this.state.detail ? this.state.detail.party_size : 0;
		if (max > 0) {
			const partyId = this.id + '-party';
			const party = el('input', { type: 'number', id: partyId, min: '1', max: String(max), value: String(this.state.party), inputmode: 'numeric', onChange: function () {
				self.state.party = Math.max(1, Math.min(max, parseInt(party.value, 10) || 1));
				party.value = String(self.state.party);
				self.loadTimes(times);
			} });
			wrapper.append(el('p', { className: 'cnwsbooking-form__field' }, [el('label', { for: partyId, text: this.s.party }), party]));
		}
		const dateId = this.id + '-date';
		const date = el('input', { type: 'date', id: dateId, min: this.config.today, value: this.state.date, required: true, onChange: function () {
			self.state.date = date.value;
			self.state.time = '';
			self.loadTimes(times);
		} });
		const times = el('div', { className: 'cnwsbooking-form__times', 'aria-busy': 'false' });
		wrapper.append(el('p', { className: 'cnwsbooking-form__chosen', text: this.state.service.name + this.chosenAnswers() }), el('p', { className: 'cnwsbooking-form__field' }, [el('label', { for: dateId, text: this.s.date }), date]), times, this.actions(null, !this.state.time));
		this.loadTimes(times);
		return wrapper;
	};

	BookingForm.prototype.chosenAnswers = function () {
		const state = this.state;
		return (state.detail.steps || []).map(function (step) {
			const chosen = step.options.filter(function (option) { return option.value === state.answers[step.id]; })[0];
			return chosen ? ' · ' + chosen.label : '';
		}).join('');
	};

	BookingForm.prototype.loadTimes = function (container) {
		const self = this;
		const ticket = (this.ticket || 0) + 1;
		this.ticket = ticket;
		const query = new URLSearchParams({ service: this.state.service.key, date: this.state.date || '', party: String(this.state.party) });
		Object.keys(this.state.answers).forEach(function (key) { query.append('answers[' + key + ']', self.state.answers[key]); });
		container.setAttribute('aria-busy', 'true');
		container.replaceChildren(el('p', { className: 'cnwsbooking-form__hint', text: this.s.loadingTimes }));
		this.request('/times?' + query.toString()).then(function (response) {
			if (ticket !== self.ticket) {
				return;
			}
			container.setAttribute('aria-busy', 'false');
			if (!response.ok) {
				container.replaceChildren(el('p', { className: 'cnwsbooking-form__error', text: response.data.message || self.s.error }));
				return;
			}
			self.state.times = response.data.times || [];
			if (!self.state.times.some(function (slot) { return slot.time === self.state.time; })) {
				self.state.time = '';
			}
			if (self.nextButton) {
				self.nextButton.disabled = !self.state.time;
			}
			if (!self.state.times.length) {
				const next = self.linkButton(self.s.nextDay, function () {
					const day = new Date(self.state.date + 'T12:00:00Z');
					day.setUTCDate(day.getUTCDate() + 1);
					self.state.date = day.toISOString().slice(0, 10);
					const input = self.body.querySelector('input[type="date"]');
					if (input) {
						input.value = self.state.date;
					}
					self.loadTimes(container);
				});
				container.replaceChildren(el('p', { className: 'cnwsbooking-form__hint', text: self.s.noTimes }), el('p', { className: 'cnwsbooking-form__alt' }, [next]));
				self.live.textContent = self.s.noTimes;
				return;
			}
			self.live.textContent = '';
			const options = self.state.times.map(function (slot) { return { value: slot.time, label: slot.time, meta: slot.label }; });
			const group = self.choiceList('time', self.s.times, options, self.state.time, function (value) {
				const slot = self.state.times.filter(function (item) { return item.time === value; })[0];
				self.state.time = value;
				self.state.ends = slot ? slot.ends : '';
				if (self.nextButton) {
					self.nextButton.disabled = false;
				}
			});
			group.classList.add('cnwsbooking-form__fieldset--times');
			container.replaceChildren(el('p', { className: 'cnwsbooking-form__label', text: self.s.times }), group);
		}).catch(function () {
			if (ticket === self.ticket) {
				container.setAttribute('aria-busy', 'false');
				container.replaceChildren(el('p', { className: 'cnwsbooking-form__error', text: self.s.error }));
			}
		});
	};

	BookingForm.prototype.input = function (key, label, type, value, required, extra) {
		const self = this;
		const id = this.id + '-' + key;
		const options = (extra && extra.options) || [];
		const rest = Object.assign({}, extra || {});
		delete rest.options;
		const attributes = Object.assign({ id: id, name: key, required: required, 'aria-required': required ? 'true' : null }, rest);
		let control;
		if ('textarea' === type) {
			control = el('textarea', Object.assign(attributes, { rows: '3' }));
			control.value = value || '';
		} else if ('select' === type) {
			control = el('select', attributes, [el('option', { value: '', text: '' })].concat(options.map(function (option) {
				return el('option', { value: option.value, text: option.label, selected: option.value === value });
			})));
		} else if ('checkbox' === type) {
			control = el('input', Object.assign(attributes, { type: 'checkbox', value: '1', checked: '1' === value }));
		} else {
			control = el('input', Object.assign(attributes, { type: type, value: value || '' }));
		}
		const text = el('span', { text: label }, [required ? el('span', { className: 'cnwsbooking-form__required', text: ' ' + self.s.required }) : null]);
		const error = el('span', { className: 'cnwsbooking-form__field-error', id: id + '-error' });
		control.setAttribute('aria-describedby', id + '-error');
		if ('checkbox' === type) {
			return el('p', { className: 'cnwsbooking-form__field cnwsbooking-form__field--checkbox', 'data-field': key }, [control, el('label', { for: id }, [text]), error]);
		}
		return el('p', { className: 'cnwsbooking-form__field', 'data-field': key }, [el('label', { for: id }, [text]), control, error]);
	};

	// A known customer's contact comes from their card, so only the service's own fields are asked here.
	// An extension may add its own fields before the contact, such as who is coming.
	BookingForm.prototype.render_contact = function () {
		const contact = this.state.contact;
		const self = this;
		const wrapper = el('div', {});
		if (!this.known()) {
			this.hook('contact', wrapper);
			wrapper.append(
				this.input('contact_name', this.s.name, 'text', contact.name, true, { autocomplete: 'name', maxlength: '191' }),
				this.input('contact_email', this.s.email, 'email', contact.email, true, { autocomplete: 'email', maxlength: '191' }),
				this.input('contact_phone', this.s.phone, 'tel', contact.phone, true, { autocomplete: 'tel', maxlength: '40' })
			);
		}
		(this.state.detail.fields || []).forEach(function (field) {
			wrapper.append(self.input('field_' + field.id, field.label, field.type, self.state.fields[field.id] || '', field.required, { maxlength: String(field.maxlength), options: field.options }));
		});
		const trap = this.id + '-website';
		wrapper.append(el('p', { className: 'cnwsbooking-form__trap', 'aria-hidden': 'true' }, [el('label', { for: trap, text: this.s.honeypot }), el('input', { type: 'text', id: trap, name: 'website', tabindex: '-1', autocomplete: 'off' })]));
		wrapper.append(this.actions());
		return wrapper;
	};


	BookingForm.prototype.render_confirm = function () {
		const state = this.state;
		const rows = [[this.s.service, state.service.name], [this.s.when, state.dateLabel + ' ' + state.time + (state.ends ? '–' + state.ends : '')]];
		if (state.detail.party_size > 0) {
			rows.push([this.s.party, String(state.party)]);
		}
		state.detail.steps.forEach(function (step) {
			const chosen = step.options.filter(function (option) { return option.value === state.answers[step.id]; })[0];
			if (chosen) {
				rows.push([step.label, chosen.label]);
			}
		});
		if (!this.known()) {
			rows.push([this.s.name, state.contact.name], [this.s.email, state.contact.email], [this.s.phone, state.contact.phone]);
		}
		// An extension changes the rows, for example to say who is coming and who booked.
		this.hook('summary', rows, 'confirm');
		(state.detail.fields || []).forEach(function (field) {
			const value = state.fields[field.id];
			if (value) {
				rows.push([field.label, 'checkbox' === field.type ? '✓' : value]);
			}
		});
		const choices = state.detail.payment || { options: [], required: false };
		const offered = choices.options.concat(choices.required ? [] : [{ id: 'on_arrival', label: this.s.payOnArrival }]);
		if (offered.length < 2 && !choices.options.length) {
			rows.push([this.s.payment, this.s.payOnArrival]);
		}
		const list = el('dl', { className: 'cnwsbooking-form__summary' });
		rows.forEach(function (row) {
			list.append(el('dt', { text: row[0] }), el('dd', { text: row[1] }));
		});
		let pay = null;
		if (choices.options.length) {
			state.payment = offered.some(function (option) { return option.id === state.payment; }) ? state.payment : offered[0].id;
			const id = this.id;
			pay = el('fieldset', { className: 'cnwsbooking-form__fieldset' }, [
				el('legend', { className: 'cnwsbooking-form__label', text: this.s.payment }),
				el('div', { className: 'cnwsbooking-form__choices' }, offered.map(function (option) {
					const input = el('input', { type: 'radio', name: id + '-payment', id: id + '-payment-' + option.id, value: option.id, checked: option.id === state.payment, onChange: function () { state.payment = option.id; } });
					return el('div', { className: 'cnwsbooking-form__choice' }, [input, el('label', { for: input.id }, [el('span', { className: 'cnwsbooking-form__choice-text' }, [el('span', { className: 'cnwsbooking-form__choice-label', text: option.label })])])]);
				}))
			]);
		}
		const hint = this.hook('note').filter(Boolean)[0];
		const note = hint ? el('p', { className: 'cnwsbooking-form__hint', text: hint }) : null;
		return el('div', {}, [list, pay, note, this.actions(this.s.book)]);
	};

	BookingForm.prototype.collectContact = function (form) {
		const self = this;
		if (!this.known()) {
			['name', 'email', 'phone'].forEach(function (key) {
				self.state.contact[key] = form.querySelector('#' + self.id + '-contact_' + key).value.trim();
			});
			this.hook('collect', form);
		}
		(this.state.detail.fields || []).forEach(function (field) {
			const control = form.querySelector('#' + self.id + '-field_' + field.id);
			self.state.fields[field.id] = 'checkbox' === field.type ? (control.checked ? '1' : '') : control.value.trim();
		});
		this.state.website = form.querySelector('[name="website"]').value;
	};

	BookingForm.prototype.validateContact = function (form) {
		const errors = {};
		const contact = this.state.contact;
		if (!this.known()) {
			this.hook('validate', errors);
			if (!contact.name) {
				errors.contact_name = this.s.errorName;
			}
			if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(contact.email)) {
				errors.contact_email = this.s.errorEmail;
			}
			if (contact.phone.replace(/\D+/g, '').length < 6) {
				errors.contact_phone = this.s.errorPhone;
			}
		}
		(this.state.detail.fields || []).forEach(function (field) {
			if (field.required && !this.state.fields[field.id]) {
				errors['field_' + field.id] = format(this.s.errorField, field.label);
			}
		}, this);
		return this.markErrors(form, errors);
	};

	BookingForm.prototype.markErrors = function (form, errors) {
		const self = this;
		let first = null;
		form.querySelectorAll('[data-field]').forEach(function (field) {
			const key = field.getAttribute('data-field');
			const control = field.querySelector('input, select, textarea');
			const message = errors[key];
			control.setAttribute('aria-invalid', message ? 'true' : 'false');
			field.querySelector('.cnwsbooking-form__field-error').textContent = 'string' === typeof message ? message : (message ? self.s.error : '');
			if (message && !first) {
				first = control;
			}
		});
		if (first) {
			first.focus();
		}
		return !first;
	};

	BookingForm.prototype.fail = function (message) {
		this.errors.replaceChildren(el('p', { text: message }));
		this.errors.setAttribute('tabindex', '-1');
		this.errors.focus();
	};

	BookingForm.prototype.next = function (event) {
		event.preventDefault();
		const form = event.target;
		const self = this;
		const screens = this.screens();
		const view = this.view(this.screen);
		if (view && view.submit) {
			return view.submit(this, form);
		}
		if ('service' === this.screen) {
			if (!this.state.service) {
				return this.fail(this.s.chooseService);
			}
			this.loadDetail().then(function (ok) {
				if (ok) {
					const list = self.screens();
					self.show(list[list.indexOf('service') + 1]);
				}
			});
			return;
		}
		if ('options' === this.screen) {
			const missing = this.state.detail.steps.filter(function (step) { return step.required && !self.state.answers[step.id]; })[0];
			if (missing) {
				return this.fail(missing.label);
			}
		}
		if ('time' === this.screen) {
			if (!this.state.time) {
				return this.fail(this.s.chooseTime);
			}
			const input = form.querySelector('input[type="date"]');
			this.state.dateLabel = input && input.valueAsDate ? new Intl.DateTimeFormat(this.config.locale.replace('_', '-'), { dateStyle: 'full', timeZone: 'UTC' }).format(input.valueAsDate) : this.state.date;
		}
		if ('contact' === this.screen) {
			this.collectContact(form);
			if (!this.validateContact(form)) {
				return;
			}
		}
		if ('confirm' === this.screen) {
			return this.book();
		}
		this.show(screens[screens.indexOf(this.screen) + 1]);
	};

	BookingForm.prototype.back = function () {
		const view = this.view(this.screen);
		if (view && view.back) {
			return this.show(view.back);
		}
		const screens = this.screens();
		this.show(screens[Math.max(0, screens.indexOf(this.screen) - 1)]);
	};

	BookingForm.prototype.book = function () {
		const self = this;
		const state = this.state;
		const body = { service: state.service.key, date: state.date, time: state.time, answers: state.answers, fields: state.fields, contact: this.known() ? {} : state.contact, party_size: state.party, command_id: state.command, locale: this.config.locale, website: state.website || '', elapsed: Date.now() - this.loadedAt };
		body.payment = state.payment || '';
		this.hook('payload', body);
		this.nextButton.disabled = true;
		this.nextButton.textContent = this.s.booking;
		this.post('/bookings', body).then(function (response) {
			if (response.ok && response.data.redirect) {
				window.location.assign(response.data.redirect);
				return;
			}
			if (response.ok) {
				return self.done(response.data);
			}
			const errors = response.data.errors || {};
			if (409 === response.status) {
				state.time = '';
				return self.show('time', response.data.message);
			}
			// An extension may take over an error about its own part, such as who is coming.
			if (self.hook('failed', response).some(Boolean)) {
				return;
			}
			if (errors.contact_name || errors.contact_email || errors.contact_phone || Object.keys(errors).some(function (key) { return 0 === key.indexOf('field_'); })) {
				self.show('contact', response.data.message);
				return self.markErrors(self.body.querySelector('form'), errors);
			}
			self.nextButton.disabled = false;
			self.nextButton.textContent = self.s.book;
			self.fail(response.data.message || self.s.error);
		}).catch(function () {
			self.nextButton.disabled = false;
			self.nextButton.textContent = self.s.book;
			self.fail(self.s.error);
		});
	};

	BookingForm.prototype.done = function (booking) {
		const self = this;
		const heading = el('h3', { className: 'cnwsbooking-form__step-title', tabindex: '-1', text: this.s.doneTitle });
		this.live.textContent = '';
		const rows = [[this.s.service, booking.service], [this.s.when, (this.state.dateLabel || booking.date_label) + ' ' + booking.time + (booking.ends ? '–' + booking.ends : '')]];
		this.hook('summary', rows, 'done');
		rows.push([this.s.payment, booking.paid_with || this.s.payOnArrival]);
		const list = el('dl', { className: 'cnwsbooking-form__summary' });
		rows.forEach(function (row) {
			list.append(el('dt', { text: row[0] }), el('dd', { text: row[1] }));
		});
		const again = el('button', { type: 'button', className: 'cnwsbooking-form__button cnwsbooking-form__button--secondary', text: this.s.bookAgain, onClick: function () {
			self.loadedAt = Date.now();
			// The extensions load again, for example so a person booked a moment ago appears under "Who is coming".
			Promise.all(self.hook('load')).then(function () {
				self.state = self.freshState();
				self.show(self.firstScreen());
			});
		} });
		this.body.replaceChildren(el('div', { className: 'cnwsbooking-form__done' }, [heading, el('p', { text: this.s.doneText }), list, again]));
		heading.focus();
	};

	function boot() {
		// A deferred form waits for mount(), for example until its popup opens.
		document.querySelectorAll('[data-cnwsbooking-form]:not([data-cnwsbooking-deferred])').forEach(function (root) {
			if (!root.hasAttribute('data-cnwsbooking-ready')) {
				root.setAttribute('data-cnwsbooking-ready', '');
				new BookingForm(root);
			}
		});
	}

	// A search bar without a booking page starts the form under itself, a fresh one for each search.
	function bootSearchHere() {
		document.querySelectorAll('[data-cnwsbooking-search-here]').forEach(function (box) {
			const bar = box.querySelector('form.cnwsbooking-search');
			const panel = box.querySelector('.cnwsbooking-search-here__form');
			let current = panel.querySelector('[data-cnwsbooking-form]');
			const blank = current.cloneNode(true);
			bar.addEventListener('submit', function (event) {
				event.preventDefault();
				const date = bar.elements.namedItem('cnwsbooking_date');
				const fresh = blank.cloneNode(true);
				current.replaceWith(fresh);
				current = fresh;
				panel.hidden = false;
				window.CNWSBookingForm.mount(fresh, { service: bar.elements.namedItem('cnwsbooking_service').value, date: date ? date.value : '' });
				panel.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest' });
			});
		});
	}

	window.CNWSBookingForm = {
		extend: function (extension) {
			extensions.push(extension);
		},
		// Start a form in an element added later, such as a popup, optionally at a service and date ({ service, date }).
		mount: function (root, preset) {
			if (root && !root.hasAttribute('data-cnwsbooking-ready')) {
				root.setAttribute('data-cnwsbooking-ready', '');
				return new BookingForm(root, preset || { service: '', date: '' });
			}
			return null;
		},
		el: el,
		format: format
	};

	// Booting after the page has loaded lets extensions enqueued after this script register first.
	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', function () {
			boot();
			bootSearchHere();
		});
	} else {
		window.setTimeout(function () {
			boot();
			bootSearchHere();
		}, 0);
	}
}());
