(function (blocks, element, components, i18n) {
	'use strict';

	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType('localform/form', {
		title: 'LocalForm',
		description: __('Embed a LocalForm registration form.', 'localform'),
		icon: 'feedback',
		category: 'widgets',
		attributes: {
			formId: { type: 'number', default: 0 },
		},
		edit: function (props) {
			var forms = (window.localform_block && window.localform_block.forms) || [];
			var options = [{ value: 0, label: __('Select a form…', 'localform') }];

			forms.forEach(function (form) {
				options.push({ value: form.id, label: form.title });
			});

			return el(
				components.Placeholder,
				{
					icon: 'feedback',
					label: 'LocalForm',
					instructions: forms.length
						? __('Choose the form to embed. It is rendered on the published page.', 'localform')
						: __('No forms found. Create one under LocalForm in the admin menu.', 'localform'),
				},
				forms.length
					? el(components.SelectControl, {
						value: props.attributes.formId,
						options: options,
						onChange: function (value) {
							props.setAttributes({ formId: parseInt(value, 10) || 0 });
						},
					})
					: null
			);
		},
		save: function () {
			return null;
		},
	});
})(window.wp.blocks, window.wp.element, window.wp.components, window.wp.i18n);
