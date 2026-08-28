/**
 * Data and helpers shared by every LocalForm block editor script.
 *
 * The forms list is localized onto this handle (see LocalForm\Blocks), so the
 * per-block scripts declare it as a dependency and read it from here instead
 * of each one re-deriving the same select options.
 */
(function (i18n) {
	'use strict';

	var __ = i18n.__;

	function forms() {
		return (window.localform_block && window.localform_block.forms) || [];
	}

	window.localformBlocks = {
		forms: forms,

		/**
		 * Options for a form <select>, with a leading placeholder mapping to 0
		 * so "no form chosen yet" is representable.
		 */
		formOptions: function () {
			var options = [{ value: 0, label: __('Select a form…', 'localform') }];

			forms().forEach(function (form) {
				options.push({ value: form.id, label: form.title });
			});

			return options;
		},

		/**
		 * The instruction line for a block's empty Placeholder: either how to
		 * pick a form, or how to create the first one.
		 */
		emptyInstructions: function (chooseText) {
			return forms().length
				? chooseText
				: __('No forms found. Create one under LocalForm in the admin menu.', 'localform');
		},
	};
})(window.wp.i18n);
