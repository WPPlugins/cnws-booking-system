(function () {
	'use strict';

	const config = window.CNWSBookingCalendar || {};
	const strings = config.strings || {};
	let returnFocus = null;

	// Day columns in the time view have a gap between them; positions are worked out in pixels of one row.
	function dayGeometry(grid) {
		const period = Number(grid.dataset.period || 1);
		const row = grid.querySelector('.cnwsbooking-calendar-row');
		const width = row ? row.clientWidth : 0;
		let gap = 'time' === grid.dataset.mode ? parseFloat(getComputedStyle(grid).getPropertyValue('--cnwsbooking-day-gap')) || 0 : 0;
		if (width <= 0 || width <= gap * (period - 1)) {
			gap = 0;
		}
		const dayWidth = width > 0 ? (width - gap * (period - 1)) / period : 1;
		return {
			period: period,
			width: width > 0 ? width : period,
			gap: gap,
			dayWidth: dayWidth,
			x: function (day, fraction) {
				return day * (dayWidth + gap) + fraction * dayWidth;
			},
			at: function (x) {
				const day = Math.max(0, Math.min(period - 1, Math.floor(x / (dayWidth + gap))));
				return { day: day, fraction: Math.max(0, Math.min(0.999999, (x - day * (dayWidth + gap)) / dayWidth)) };
			}
		};
	}

	function positionItems(grid) {
		const mode = grid.dataset.mode;
		const period = Number(grid.dataset.period || 1);
		const rangeStart = Date.parse(grid.dataset.rangeStart) / 1000;
		const rangeEnd = Date.parse(grid.dataset.rangeEnd) / 1000;
		const dayStart = Number(grid.dataset.dayStart || 0);
		const dayEnd = Number(grid.dataset.dayEnd || 1440);
		const daySpan = dayEnd - dayStart;
		const geometry = dayGeometry(grid);
		const minuteFraction = function (minute) {
			return Math.max(0, Math.min(daySpan, minute - dayStart)) / daySpan;
		};

		grid.style.setProperty('--cnwsbooking-period', period);
		grid.style.setProperty('--cnwsbooking-hour-step', ((60 / daySpan) * 100) + '%');
		grid.querySelectorAll('[data-start-ts][data-end-ts]').forEach(function (item) {
			let start;
			let end;
			if ('time' === mode) {
				start = geometry.x(Number(item.dataset.startDay), minuteFraction(Number(item.dataset.startMinute))) / geometry.width;
				end = geometry.x(Number(item.dataset.endDay), minuteFraction(Number(item.dataset.endMinute))) / geometry.width;
			} else {
				start = (Number(item.dataset.startTs) - rangeStart) / (rangeEnd - rangeStart);
				end = (Number(item.dataset.endTs) - rangeStart) / (rangeEnd - rangeStart);
			}
			start = Math.max(0, Math.min(1, start));
			end = Math.max(start, Math.min(1, end));
			item.style.setProperty('--cnwsbooking-left', (start * 100) + '%');
			item.style.setProperty('--cnwsbooking-width', ((end - start) * 100) + '%');
		});
		grid.querySelectorAll('[data-segment-start-ts]').forEach(function (segment) {
			const card = segment.closest('[data-start-ts]');
			const cardStart = Number(card.dataset.startTs);
			const cardSpan = Number(card.dataset.endTs) - cardStart;
			if (cardSpan <= 0) {
				return;
			}
			const start = Math.max(0, (Number(segment.dataset.segmentStartTs) - cardStart) / cardSpan);
			const end = Math.min(1, (Number(segment.dataset.segmentEndTs) - cardStart) / cardSpan);
			segment.style.setProperty('--cnwsbooking-left', (start * 100) + '%');
			segment.style.setProperty('--cnwsbooking-width', (Math.max(0, end - start) * 100) + '%');
		});
		grid.querySelectorAll('[data-calendar-day-state]').forEach(function (item) {
			const dayIndex = Math.max(0, Math.min(period - 1, Number(item.dataset.dayIndex || 0)));
			item.style.setProperty('--cnwsbooking-left', ((geometry.x(dayIndex, 0) / geometry.width) * 100) + '%');
			item.style.setProperty('--cnwsbooking-width', ((geometry.dayWidth / geometry.width) * 100) + '%');
		});
		grid.querySelectorAll('.cnwsbooking-calendar-hour-scale').forEach(function (scale) {
			const ticks = scale.children;
			const last = ticks.length - 1;
			// Show every n-th hour so labels stay at least 48px apart; the first and last are pinned inside the day.
			const hourWidth = last > 0 ? scale.getBoundingClientRect().width / last : 0;
			const step = [1, 2, 3, 4, 6, 12].find(function (value) { return hourWidth * value >= 48; }) || 12;
			Array.prototype.forEach.call(ticks, function (tick, index) {
				tick.style.setProperty('--cnwsbooking-left', (last > 0 ? (index / last) * 100 : 0) + '%');
				tick.classList.toggle('is-skipped', 0 !== index % step);
			});
		});
	}

	function addDays(date, days) {
		const parts = date.split('-').map(Number);
		const value = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + days));
		return [value.getUTCFullYear(), String(value.getUTCMonth() + 1).padStart(2, '0'), String(value.getUTCDate()).padStart(2, '0')].join('-');
	}

	function zonedIso(date, minutes, timezone) {
		const dateParts = date.split('-').map(Number);
		const target = Date.UTC(dateParts[0], dateParts[1] - 1, dateParts[2], Math.floor(minutes / 60), minutes % 60);
		const formatter = new Intl.DateTimeFormat('en-CA', {
			timeZone: timezone || 'UTC', year: 'numeric', month: '2-digit', day: '2-digit',
			hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'
		});
		let instant = target;
		for (let iteration = 0; iteration < 3; iteration += 1) {
			const values = {};
			formatter.formatToParts(new Date(instant)).forEach(function (part) {
				if ('literal' !== part.type) {
					values[part.type] = Number(part.value);
				}
			});
			const represented = Date.UTC(values.year, values.month - 1, values.day, values.hour, values.minute, values.second);
			const adjustment = target - represented;
			instant += adjustment;
			if (0 === adjustment) {
				break;
			}
		}
		return new Date(instant).toISOString();
	}

	function initializeSlotSelection(page, grid) {
		if ('true' !== grid.dataset.slotSelectionEnabled || 'time' !== grid.dataset.mode) {
			return;
		}
		const shell = page.querySelector('[data-calendar-shell]');
		const period = Number(grid.dataset.period || 1);
		const dayStart = Number(grid.dataset.dayStart || 0);
		const dayEnd = Number(grid.dataset.dayEnd || 1440);
		const interval = Number(grid.dataset.slotInterval || 15);
		const startDate = grid.dataset.startDate || '';
		if (!shell || !startDate || dayEnd <= dayStart) {
			return;
		}
		grid.querySelectorAll('.cnwsbooking-calendar-row[data-resource-id]').forEach(function (row) {
			row.addEventListener('click', function (event) {
				if (event.target.closest('[data-calendar-event]')) {
					return;
				}
				const bounds = row.getBoundingClientRect();
				if (bounds.width <= 0) {
					return;
				}
				const spot = dayGeometry(grid).at(event.clientX - bounds.left);
				const dayIndex = spot.day;
				const dayFraction = spot.fraction;
				const lastStart = Math.max(dayStart, dayEnd - interval);
				const selectedMinute = Math.min(lastStart, Math.floor((dayStart + dayFraction * (dayEnd - dayStart)) / interval) * interval);
				const selectedDate = addDays(startDate, dayIndex);
				let endDate = selectedDate;
				let endMinute = selectedMinute + interval;
				if (endMinute >= 1440) {
					endDate = addDays(selectedDate, 1);
					endMinute -= 1440;
				}
				shell.dispatchEvent(new CustomEvent('cnwsbooking:calendar-slot-selected', {
					bubbles: true,
					detail: {
						module_id: shell.dataset.calendarModuleId || '',
						resource_id: Number(row.dataset.resourceId),
						resource_type: row.dataset.resourceType || '',
						selected_start: zonedIso(selectedDate, selectedMinute, config.timezone || 'UTC'),
						selected_date: selectedDate,
						nominal_end: zonedIso(endDate, endMinute, config.timezone || 'UTC'),
						view_mode: grid.dataset.mode,
						period_days: period,
						slot_interval_minutes: interval,
						timezone: config.timezone || 'UTC'
					}
				}));
			});
		});
	}

	function collapseKey(group) {
		return 'cnwsbooking-calendar-group-' + group;
	}

	function setGroup(grid, group, expanded) {
		const button = grid.querySelector('[data-calendar-group-toggle="' + CSS.escape(group) + '"]');
		if (button) {
			button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
		}
		grid.querySelectorAll('[data-calendar-group-row="' + CSS.escape(group) + '"]').forEach(function (row) {
			row.hidden = !expanded;
		});
		sessionStorage.setItem(collapseKey(group), expanded ? '1' : '0');
	}

	function initializeGroups(grid) {
		grid.querySelectorAll('[data-calendar-group-toggle]').forEach(function (button) {
			const group = button.dataset.calendarGroupToggle;
			setGroup(grid, group, '0' !== sessionStorage.getItem(collapseKey(group)));
			button.addEventListener('click', function () {
				setGroup(grid, group, 'false' === button.getAttribute('aria-expanded'));
			});
		});
	}

	function textElement(name, value) {
		const fragment = document.createDocumentFragment();
		const term = document.createElement('dt');
		const description = document.createElement('dd');
		term.textContent = name;
		description.textContent = value;
		fragment.append(term, description);
		return fragment;
	}

	function linkElement(name, label, url) {
		const fragment = document.createDocumentFragment();
		const term = document.createElement('dt');
		const description = document.createElement('dd');
		term.textContent = name;
		if (url && /^https?:\/\//i.test(url)) {
			const anchor = document.createElement('a');
			anchor.href = url;
			anchor.textContent = label;
			description.append(anchor);
		} else {
			description.textContent = label;
		}
		fragment.append(term, description);
		return fragment;
	}

	function dateTime(value) {
		return value ? new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: config.timezone || 'UTC' }).format(new Date(value)) : '';
	}

	function renderDetail(drawer, detail) {
		const detailPresentation = detail.presentation || {};
		const detailStrings = Object.assign({}, strings, detailPresentation.labels || {});
		drawer.querySelector('[data-calendar-detail-title]').textContent = detail.title || '';
		const overview = drawer.querySelector('[data-calendar-detail-overview]');
		overview.replaceChildren();
		const statusNames = detailStrings.statusNames || {};
		overview.append(textElement(detailStrings.status || '', statusNames[detail.status] || detail.status || ''));
		overview.append(textElement(detailStrings.partySize || '', String(detail.party_size || '')));

		const timing = drawer.querySelector('[data-calendar-detail-timing]');
		timing.replaceChildren();
		const timingList = document.createElement('dl');
		timingList.append(textElement(detailStrings.start || '', dateTime(detail.starts_at)));
		timingList.append(textElement(detailStrings.end || '', dateTime(detail.ends_at)));
		timing.append(timingList);

		const contextSection = drawer.querySelector('[data-detail-section="context"]');
		const context = drawer.querySelector('[data-calendar-detail-context]');
		context.replaceChildren();
		const contact = detail.contact && !detail.contact.anonymized ? detail.contact : null;
		const linked = Array.isArray(detail.linked) ? detail.linked : [];
		if (contact || linked.length || (detail.customer && detail.customer.key) || (detail.service && detail.service.name)) {
			const list = document.createElement('dl');
			if (contact) {
				[['contactName', contact.name], ['phone', contact.phone], ['email', contact.email]].forEach(function (row) {
					if (row[1]) {
						list.append(textElement(detailStrings[row[0]] || '', row[1]));
					}
				});
			}
			if (detail.customer && detail.customer.key) {
				list.append(textElement(detailStrings.customer || '', detail.customer.key));
			}
			linked.forEach(function (record) {
				list.append(linkElement(record.context || '', [record.label, record.status].filter(Boolean).join(' · '), record.url));
			});
			if (detail.service && detail.service.name) {
				list.append(textElement(detailStrings.service || '', detail.service.name));
			}
			context.append(list);
			contextSection.hidden = false;
		} else {
			contextSection.hidden = true;
		}

		const phasesSection = drawer.querySelector('[data-detail-section="phases"]');
		const phases = drawer.querySelector('[data-calendar-detail-phases]');
		phases.replaceChildren();
		(detail.phases || []).forEach(function (phase) {
			const item = document.createElement('li');
			const title = document.createElement('strong');
			const timingText = document.createElement('div');
			title.textContent = phase.title || '';
			timingText.textContent = dateTime(phase.starts_at) + ' – ' + dateTime(phase.ends_at);
			item.append(title, timingText);
			phases.append(item);
		});
		phasesSection.hidden = 0 === phases.children.length;

		const resourcesSection = drawer.querySelector('[data-detail-section="resources"]');
		const resources = drawer.querySelector('[data-calendar-detail-resources]');
		resources.replaceChildren();
		(detail.resources || []).forEach(function (resource) {
			const item = document.createElement('li');
			item.textContent = resource.label || '';
			resources.append(item);
		});
		resourcesSection.hidden = 0 === resources.children.length;

		const extensionContainer = drawer.querySelector('[data-calendar-detail-sections]');
		extensionContainer.replaceChildren();
		(detailPresentation.sections || []).forEach(function (extension) {
			if (!extension || !extension.title || !Array.isArray(extension.rows)) {
				return;
			}
			const section = document.createElement('section');
			const heading = document.createElement('h3');
			const list = document.createElement('dl');
			heading.textContent = extension.title;
			extension.rows.forEach(function (row) {
				if (row && row.label && undefined !== row.value) {
					list.append(textElement(String(row.label), String(row.value)));
				}
			});
			section.append(heading, list);
			extensionContainer.append(section);
		});

		renderActions(drawer.querySelector('[data-calendar-detail-actions]'), detailPresentation.actions || []);
		renderButtons(drawer.querySelector('[data-calendar-detail-actions]'), detailPresentation.buttons || []);
	}

	function returnUrl() {
		const url = new URL(window.location.href);
		url.searchParams.delete('host_result');
		url.searchParams.delete('host_message');
		url.searchParams.delete('cnwsbooking_settled');
		return url.toString();
	}

	function hidden(name, value) {
		const input = document.createElement('input');
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		return input;
	}

	function actionForm(action) {
		const form = document.createElement('form');
		form.method = 'post';
		form.action = config.postUrl || '';
		form.append(hidden('action', action.post_action), hidden('_wpnonce', action.nonce), hidden('return_to', returnUrl()));
		Object.keys(action.fields || {}).forEach(function (key) {
			form.append(hidden(key, action.fields[key]));
		});
		if (action.confirm) {
			form.addEventListener('submit', function (event) {
				if (!window.confirm(action.confirm)) {
					event.preventDefault();
				}
			});
		}
		return form;
	}

	/* A module's own commands: the reschedule form checks the new time with the module before it can be sent. */
	/** A module's own buttons; the module listens for clicks on the data attributes it gave them. */
	function renderButtons(container, buttons) {
		if (!container) {
			return;
		}
		buttons.forEach(function (item) {
			const section = document.createElement('section');
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'button button-primary';
			button.textContent = item.label || '';
			Object.keys(item.data || {}).forEach(function (key) {
				button.setAttribute('data-' + key, String(item.data[key]));
			});
			section.append(button);
			container.prepend(section);
		});
	}

	function renderActions(container, actions) {
		if (!container) {
			return;
		}
		container.replaceChildren();
		actions.forEach(function (action) {
			if (!action || !action.post_action) {
				return;
			}
			const section = document.createElement('section');
			const heading = document.createElement('h3');
			const form = actionForm(action);
			section.dataset.actionKind = action.kind || '';
			const submit = document.createElement('button');
			heading.textContent = action.label || '';
			submit.type = 'submit';
			submit.className = 'button' + ('reschedule' === action.kind ? ' button-primary' : '');
			submit.textContent = action.submit || action.label || '';
			if ('reschedule' === action.kind) {
				const texts = action.texts || {};
				const fields = document.createElement('div');
				const status = document.createElement('p');
				const date = document.createElement('input');
				const time = document.createElement('input');
				const original = action.date + '|' + action.time;
				let request = 0;
				fields.className = 'cnwsbooking-calendar-action-fields';
				status.className = 'description';
				status.setAttribute('data-calendar-action-status', '');
				date.type = 'date';
				date.name = 'date';
				date.required = true;
				date.value = action.date;
				time.type = 'time';
				time.name = 'time';
				time.step = 900;
				time.required = true;
				time.value = action.time;
				[[texts.date, date], [texts.time, time]].forEach(function (pair) {
					const label = document.createElement('label');
					label.append(document.createTextNode(pair[0] || ''), pair[1]);
					fields.append(label);
				});
				status.textContent = texts.choose || '';
				submit.disabled = true;
				function check() {
					const mine = ++request;
					submit.disabled = true;
					if (date.value + '|' + time.value === original) {
						status.textContent = texts.choose || '';
						return;
					}
					if (!action.preflight_action) {
						status.textContent = '';
						submit.disabled = false;
						return;
					}
					status.textContent = texts.checking || '';
					const body = new URLSearchParams({ action: action.preflight_action, _wpnonce: action.nonce, date: date.value, time: time.value });
					Object.keys(action.fields || {}).forEach(function (key) { body.append(key, action.fields[key]); });
					fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
						.then(function (response) { return response.json(); })
						.then(function (payload) {
							if (mine !== request) {
								return;
							}
							status.textContent = payload && payload.data && payload.data.message ? payload.data.message : (texts.error || '');
							submit.disabled = !(payload && payload.success);
						})
						.catch(function () {
							if (mine === request) {
								status.textContent = texts.error || '';
							}
						});
				}
				date.addEventListener('change', check);
				time.addEventListener('change', check);
				form.append(fields, status);
			}
			if ('form' === action.kind) {
				const fields = document.createElement('div');
				fields.className = 'cnwsbooking-calendar-action-fields';
				(action.inputs || []).forEach(function (spec) {
					const label = document.createElement('label');
					const input = document.createElement('select' === spec.type || 'textarea' === spec.type ? spec.type : 'input');
					if ('select' === spec.type) {
						(spec.options || []).forEach(function (choice) {
							input.append(new Option(choice.label, choice.value, false, choice.value === spec.value));
						});
					} else if ('textarea' === spec.type) {
						input.rows = 4;
						input.value = spec.value || '';
						input.maxLength = spec.maxlength || 2000;
					} else {
						input.type = spec.type || 'text';
						input.value = spec.value || '';
						input.maxLength = spec.maxlength || 191;
						if ('number' === spec.type) {
							input.min = '0';
							input.step = '0.01';
							input.inputMode = 'decimal';
							input.required = !spec.optional;
						}
					}
					input.name = spec.name;
					label.append(document.createTextNode(spec.label || ''), input);
					fields.append(label);
				});
				form.append(fields);
				form.append(submit);
				const toggle = document.createElement('details');
				const summary = document.createElement('summary');
				summary.textContent = action.label || '';
				toggle.append(summary, form);
				section.append(toggle);
				container.append(section);
				return;
			}
			form.append(submit);
			section.append(heading, form);
			container.append(section);
		});
	}

	// A booking with a customer card opens as the large card popup; the booking's details move to the Booking tab.
	function showCard(drawer, detail) {
		const tabs = drawer.querySelector('[data-card-tabs]');
		const root = drawer.querySelector('[data-card-root]');
		const content = drawer.querySelector('[data-calendar-detail-content]');
		const card = detail.customer_card;
		if (!tabs || !root || !card || !window.CNWSBookingCard) {
			return;
		}
		drawer.classList.add('is-card');
		drawer.dataset.theme = card.theme || 'mint';
		tabs.hidden = false;
		const instance = window.CNWSBookingCard.render(root, card, { reservationId: Number(detail.reservation_id || 0) });
		arrangeBookingTab(drawer, content, function () {
			select('card');
			instance.editCustomer();
		});
		const kicker = drawer.querySelector('header span');
		if (kicker) {
			kicker.textContent = (card.visit ? card.visit.service + ' · ' + card.visit.date + ' ' + card.visit.time : '');
		}
		drawer.querySelector('[data-calendar-detail-title]').textContent = card.customer.name;
		function select(name) {
			tabs.querySelectorAll('[data-card-tab]').forEach(function (tab) {
				tab.setAttribute('aria-selected', tab.dataset.cardTab === name ? 'true' : 'false');
			});
			root.hidden = 'card' !== name;
			content.hidden = 'card' === name;
		}
		tabs.querySelectorAll('[data-card-tab]').forEach(function (tab) {
			tab.onclick = function () { select(tab.dataset.cardTab); };
		});
		select('card');
	}

	/**
	 * On the card's Booking tab the change of time sits under Timing, Edit customer under Context and the commands
	 * such as Cancel at the top; the original places are restored when the drawer is used without a card.
	 */
	function arrangeBookingTab(drawer, content, editCustomer) {
		const actions = content.querySelector('[data-calendar-detail-actions]');
		const timing = content.querySelector('[data-detail-section="timing"]');
		const context = content.querySelector('[data-detail-section="context"]');
		const top = document.createElement('div');
		top.className = 'cnwsbooking-card-booking-top';
		top.dataset.cardMoved = 'top';
		let contactForm = false;
		Array.from(actions ? actions.children : []).forEach(function (section) {
			section.dataset.cardHome = 'actions';
			if ('reschedule' === section.dataset.actionKind && timing) {
				const heading = section.querySelector('h3');
				if (heading) {
					heading.textContent = strings.changeTime || heading.textContent;
				}
				timing.append(section);
			} else if ('form' === section.dataset.actionKind && context && /contact/.test((section.querySelector('input[name="action"]') || {}).value || '')) {
				// The module's own form for the booking's contact is the Edit customer of the Context section.
				context.append(section);
				contactForm = true;
			} else if ('post' === section.dataset.actionKind) {
				const heading = section.querySelector('h3');
				if (heading) {
					heading.hidden = true;
				}
				top.append(section);
			}
		});
		if (top.children.length) {
			content.prepend(top);
		}
		if (context && !contactForm) {
			const edit = document.createElement('button');
			edit.type = 'button';
			edit.className = 'button';
			edit.dataset.cardMoved = 'edit';
			edit.textContent = strings.editCustomer || '';
			edit.addEventListener('click', editCustomer);
			context.hidden = false;
			context.append(edit);
		}
	}

	function restoreBookingTab(drawer) {
		const actions = drawer.querySelector('[data-calendar-detail-actions]');
		drawer.querySelectorAll('[data-card-home="actions"]').forEach(function (section) {
			const heading = section.querySelector('h3');
			if (heading) {
				heading.hidden = false;
			}
			if (actions) {
				actions.append(section);
			}
		});
		drawer.querySelectorAll('[data-card-moved]').forEach(function (node) { node.remove(); });
	}

	function resetCard(drawer) {
		restoreBookingTab(drawer);
		const tabs = drawer.querySelector('[data-card-tabs]');
		const root = drawer.querySelector('[data-card-root]');
		drawer.classList.remove('is-card');
		if (tabs) {
			tabs.hidden = true;
		}
		if (root) {
			root.hidden = true;
			root.textContent = '';
		}
		const kicker = drawer.querySelector('header span');
		if (kicker && kicker.dataset.text) {
			kicker.textContent = kicker.dataset.text;
		}
	}

	function closeDrawer(drawer, backdrop) {
		resetCard(drawer);
		drawer.hidden = true;
		backdrop.hidden = true;
		document.body.classList.remove('cnwsbooking-calendar-drawer-open');
		if (returnFocus) {
			returnFocus.focus();
		}
	}

	async function openDrawer(eventButton, drawer, backdrop) {
		if (!eventButton.dataset.reservationId) {
			return;
		}
		returnFocus = eventButton;
		drawer.hidden = false;
		backdrop.hidden = false;
		document.body.classList.add('cnwsbooking-calendar-drawer-open');
		const loading = drawer.querySelector('[data-calendar-detail-loading]');
		const content = drawer.querySelector('[data-calendar-detail-content]');
		loading.hidden = false;
		loading.textContent = strings.loading || '';
		content.hidden = true;
		const kicker = drawer.querySelector('header span');
		if (kicker && !kicker.dataset.text) {
			kicker.dataset.text = kicker.textContent;
		}
		resetCard(drawer);
		drawer.querySelector('[data-calendar-drawer-close]').focus();

		const body = new URLSearchParams({
			action: config.action || '',
			nonce: config.nonce || '',
			entity_type: eventButton.dataset.entityType || '',
			reservation_id: eventButton.dataset.reservationId
		});
		try {
			const response = await fetch(config.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() });
			const payload = await response.json();
			if (!response.ok || !payload.success || !payload.data) {
				throw new Error('detail_failed');
			}
			renderDetail(drawer, payload.data);
			loading.hidden = true;
			content.hidden = false;
			showCard(drawer, payload.data);
		} catch (error) {
			loading.textContent = strings.error || '';
		}
	}

	function initializeDrawer(page) {
		const drawer = page.querySelector('[data-calendar-drawer]');
		const backdrop = page.querySelector('[data-calendar-drawer-backdrop]');
		if (!drawer || !backdrop) {
			return;
		}
		page.querySelectorAll('[data-calendar-event]').forEach(function (eventButton) {
			eventButton.addEventListener('click', function () { openDrawer(eventButton, drawer, backdrop); });
		});
		drawer.querySelector('[data-calendar-drawer-close]').addEventListener('click', function () { closeDrawer(drawer, backdrop); });
		backdrop.addEventListener('click', function () { closeDrawer(drawer, backdrop); });
		drawer.addEventListener('keydown', function (event) {
			if ('Escape' === event.key) {
				event.preventDefault();
				closeDrawer(drawer, backdrop);
				return;
			}
			if ('Tab' !== event.key) {
				return;
			}
			const focusable = Array.from(drawer.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')).filter(function (element) { return null !== element.offsetParent; });
			if (!focusable.length) {
				return;
			}
			const first = focusable[0];
			const last = focusable[focusable.length - 1];
			if (event.shiftKey && document.activeElement === first) {
				event.preventDefault();
				last.focus();
			} else if (!event.shiftKey && document.activeElement === last) {
				event.preventDefault();
				first.focus();
			}
		});
	}

	function initializeFilters(page) {
		const filters = page.querySelector('[data-calendar-filters]');
		if (!filters) {
			return;
		}
		const toggle = filters.querySelector('summary');
		const updateState = function () {
			toggle.setAttribute('aria-expanded', filters.open ? 'true' : 'false');
		};
		filters.addEventListener('toggle', updateState);
		filters.addEventListener('keydown', function (event) {
			if ('Escape' === event.key && filters.open) {
				event.preventDefault();
				filters.open = false;
				updateState();
				toggle.focus();
			}
		});
		updateState();
	}

	// Pixels per hour: one day is wide enough to read a short card; longer periods are a little narrower.
	function initializeScale(grid) {
		if ('time' !== grid.dataset.mode) {
			return;
		}
		const period = Number(grid.dataset.period || 1);
		const hours = (Number(grid.dataset.dayEnd || 1440) - Number(grid.dataset.dayStart || 0)) / 60;
		const perHour = 1 === period ? 160 : 110;
		const gap = parseFloat(getComputedStyle(grid).getPropertyValue('--cnwsbooking-day-gap')) || 0;
		grid.style.setProperty('--cnwsbooking-time-width', (perHour * hours * period + gap * (period - 1)) + 'px');
		grid.dataset.zoom = 'wide';
		positionItems(grid);
	}

	document.addEventListener('DOMContentLoaded', function () {
		document.querySelectorAll('.cnwsbooking-calendar-page').forEach(function (page) {
			const grid = page.querySelector('[data-calendar-grid]');
			if (grid) {
				positionItems(grid);
				initializeScale(grid);
				if (window.ResizeObserver) {
					new ResizeObserver(function () { positionItems(grid); }).observe(grid);
				}
				initializeGroups(grid);
				initializeSlotSelection(page, grid);
			}
			page.querySelectorAll('[data-calendar-submit]').forEach(function (control) {
				control.addEventListener('change', function () { control.form.submit(); });
			});
			initializeFilters(page);
			initializeDrawer(page);
		});
	});
}());
