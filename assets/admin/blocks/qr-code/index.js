(function (blocks, element, blockEditor, components, i18n, serverSideRender) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;
	var shared = window.localformBlocks;

	blocks.registerBlockType('localform/qr-code', {
		edit: function (props) {
			var attributes = props.attributes;
			var blockProps = blockEditor.useBlockProps();

			function formSelect(extra) {
				return el(
					components.SelectControl,
					Object.assign(
						{
							label: __('Form', 'localform'),
							value: attributes.formId,
							options: shared.formOptions(),
							onChange: function (value) {
								props.setAttributes({ formId: parseInt(value, 10) || 0 });
							},
						},
						extra || {}
					)
				);
			}

			var inspector = el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __('QR code', 'localform') },
					formSelect({
						help: __('The code links to that form’s own page.', 'localform'),
					}),
					el(components.RangeControl, {
						label: __('Size (pixels)', 'localform'),
						value: attributes.size,
						min: 96,
						max: 480,
						step: 4,
						onChange: function (value) {
							props.setAttributes({ size: parseInt(value, 10) || 180 });
						},
					}),
					el(components.ToggleControl, {
						label: __('Show the form title below the code', 'localform'),
						checked: !!attributes.showTitle,
						onChange: function (value) {
							props.setAttributes({ showTitle: !!value });
						},
					})
				)
			);

			if (!attributes.formId) {
				return el(
					'div',
					blockProps,
					inspector,
					el(
						components.Placeholder,
						{
							icon: 'camera',
							label: __('LocalForm QR Code', 'localform'),
							instructions: shared.emptyInstructions(
								__('Choose the form the code should link to.', 'localform')
							),
						},
						shared.forms().length ? formSelect({ label: null }) : null
					)
				);
			}

			return el(
				'div',
				blockProps,
				inspector,
				el(components.Disabled, null,
					el(serverSideRender, {
						block: 'localform/qr-code',
						attributes: {
							formId: attributes.formId,
							size: attributes.size,
							showTitle: !!attributes.showTitle,
						},
					})
				)
			);
		},

		save: function () {
			return null;
		},
	});
})(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.serverSideRender
);
