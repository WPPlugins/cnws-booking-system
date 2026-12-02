/* Editor preview of the booking form block: the first step with the site's real services, drawn by the server. */
(function (blocks, element, blockEditor, serverSideRender) {
	'use strict';

	blocks.registerBlockType('cnwsbooking/booking-form', {
		edit: function (props) {
			return element.createElement(
				'div',
				blockEditor.useBlockProps(),
				element.createElement(serverSideRender, {
					block: 'cnwsbooking/booking-form',
					attributes: props.attributes,
					urlQueryArgs: { cnwsbooking_preview: 1 }
				})
			);
		},
		save: function () {
			return null;
		}
	});
}(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.serverSideRender));
