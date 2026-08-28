(function (blocks, element, blockEditor, components, i18n, serverSideRender) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;
	var shared = window.localformBlocks;

	blocks.registerBlockType('localform/form', {
		edit: function (props) {
			var formId = props.attributes.formId;
			var blockProps = blockEditor.useBlockProps();

			function selectControl(extra) {
				return el(
					components.SelectControl,
					Object.assign(
						{
							label: __('Form', 'localform'),
							value: formId,
							options: shared.formOptions(),
							onChange: function (value) {
								props.setAttributes({ formId: parseInt(value, 10) || 0 });
							},
						},
						extra || {}
					)
				);
			}

			// The sidebar copy of the picker is what an editor reaches for once
			// a form is chosen and the placeholder is gone.
			var inspector = el(
				blockEditor.InspectorControls,
				null,
				el(
					components.PanelBody,
					{ title: __('Form', 'localform') },
					selectControl({
						help: __('The form is rendered on the published page.', 'localform'),
					})
				)
			);

			if (!formId) {
				return el(
					'div',
					blockProps,
					inspector,
					el(
						components.Placeholder,
						{
							icon: 'feedback',
							label: 'LocalForm',
							instructions: shared.emptyInstructions(
								__('Choose the form to embed. It is rendered on the published page.', 'localform')
							),
						},
						shared.forms().length ? selectControl({ label: null }) : null
					)
				);
			}

			// Rendered server-side so the canvas shows the real form - the same
			// markup the shortcode and the published page produce - rather than
			// a stand-in that drifts from it.
			return el(
				'div',
				blockProps,
				inspector,
				el(components.Disabled, null,
					el(serverSideRender, {
						block: 'localform/form',
						attributes: { formId: formId },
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
