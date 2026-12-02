/* Online booking setup page: colour pickers and delete confirmations. */
(function () {
	'use strict';

	document.addEventListener('DOMContentLoaded', function () {
		if (window.jQuery && window.jQuery.fn.wpColorPicker) {
			window.jQuery('.cnwsbooking-color').wpColorPicker();
		}
		document.querySelectorAll('form[data-cnwsbooking-confirm]').forEach(function (form) {
			form.addEventListener('submit', function (event) {
				if (!window.confirm(form.getAttribute('data-cnwsbooking-confirm'))) {
					event.preventDefault();
				}
			});
		});
	});
}());
