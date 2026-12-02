/* Editor for the booking search bar: layout and button text in the sidebar, the bar itself rendered by the server. */
(function (blocks, element, blockEditor, components, i18n, serverSideRender) {
	'use strict';

	const __ = i18n.__;
	const el = element.createElement;

	blocks.registerBlockType('cnwsbooking/booking-search', {
		edit: function (props) {
			const attributes = props.attributes;
			return el('div', blockEditor.useBlockProps(), [
				el(blockEditor.InspectorControls, { key: 'controls' },
					el(components.PanelBody, { title: __('Search bar', 'cnws-booking-system') }, [
						el(components.SelectControl, {
							key: 'layout',
							label: __('Layout', 'cnws-booking-system'),
							value: attributes.layout,
							// Core's two layouts plus those a module adds, as the server lists them.
							options: (window.cnwsbookingSearchLayouts && window.cnwsbookingSearchLayouts.options) || [
								{ value: 'bar', label: __('Bar: service, date and button', 'cnws-booking-system') },
								{ value: 'compact', label: __('Compact: service and button', 'cnws-booking-system') }
							],
							onChange: function (value) { props.setAttributes({ layout: value }); }
						}),
						el(components.TextControl, {
							key: 'button',
							label: __('Button text', 'cnws-booking-system'),
							help: __('Leave empty for Find a time.', 'cnws-booking-system'),
							value: attributes.button,
							onChange: function (value) { props.setAttributes({ button: value }); }
						})
					])
				),
				el(serverSideRender, { key: 'preview', block: 'cnwsbooking/booking-search', attributes: attributes })
			]);
		},
		save: function () {
			return null;
		}
	});
}(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n, window.wp.serverSideRender));
