(function () {
	'use strict';

	const strings = window.CNWSBookingAvailability || {};

	function minutes(value, isEnd) {
		if (!/^\d{2}:\d{2}$/.test(value || '')) {
			return null;
		}
		const parts = value.split(':');
		const total = (parseInt(parts[0], 10) * 60) + parseInt(parts[1], 10);
		return isEnd && 0 === total ? 1440 : total;
	}

	function syncDay(day) {
		const open = day.querySelector('[data-av-open]');
		day.classList.toggle('is-closed', !open.checked);
	}

	function addRange(day, start, end) {
		const week = day.closest('[data-av-week]');
		const template = week.querySelector(':scope > template[data-av-range-template]');
		const index = parseInt(day.dataset.avNext || '1', 10);
		day.dataset.avNext = String(index + 1);
		const html = template.innerHTML.split('__NAME__').join(day.dataset.avName + '[ranges][' + index + ']');
		const holder = document.createElement('div');
		holder.innerHTML = html.trim();
		const range = holder.firstElementChild;
		if (start) {
			range.querySelector('[data-av-start]').value = start;
		}
		if (end) {
			range.querySelector('[data-av-end]').value = end;
		}
		day.querySelector('[data-av-ranges] > [data-av-add-range]').before(range);
		return range;
	}

	function ranges(day) {
		return Array.prototype.map.call(day.querySelectorAll(':scope [data-av-ranges] > [data-av-range]'), function (range) {
			return { start: range.querySelector('[data-av-start]').value, end: range.querySelector('[data-av-end]').value };
		});
	}

	function copyDay(source, target) {
		target.querySelector('[data-av-open]').checked = source.querySelector('[data-av-open]').checked;
		target.querySelectorAll(':scope [data-av-ranges] > [data-av-range]').forEach(function (range) {
			range.remove();
		});
		ranges(source).forEach(function (range) {
			addRange(target, range.start, range.end);
		});
		syncDay(target);
	}

	function days(week) {
		return week.querySelectorAll(':scope > [data-av-day]');
	}

	function syncRecurrence(form) {
		const select = form.querySelector('[data-av-recurrence]');
		if (!select) {
			return;
		}
		const fortnightly = 'fortnightly' === select.value;
		form.querySelectorAll('[data-av-fortnightly]').forEach(function (element) {
			element.hidden = !fortnightly;
		});
	}

	function periodTitle(period) {
		const label = period.querySelector('[data-av-period-label]');
		const title = period.querySelector('[data-av-period-title]');
		if (label && title && label.value.trim()) {
			title.textContent = label.value.trim();
		}
	}

	function validate(form) {
		let message = '';
		let focus = null;
		form.querySelectorAll('[data-av-range]').forEach(function (range) {
			range.classList.remove('is-invalid');
		});
		form.querySelectorAll('[data-av-day]').forEach(function (day) {
			if (message || day.closest('template') || !day.querySelector('[data-av-open]').checked) {
				return;
			}
			const list = [];
			day.querySelectorAll(':scope [data-av-ranges] > [data-av-range]').forEach(function (range) {
				const start = minutes(range.querySelector('[data-av-start]').value, false);
				const end = minutes(range.querySelector('[data-av-end]').value, true);
				if (null === start && null === end) {
					return;
				}
				if (message) {
					return;
				}
				if (null === start || null === end || end <= start) {
					message = strings.invalidTime || '';
					focus = range;
					return;
				}
				list.push({ start: start, end: end, element: range });
			});
			list.sort(function (left, right) {
				return left.start - right.start;
			});
			for (let index = 1; !message && index < list.length; index++) {
				if (list[index].start < list[index - 1].end) {
					message = strings.overlap || '';
					focus = list[index].element;
				}
			}
		});
		if (!message) {
			const periods = [];
			form.querySelectorAll('[data-av-period]').forEach(function (period) {
				if (message || period.closest('template')) {
					return;
				}
				const from = period.querySelector('[data-av-period-from]').value;
				const to = period.querySelector('[data-av-period-to]').value;
				if (!from || !to || to < from) {
					message = strings.invalidPeriod || '';
					focus = period;
					return;
				}
				periods.push({ from: from, to: to, element: period });
			});
			periods.sort(function (left, right) {
				return left.from < right.from ? -1 : 1;
			});
			for (let index = 1; !message && index < periods.length; index++) {
				if (periods[index].from <= periods[index - 1].to) {
					message = strings.invalidPeriod || '';
					focus = periods[index].element;
				}
			}
		}
		const error = form.querySelector('[data-av-error]');
		if (error) {
			error.textContent = message;
			error.hidden = !message;
		}
		if (focus) {
			const details = focus.closest('details');
			if (details) {
				details.open = true;
			}
			focus.classList.add('is-invalid');
			const field = focus.querySelector('input');
			if (field) {
				field.focus();
			}
		}
		return !message;
	}

	document.addEventListener('click', function (event) {
		const add = event.target.closest('[data-av-add-range]');
		if (add) {
			const day = add.closest('[data-av-day]');
			day.querySelector('[data-av-open]').checked = true;
			syncDay(day);
			addRange(day, '', '').querySelector('[data-av-start]').focus();
			return;
		}
		const remove = event.target.closest('[data-av-remove-range]');
		if (remove) {
			const day = remove.closest('[data-av-day]');
			remove.closest('[data-av-range]').remove();
			if (0 === ranges(day).length) {
				day.querySelector('[data-av-open]').checked = false;
				addRange(day, '09:00', '17:00');
				syncDay(day);
			}
			return;
		}
		const monday = event.target.closest('[data-av-copy-monday]');
		if (monday) {
			const list = days(monday.closest('[data-av-week]'));
			for (let index = 1; index < 5 && index < list.length; index++) {
				copyDay(list[0], list[index]);
			}
			return;
		}
		const copyWeek = event.target.closest('[data-av-copy-week]');
		if (copyWeek) {
			const form = copyWeek.closest('form');
			const source = days(form.querySelector('[data-av-week-id="week-1"]'));
			const target = days(form.querySelector('[data-av-week-id="week-2"]'));
			source.forEach(function (day, index) {
				copyDay(day, target[index]);
			});
			const select = form.querySelector('[data-av-recurrence]');
			select.value = 'fortnightly';
			syncRecurrence(form);
			return;
		}
		const addPeriod = event.target.closest('[data-av-add-period]');
		if (addPeriod) {
			const fieldset = addPeriod.closest('[data-av-periods]');
			const template = fieldset.querySelector(':scope > template[data-av-period-template]');
			const holder = document.createElement('div');
			holder.innerHTML = template.innerHTML.split('__PERIOD__').join('n' + Date.now()).trim();
			const period = holder.firstElementChild;
			fieldset.querySelector('[data-av-period-list]').appendChild(period);
			period.querySelectorAll('[data-av-day]').forEach(syncDay);
			period.querySelector('[data-av-period-label]').focus();
			return;
		}
		const removePeriod = event.target.closest('[data-av-remove-period]');
		if (removePeriod && (!strings.confirmPeriod || window.confirm(strings.confirmPeriod))) {
			removePeriod.closest('[data-av-period]').remove();
		}
	});

	document.addEventListener('change', function (event) {
		if (event.target.matches('[data-av-open]')) {
			syncDay(event.target.closest('[data-av-day]'));
		} else if (event.target.matches('[data-av-recurrence]')) {
			syncRecurrence(event.target.closest('form'));
		} else if (event.target.matches('[data-av-whole-day]')) {
			event.target.closest('form').querySelectorAll('[data-av-partial]').forEach(function (field) {
				field.hidden = event.target.checked;
			});
		} else if (event.target.matches('[data-av-autosubmit]')) {
			event.target.form.submit();
		}
	});

	document.addEventListener('input', function (event) {
		if (event.target.matches('[data-av-period-label]')) {
			periodTitle(event.target.closest('[data-av-period]'));
		}
	});

	document.addEventListener('submit', function (event) {
		const form = event.target;
		if (form.matches('[data-av-form]') && !validate(form)) {
			event.preventDefault();
		} else if (form.matches('[data-av-confirm]') && strings.confirmRemove && !window.confirm(strings.confirmRemove)) {
			event.preventDefault();
		} else if (form.matches('[data-av-confirm-follow]') && strings.confirmFollow && !window.confirm(strings.confirmFollow)) {
			event.preventDefault();
		}
	});
}());
