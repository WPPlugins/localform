<?php
namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin {

	/**
	 * The public documentation, linked from the menu rather than rendered.
	 *
	 * A plain link and nothing else: WordPress prints the anchor, the browser
	 * requests docs.localform.dev only once someone clicks it, and no visit to
	 * an admin screen is reported anywhere. The same rule the Pro page keeps
	 * about not hot-linking its screenshots - guideline 7 is about what the
	 * plugin fetches, not about what it links to.
	 *
	 * No campaign parameters on the end. They are allowed, but we own both
	 * ends of this link and the referrer already says where it came from.
	 *
	 * No trailing slash either, and that one is load-bearing: `add_submenu_page`
	 * puts every slug through `plugin_basename()`, which trims slashes off both
	 * ends. Written with one, the menu would link to an address this constant no
	 * longer matches, and the script below would quietly stop finding it.
	 */
	public const DOCS_URL = 'https://docs.localform.dev';

	/**
	 * Remembers that this user has been shown where the Design panel went.
	 *
	 * Per user rather than per site: the move is a surprise to whoever knew
	 * the old popover, and each of them meets it on their own first visit.
	 */
	public const DESIGN_HINT_META = 'localform_design_tab_hint_dismissed';

	public static function init(): void {
		add_action( 'admin_menu', [ self::class, 'register_menus' ] );
		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue_assets' ] );
		add_action( 'admin_post_localform_save_form', [ self::class, 'save_form' ] );
		add_action( 'admin_post_localform_copy_form', [ self::class, 'copy_form' ] );
		add_action( 'admin_post_localform_delete_form', [ self::class, 'delete_form' ] );
		add_action( 'admin_post_localform_delete_submission', [ self::class, 'delete_submission' ] );
		add_action( 'admin_post_localform_export_submissions', [ self::class, 'export_submissions' ] );
		add_action( 'admin_post_localform_export_backup', [ self::class, 'export_backup' ] );
		add_action( 'admin_post_localform_import_backup', [ self::class, 'import_backup' ] );
		add_action( 'admin_post_localform_toggle_accepting', [ self::class, 'toggle_accepting' ] );
		add_action( 'admin_post_localform_send_test_email', [ self::class, 'send_test_email' ] );
		add_action( 'admin_post_localform_dismiss_email_failure', [ self::class, 'dismiss_email_failure' ] );
		add_action( 'admin_post_localform_clear_spam_log', [ self::class, 'clear_spam_log' ] );
		add_action( 'wp_ajax_localform_preview_form', [ self::class, 'preview_form' ] );
		add_action( 'wp_ajax_localform_dismiss_design_hint', [ self::class, 'dismiss_design_hint' ] );
		add_action( 'admin_notices', [ self::class, 'render_email_failure_notice' ] );
		add_action( 'admin_footer', [ self::class, 'print_docs_link_script' ] );
	}

	public static function register_menus(): void {
		// Responses that arrived since this user last looked, drawn the way
		// WordPress draws pending comments. The only thing in the admin that
		// says a published form is being answered.
		$new = Unread::total();

		add_menu_page(
			__( 'LocalForm', 'localform' ),
			Unread::menu_bubble( __( 'LocalForm', 'localform' ), $new ),
			Capabilities::VIEW_RESPONSES,
			'localform',
			[ self::class, 'render_forms_page' ],
			'dashicons-feedback',
			30
		);

		add_submenu_page(
			'localform',
			__( 'Forms', 'localform' ),
			__( 'Forms', 'localform' ),
			Capabilities::VIEW_RESPONSES,
			'localform',
			[ self::class, 'render_forms_page' ]
		);

		add_submenu_page(
			'localform',
			__( 'Add New Form', 'localform' ),
			__( 'Add New', 'localform' ),
			Capabilities::MANAGE,
			'localform-edit',
			[ self::class, 'render_edit_page' ]
		);

		// Beside Add New, because it is the other way of starting a form:
		// somebody arriving with forms already built elsewhere is at the same
		// point in the same job as somebody about to build one.
		Import_Page::register_menu();

		add_submenu_page(
			'localform',
			__( 'Responses', 'localform' ),
			Unread::menu_bubble( __( 'Responses', 'localform' ), $new ),
			Capabilities::VIEW_RESPONSES,
			'localform-submissions',
			[ self::class, 'render_submissions_page' ]
		);

		add_submenu_page(
			'localform',
			__( 'Settings', 'localform' ),
			__( 'Settings', 'localform' ),
			Capabilities::MANAGE,
			'localform-settings',
			[ self::class, 'render_settings_page' ]
		);

		// A full URL in place of a slug: WordPress links it straight out
		// instead of looking for a screen to render. Registered here rather
		// than later so the Pro page, which hooks `admin_menu` at 20, keeps
		// the bottom of the menu.
		//
		// `VIEW_RESPONSES` rather than `MANAGE`, so the item does not vanish
		// for the coordinator who only reads registrations - the person most
		// likely to need the manual.
		add_submenu_page(
			'localform',
			__( 'Documentation', 'localform' ),
			__( 'Documentation', 'localform' ) . '<span class="screen-reader-text"> ' . __( '(opens in a new tab)', 'localform' ) . '</span>',
			Capabilities::VIEW_RESPONSES,
			self::DOCS_URL
		);
	}

	/**
	 * Sends the Documentation link to a new tab.
	 *
	 * Core builds that anchor itself and offers no filter for its attributes,
	 * so the `target` is set afterwards. Worth the few lines: the link leaves
	 * WordPress altogether, and someone half-way through building a form
	 * should not lose the screen they were on to read how a field works.
	 *
	 * The href is matched rather than the text, which changes with the
	 * language, and the whole thing is skipped for anyone whose menu has no
	 * LocalForm in it.
	 */
	public static function print_docs_link_script(): void {
		if ( ! current_user_can( Capabilities::VIEW_RESPONSES ) ) {
			return;
		}
		?>
		<script>
		( function () {
			var url  = <?php echo wp_json_encode( self::DOCS_URL ); ?>;
			var link = document.querySelector( '#adminmenu a[href="' + url + '"]' );

			if ( link ) {
				link.target = '_blank';
				link.rel    = 'noopener noreferrer';
			}
		}() );
		</script>
		<?php
	}

	public static function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, 'localform' ) ) {
			return;
		}

		// Registers wp.media so the form builder can pick images from the library.
		wp_enqueue_media();

		wp_enqueue_style(
			'localform-admin',
			LOCALFORM_PLUGIN_URL . 'assets/admin/admin.css',
			[],
			LOCALFORM_VERSION
		);

		self::enqueue_builder_canvas_style();

		// Turns every textarea marked data-richtext into a small formatting
		// editor. Loaded before the builder and standing on its own: it finds
		// the fields the builder adds later through a MutationObserver, so
		// admin.js - and an add-on rendering its own row - needs to know
		// nothing about it.
		wp_enqueue_script(
			'localform-richtext',
			LOCALFORM_PLUGIN_URL . 'assets/admin/richtext.js',
			[],
			LOCALFORM_VERSION,
			true
		);

		wp_localize_script(
			'localform-richtext',
			'localform_richtext',
			[
				'strings' => [
					'toolbar'          => __( 'Formatting', 'localform' ),
					'bold'             => __( 'Bold', 'localform' ),
					'italic'           => __( 'Italic', 'localform' ),
					'link'             => __( 'Link', 'localform' ),
					'bullet_list'      => __( 'Bulleted list', 'localform' ),
					'numbered_list'    => __( 'Numbered list', 'localform' ),
					'clear_formatting' => __( 'Clear formatting', 'localform' ),
					'link_url'         => __( 'Link URL', 'localform' ),
					'link_placeholder' => __( 'https://example.com', 'localform' ),
					'link_apply'       => __( 'Apply', 'localform' ),
					'link_scheme'      => __( 'Links can only point at http, https, mailto or tel addresses.', 'localform' ),
					'link_remove'      => __( 'Remove', 'localform' ),
				],
			]
		);

		wp_enqueue_script(
			'localform-admin',
			LOCALFORM_PLUGIN_URL . 'assets/admin/admin.js',
			[ 'jquery', 'jquery-ui-sortable', 'localform-richtext' ],
			LOCALFORM_VERSION,
			true
		);

		// The preview posts the builder's own form element, so it needs nothing
		// from admin.js beyond that element existing - but it is loaded after
		// it anyway, so a preview can never be opened on a builder that has not
		// finished wiring itself up.
		wp_enqueue_script(
			'localform-preview',
			LOCALFORM_PLUGIN_URL . 'assets/admin/preview.js',
			[ 'jquery', 'localform-admin' ],
			LOCALFORM_VERSION,
			true
		);

		wp_localize_script(
			'localform-preview',
			'localform_preview',
			[
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'action'   => 'localform_preview_form',
				'nonce'    => wp_create_nonce( 'localform_preview_form' ),
				'strings'  => [
					'loading' => __( 'Building the preview...', 'localform' ),
					'error'   => __( 'The preview could not be built. Save the form and try again.', 'localform' ),
				],
			]
		);

		// Loaded after localform-admin so the diagram can reuse the icons the
		// builder's type picker renders, and after its localized strings.
		wp_enqueue_script(
			'localform-diagram',
			LOCALFORM_PLUGIN_URL . 'assets/admin/diagram.js',
			[ 'jquery', 'localform-admin' ],
			LOCALFORM_VERSION,
			true
		);

		wp_localize_script(
			'localform-admin',
			'localform_admin',
			[
				'strings'           => [
					'required'            => __( 'Required', 'localform' ),
					'add_option'          => __( 'Add option', 'localform' ),
					'key'                 => __( 'Key', 'localform' ),
					'value'               => __( 'Value', 'localform' ),
					'field_settings'      => __( 'Field settings', 'localform' ),
					'show_field_name'     => __( 'Show field name', 'localform' ),
					'options'             => __( 'Options', 'localform' ),
					'option'              => __( 'Option', 'localform' ),
					'question'            => __( 'Question', 'localform' ),
					'new_question'        => __( 'New question', 'localform' ),
					'field_name'          => __( 'Field name (used in database)', 'localform' ),
					'placeholder_text'    => __( 'Placeholder text', 'localform' ),
					'drag_to_reorder'     => __( 'Drag to reorder', 'localform' ),
					'delete_question'     => __( 'Delete question', 'localform' ),
					'heading_optional'    => __( 'Heading (optional)', 'localform' ),
					'content_placeholder' => __( 'Write your text here…', 'localform' ),
					'consent_placeholder' => __( 'I agree that my answers are stored on this site.', 'localform' ),
					'section_title'       => __( 'Section title', 'localform' ),
					'select_images'       => __( 'Select Images', 'localform' ),
					'select_background'   => __( 'Select Background Image', 'localform' ),
					'select_cover'        => __( 'Select Cover Photo', 'localform' ),
					'select_logo'         => __( 'Select Logo', 'localform' ),
					'remove_image'        => __( 'Remove image', 'localform' ),
					'remove_tag'          => __( 'Remove tag', 'localform' ),
					'rating_scale'        => __( 'Rating scale', 'localform' ),
					// Headings over the form builder's settings section menu.
					'settings_group_form'     => __( 'Form', 'localform' ),
					'settings_group_event'    => __( 'Event & booking', 'localform' ),
					'settings_group_responses' => __( 'Responses', 'localform' ),
					'settings_group_more'     => __( 'More', 'localform' ),
					// The filter box over that menu, and the line it shows when
					// nothing on the tab matches what was typed.
					'settings_filter'         => __( 'Filter settings', 'localform' ),
					'settings_filter_none'    => __( 'Nothing on this tab matches that.', 'localform' ),
					// The summary beside each card's heading: what that card is
					// currently set to, so the state of a form can be read down
					// the page instead of opened card by card. Kept short - it
					// shares a line with the heading and is clipped, not wrapped.
					'summary_on'              => __( 'On', 'localform' ),
					'summary_off'             => __( 'Off', 'localform' ),
					'summary_theme_style'     => __( 'Site theme', 'localform' ),
					'summary_fullscreen'      => __( 'Fullscreen', 'localform' ),
					'summary_event_card_on'   => __( 'event card shown', 'localform' ),
					'summary_event_card_off'  => __( 'event card hidden', 'localform' ),
					'summary_light_mode'      => __( 'light mode', 'localform' ),
					'summary_no_date'         => __( 'No date set', 'localform' ),
					'summary_closed'          => __( 'Closed to responses', 'localform' ),
					'summary_open'            => __( 'Open, no limit', 'localform' ),
					/* translators: %s: the maximum number of registrations. */
					'summary_max'             => __( 'Max %s', 'localform' ),
					/* translators: %s: the date registration closes, e.g. "12 Mar". */
					'summary_closes'          => __( 'closes %s', 'localform' ),
					'summary_no_emails'       => __( 'No emails sent', 'localform' ),
					'summary_confirmation_on' => __( 'Confirmation on', 'localform' ),
					'summary_admin_on'        => __( 'admin notified', 'localform' ),
					'summary_own_spam'        => __( 'Own settings', 'localform' ),
					'summary_site_spam'       => __( 'Following the site settings', 'localform' ),
					/* translators: %s: the pass mark as a percentage, e.g. "60". */
					'summary_pass_mark'       => __( 'Pass mark %s%%', 'localform' ),
					'summary_graded'          => __( 'Graded, no pass mark', 'localform' ),
					'summary_none'            => __( 'None', 'localform' ),
					'summary_one_pair'        => __( '1 pair', 'localform' ),
					/* translators: %d: the number of custom field key-value pairs, always two or more. */
					'summary_n_pairs'         => __( '%d pairs', 'localform' ),
					'max_length'          => __( 'Maximum length', 'localform' ),
					'max_length_default'  => __( 'Default', 'localform' ),
					'max_length_help'     => __( 'Characters. Leave empty for the default for this field type.', 'localform' ),
					'rating_style'        => __( 'Rating style', 'localform' ),
					'search_types'        => __( 'Search types', 'localform' ),
					'no_matching_types'   => __( 'No matching types', 'localform' ),
					'rating_style_numbers' => __( 'Numbers', 'localform' ),
					'rating_style_stars'  => __( 'Stars', 'localform' ),
					'rating_style_nps'    => __( 'Net Promoter Score', 'localform' ),
					'require_both_dates'  => __( 'Require both start and end date', 'localform' ),
					'likert_statements'   => __( 'Statements', 'localform' ),
					'likert_statement'    => __( 'Statement', 'localform' ),
					'likert_add_statement' => __( 'Add statement', 'localform' ),
					'likert_scale'        => __( 'Scale', 'localform' ),
					'likert_custom'       => __( 'Custom', 'localform' ),
					/* translators: %d: number of points on a Likert scale. */
					'likert_points'       => __( '%d points', 'localform' ),
					'likert_points_label' => __( 'Points on the scale', 'localform' ),
					'likert_na'           => __( 'Offer a "Not applicable" column', 'localform' ),
					'matrix_require_all'  => __( 'Require an answer to every statement', 'localform' ),
					'likert_scales'       => array_map(
						fn( $preset ) => (string) $preset['label'],
						Likert::presets()
					),
					'likert_widths'       => Likert::preset_widths(),
					/*
					 * The wording of every preset, at every width. The builder
					 * draws the grid's column headings from this, so choosing a
					 * scale shows the question the visitor will answer rather
					 * than only naming it - which means the labels have to be
					 * on the page, translated, before anything is picked.
					 */
					'likert_scale_labels' => array_map(
						fn( $preset ) => $preset['scales'],
						Likert::presets()
					),
					'likert_column'       => __( 'Column label', 'localform' ),
					'likert_add_column'   => __( 'Add column', 'localform' ),
					'likert_remove_column' => __( 'Remove column', 'localform' ),
					'likert_na_column'    => __( 'Not applicable', 'localform' ),
					'matrix_items'        => __( 'Items', 'localform' ),
					'matrix_item'         => __( 'Item', 'localform' ),
					'matrix_add_item'     => __( 'Add item', 'localform' ),
					'matrix_require_all_items' => __( 'Require an answer to every item', 'localform' ),
					'matrix_no_statements' => __( 'Add a statement, or this question is left off the form.', 'localform' ),
					'matrix_no_items'     => __( 'Add an item, or this question is left off the form.', 'localform' ),
					'allocation_total'    => __( 'Total to share out', 'localform' ),
					'allocation_unit'     => __( 'Unit (optional)', 'localform' ),
					'correct_answer'      => __( 'Correct answer', 'localform' ),
					'answer_key'          => __( 'Answer key', 'localform' ),
					'quiz_points'         => __( 'Points', 'localform' ),
					'quiz_feedback'       => __( 'Explanation shown with the result (optional)', 'localform' ),
					'quiz_accepted'       => __( 'Accepted answers, one per line', 'localform' ),
					'quiz_hint_radio'     => __( 'Tick the option that is correct. Ticking several accepts any of them.', 'localform' ),
					'quiz_hint_checkbox'  => __( 'Tick every option that has to be selected. An answer counts only when it matches the full set.', 'localform' ),
					'quiz_hint_number'    => __( 'Compared as numbers, so 7 and 7.0 are the same answer. Leave empty to ask the question without marking it.', 'localform' ),
					'quiz_hint_text'      => __( 'Compared without regard for capitals or surrounding spaces. Leave empty to ask the question without marking it.', 'localform' ),
					'quiz_gradable_types' => array_values( array_filter( Form::allowed_field_types(), [ Quiz::class, 'is_gradable_type' ] ) ),
					'field_types'         => array_combine(
						Form::allowed_field_types(),
						array_map( __NAMESPACE__ . '\\localform_admin_field_label', Form::allowed_field_types() )
					),
					'published'           => __( 'Published', 'localform' ),
					'draft'               => __( 'Draft', 'localform' ),
					'copied'              => __( 'Copied!', 'localform' ),
					// Diagram view. %d is filled in by diagram.js rather than
					// sprintf(), so the placeholder has to survive translation.
					'diagram_start'       => __( 'Start', 'localform' ),
					'diagram_untitled_section' => __( 'Untitled section', 'localform' ),
					'diagram_untitled'    => __( 'Untitled question', 'localform' ),
					'diagram_one_question' => __( '1 question', 'localform' ),
					/* translators: %d: number of questions in a section. */
					'diagram_n_questions' => __( '%d questions', 'localform' ),
					'diagram_open_question' => __( 'Open in the builder', 'localform' ),
					'diagram_empty_section' => __( 'No questions yet.', 'localform' ),
					'diagram_empty'       => __( 'Add a question to see the diagram of your form.', 'localform' ),
				],
				'fonts'             => Fonts::for_script(),
				'ajax_url'          => admin_url( 'admin-ajax.php' ),
				// Dismissing the "Design has moved" pointer. Its own nonce:
				// it writes user meta, and the preview's nonce covers a read.
				'design_hint_nonce' => wp_create_nonce( 'localform_dismiss_design_hint' ),
			]
		);
	}

	/**
	 * Attach the builder canvas's color scheme and font to the admin
	 * stylesheet, and enqueue the selected font's bundled webfont.
	 *
	 * The canvas mirrors the published form, so it reuses the same CSS the
	 * frontend generates - just scoped to the builder preview element.
	 */
	private static function enqueue_builder_canvas_style(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.
		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;
		$form    = $form_id ? Form::get( $form_id ) : null;

		// A brand-new form has nothing saved yet; render the canvas with the
		// site-wide defaults so it does not flash unstyled.
		if ( ! $form ) {
			$form = (object) [
				'id'             => 0,
				'style_settings' => [],
			];
		}

		$style_settings = (array) ( $form->style_settings ?? [] );
		Fonts::enqueue( Frontend::typography( $style_settings, 'font_family' ) );

		wp_add_inline_style(
			'localform-admin',
			// No derived palette here: the builder's own controls inside the
			// canvas are drawn with these same custom properties. See form_css().
			Frontend::form_css( $form, '.localform-builder-canvas', false )
		);
	}

	/**
	 * The "start from a template" row above the forms list.
	 *
	 * Always collapsed, because the list is behind it. A site with no forms at
	 * all never reaches this: it gets render_first_run_page(), where the same
	 * templates are the screen rather than a disclosure above it.
	 */
	private static function render_template_picker(): void {
		$templates = Templates::all();
		if ( empty( $templates ) ) {
			return;
		}
		?>
		<details class="localform-template-picker">
			<summary><?php esc_html_e( 'Start from a template', 'localform' ); ?></summary>
			<p class="description"><?php esc_html_e( 'Opens the builder with the questions already filled in. Nothing is saved until you hit Save, and every question stays editable.', 'localform' ); ?></p>
			<p class="description">
				<?php esc_html_e( 'Already built the form somewhere else?', 'localform' ); ?>
				<a href="<?php echo esc_url( Import_Page::url() ); ?>"><?php esc_html_e( 'Import it from Contact Form 7, WPForms or Google Forms.', 'localform' ); ?></a>
			</p>
			<div class="localform-template-cards">
				<?php foreach ( $templates as $slug => $template ) : ?>
					<a class="localform-template-card" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit&template=' . rawurlencode( (string) $slug ) ) ); ?>">
						<strong><?php echo esc_html( (string) $template['label'] ); ?></strong>
						<span><?php echo esc_html( (string) $template['description'] ); ?></span>
					</a>
				<?php endforeach; ?>
				<a class="localform-template-card localform-template-card--blank" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit' ) ); ?>">
					<strong><?php esc_html_e( 'Blank form', 'localform' ); ?></strong>
					<span><?php esc_html_e( 'Start with nothing and add your own questions.', 'localform' ); ?></span>
				</a>
			</div>
		</details>
		<?php
	}

	/**
	 * What a site with no forms at all sees in place of the list.
	 *
	 * The list is the wrong shape for this moment: six column headings
	 * describing things there is nothing to put in, wrapping the single row
	 * that says so, under a disclosure the reader has to open before the
	 * screen offers them anything. Here the templates are the screen. The
	 * table comes back with the first form and never looks like this again.
	 */
	private static function render_first_run_page(): void {
		?>
		<div class="wrap localform-admin-page localform-first-run">
			<?php self::render_brand_strip(); ?>
			<h1><?php esc_html_e( 'Create your first form', 'localform' ); ?></h1>
			<p class="localform-first-run-lead">
				<?php esc_html_e( 'Pick a starting point below. It opens the builder with the questions already written, and every one of them stays yours to rename, reorder or delete. Nothing is saved until you press Save.', 'localform' ); ?>
			</p>
			<div class="localform-template-cards">
				<?php foreach ( Templates::all() as $slug => $template ) : ?>
					<a class="localform-template-card" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit&template=' . rawurlencode( (string) $slug ) ) ); ?>">
						<strong><?php echo esc_html( (string) $template['label'] ); ?></strong>
						<span><?php echo esc_html( (string) $template['description'] ); ?></span>
					</a>
				<?php endforeach; ?>
				<a class="localform-template-card localform-template-card--blank" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit' ) ); ?>">
					<strong><?php esc_html_e( 'Blank form', 'localform' ); ?></strong>
					<span><?php esc_html_e( 'Start with nothing and add your own questions.', 'localform' ); ?></span>
				</a>
			</div>
			<p class="localform-first-run-footer">
				<?php
				printf(
					/* translators: %s: link to the documentation, already wrapped in an anchor. */
					esc_html__( 'Saving a form publishes it at a link you can send to anyone, and its answers stay on this site. %s', 'localform' ),
					sprintf(
						'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
						esc_url( self::DOCS_URL ),
						esc_html__( 'Read the documentation', 'localform' )
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	public static function render_forms_page(): void {
		$forms      = Form::all();
		$counts     = Submission::counts_by_form();
		$new_counts = Unread::counts();
		// Someone who may only read responses reaches this screen too - it is
		// how they find the form whose responses they want. They get the list
		// and nothing that would change it.
		$can_manage = Capabilities::can_manage();
		$all_tags   = Form::all_tags();
		$active_tag = isset( $_GET['tag'] ) ? sanitize_text_field( wp_unslash( $_GET['tag'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter, no state change.

		if ( '' !== $active_tag ) {
			$forms = array_filter( $forms, fn( $form ) => in_array( $active_tag, (array) $form->tags, true ) );
		}

		// A site that has never had a form gets the first-run screen instead of
		// the list. Only for someone who could act on it: a viewer waiting for
		// a form to be built still gets the list they know, empty. A tag filter
		// that happens to match nothing is a different thing entirely and keeps
		// the table, which is what says the filter is the reason.
		if ( $can_manage && empty( $forms ) && '' === $active_tag ) {
			self::render_first_run_page();
			return;
		}
		?>
		<div class="wrap localform-admin-page">
			<?php self::render_brand_strip(); ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Forms', 'localform' ); ?></h1>
			<?php if ( $can_manage ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add New', 'localform' ); ?></a>
				<a href="<?php echo esc_url( Import_Page::url() ); ?>" class="page-title-action"><?php esc_html_e( 'Import', 'localform' ); ?></a>
				<?php
				/**
				 * Fires after the "Add New" button on the Forms list, for an add-on
				 * that offers another way of starting a form.
				 *
				 * Only for someone who may build forms - a viewer sees this list
				 * to find their way to the responses, not to start anything.
				 *
				 * @param array<int, object> $forms The forms being listed, after tag filtering.
				 */
				do_action( 'localform_forms_page_actions', $forms );
				?>
			<?php endif; ?>
			<hr class="wp-header-end">
			<?php if ( $can_manage ) : ?>
				<?php self::render_template_picker(); ?>
			<?php endif; ?>
			<?php if ( ! empty( $all_tags ) ) : ?>
				<form method="get" class="localform-tag-filter">
					<input type="hidden" name="page" value="localform">
					<select name="tag" onchange="this.form.submit()">
						<option value=""><?php esc_html_e( 'All tags', 'localform' ); ?></option>
						<?php foreach ( $all_tags as $tag ) : ?>
							<option value="<?php echo esc_attr( $tag ); ?>" <?php selected( $active_tag, $tag ); ?>><?php echo esc_html( $tag ); ?></option>
						<?php endforeach; ?>
					</select>
				</form>
			<?php endif; ?>
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Title', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Slug', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Tags', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Submissions', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Status', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'localform' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $forms ) ) : ?>
						<tr>
							<td colspan="6"><?php esc_html_e( 'No forms yet.', 'localform' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $forms as $form ) : ?>
						<tr>
							<td>
								<?php $form_link = $can_manage
									? admin_url( 'admin.php?page=localform-edit&form_id=' . $form->id )
									: admin_url( 'admin.php?page=localform-submissions&form_id=' . $form->id ); ?>
								<strong><a href="<?php echo esc_url( $form_link ); ?>"><?php echo esc_html( $form->title ); ?></a></strong>
							</td>
							<td><?php echo esc_html( $form->slug ); ?></td>
							<td>
								<?php foreach ( (array) $form->tags as $tag ) : ?>
									<a class="localform-tag-badge" href="<?php echo esc_url( admin_url( 'admin.php?page=localform&tag=' . rawurlencode( $tag ) ) ); ?>"><?php echo esc_html( $tag ); ?></a>
								<?php endforeach; ?>
							</td>
							<td>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-submissions&form_id=' . $form->id ) ); ?>">
									<?php echo (int) ( $counts[ (int) $form->id ] ?? 0 ); ?>
								</a>
								<?php $new = (int) ( $new_counts[ (int) $form->id ] ?? 0 ); ?>
								<?php if ( $new > 0 ) : ?>
									<a class="localform-new-badge" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-submissions&form_id=' . $form->id ) ); ?>">
										<?php
										printf(
											/* translators: %s: number of responses that arrived since this user last looked */
											esc_html__( '%s new', 'localform' ),
											esc_html( number_format_i18n( $new ) )
										);
										?>
									</a>
								<?php endif; ?>
							</td>
							<td>
								<span class="localform-status localform-status--<?php echo esc_attr( $form->status ); ?>"><?php echo $form->status === 'publish' ? esc_html__( 'Published', 'localform' ) : esc_html__( 'Draft', 'localform' ); ?></span>
								<?php if ( ! Form::accepts_responses( $form ) ) : ?>
									<span class="localform-status localform-status--closed"><?php esc_html_e( 'Not accepting', 'localform' ); ?></span>
								<?php endif; ?>
								<?php
								// A restricted form looks exactly like a public
								// one on this screen otherwise, which is how a
								// form ends up quietly collecting nothing.
								if ( Form::is_restricted( $form ) ) :
									$_roles = Form::access_role_names( $form );
									?>
									<span class="localform-status localform-status--restricted" title="<?php echo esc_attr( 'roles' === Form::access_mode( $form ) && $_roles ? implode( ', ', $_roles ) : '' ); ?>">
										<?php
										echo 'members' === Form::access_mode( $form )
											? esc_html__( 'Signed in only', 'localform' )
											: esc_html__( 'Restricted', 'localform' );
										?>
									</span>
								<?php endif; ?>
							</td>
							<td>
							<?php if ( $can_manage ) : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit&form_id=' . $form->id ) ); ?>"><?php esc_html_e( 'Edit', 'localform' ); ?></a> |
								<?php if ( $form->page_id ) : ?>
									<a href="<?php echo esc_url( get_permalink( $form->page_id ) ); ?>" target="_blank"><?php esc_html_e( 'View', 'localform' ); ?></a> |
								<?php endif; ?>
								<?php $accepting = Form::accepts_responses( $form ); ?>
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_toggle_accepting&form_id=' . $form->id . '&accepting=' . ( $accepting ? 0 : 1 ) ), 'localform_toggle_accepting_' . $form->id ) ); ?>">
									<?php echo $accepting ? esc_html__( 'Stop accepting', 'localform' ) : esc_html__( 'Start accepting', 'localform' ); ?>
								</a> |
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_copy_form&form_id=' . $form->id ), 'localform_copy_form_' . $form->id ) ); ?>"><?php esc_html_e( 'Copy', 'localform' ); ?></a> |
								<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_delete_form&form_id=' . $form->id ), 'localform_delete_form_' . $form->id ) ); ?>" onclick="return confirm('<?php esc_attr_e( 'Are you sure?', 'localform' ); ?>');"><?php esc_html_e( 'Delete', 'localform' ); ?></a>
							<?php else : ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-submissions&form_id=' . $form->id ) ); ?>"><?php esc_html_e( 'Responses', 'localform' ); ?></a>
								<?php if ( $form->page_id ) : ?>
									| <a href="<?php echo esc_url( get_permalink( $form->page_id ) ); ?>" target="_blank"><?php esc_html_e( 'View', 'localform' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function render_edit_page(): void {
		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.
		// Only meaningful for a new form; an unknown slug is ignored rather
		// than erroring, so a stale bookmark still opens an empty builder.
		$template = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.

		self::render_builder( $form_id, true, $template );
	}

	/**
	 * The builder itself, for one form.
	 *
	 * Split out from the screen callback so the same markup can be produced
	 * again for a form that has changed underneath an open builder - an add-on
	 * that writes to a form while it is being edited can render it and hand the
	 * result to `localformBuilder.apply()` in the browser, rather than reloading
	 * the screen. Rendering it a second time is the only way to be sure the two
	 * agree: anything that hooks the builder is rendered here too.
	 *
	 * @param int    $form_id           The form to build, or 0 for a new one.
	 * @param bool   $include_responses Whether to render the Responses tabpanel.
	 *                                  Off when re-rendering for an open builder:
	 *                                  the summary is a per-form aggregate query
	 *                                  and nothing about it can have changed.
	 * @param string $template          Starter template slug to prefill a new
	 *                                  form from. Ignored for a saved form, and
	 *                                  nothing is persisted until the user saves.
	 */
	public static function render_builder( int $form_id, bool $include_responses = true, string $template = '' ): void {
		$form = $form_id ? Form::get( $form_id ) : null;
		// A starter template only ever seeds an unsaved builder.
		$starter = ( null === $form && '' !== $template ) ? Templates::get( $template ) : null;
		// Whether a saved form exists to show a Responses tab for; computed
		// once so PHPStan doesn't need to re-derive nullability at each use.
		$has_saved_form = null !== $form;

		$title             = $form ? $form->title : ( $starter ? $starter['title'] : '' );
		$description       = $form ? ( $form->description ?? '' ) : '';
		// Held all the way to the Settings tab's slug input, which renders after
		// the Design tab - so nothing between here and there may reuse the name.
		// The Design tab's choice and layout loops did, and every form saved
		// from the builder came back with the page slug "plain": the last key
		// of Styles::layouts(), left behind by its own foreach.
		$slug              = $form ? $form->slug : '';
		$success_message   = $form ? $form->success_message : __( 'Thank you for your registration.', 'localform' );
		$submit_label      = $form ? (string) ( $form->submit_label ?? '' ) : '';
		$webhook_url       = $form ? $form->webhook_url : '';
		// Off on a new form: a site that has set a default webhook means it to
		// be used, and a form has to say so to step out of that.
		$disable_default_webhook = $form ? ! Form::uses_default_webhook( $form ) : false;
		$default_webhook_url     = Settings::get_default_webhook_url();
		$save_submissions  = $form ? (bool) $form->save_submissions : true;
		$use_theme_style   = $form ? (bool) $form->use_theme_style : false;
		$style_settings    = $form ? (array) ( $form->style_settings ?? [] ) : [];
		$show_logo         = ! empty( $style_settings['show_logo'] );
		$show_footer       = ! array_key_exists( 'show_footer', $style_settings ) || ! empty( $style_settings['show_footer'] );
		$canvas_defaults   = Settings::get_default_colors();
		$canvas_primary    = sanitize_hex_color( $style_settings['primary_color'] ?? '' ) ?: $canvas_defaults['primary_color'];
		$canvas_background = sanitize_hex_color( $style_settings['background_color'] ?? '' ) ?: $canvas_defaults['background_color'];
		$canvas_card       = sanitize_hex_color( $style_settings['card_color'] ?? '' ) ?: $canvas_defaults['card_color'];
		$canvas_text       = sanitize_hex_color( $style_settings['text_color'] ?? '' ) ?: $canvas_defaults['text_color'];
		$canvas_bg_image   = esc_url_raw( $style_settings['background_image'] ?? '' );
		$canvas_cover      = esc_url_raw( $style_settings['cover_image'] ?? '' );
		$canvas_logo       = esc_url_raw( $style_settings['logo_image'] ?? '' );
		// What the canvas actually draws above the title: this form's own logo
		// when it has one, the site's when it does not.
		$canvas_logo_src   = Frontend::logo_url( $style_settings );
		// Kept on the canvas so clearing this form's own logo falls back to the
		// site's on the spot, rather than to nothing until the next save.
		$site_logo_src     = Frontend::logo_url( [] );
		$canvas_font_size  = Frontend::typography( $style_settings, 'font_size' );
		$custom_fields     = $form ? (array) ( $form->custom_fields ?? [] ) : [];
		$tags              = $form ? (array) ( $form->tags ?? [] ) : [];

		$show_event_card   = $form ? (bool) ( $form->show_event_card ?? 1 ) : true;
		$status            = $form ? $form->status : 'publish';
		$fields            = $form ? $form->fields : ( $starter ? Templates::fields( $template ) : [] );
		$max_submissions   = $form ? ( $form->max_submissions ?? '' ) : '';
		$show_places_left  = $form ? ! empty( $form->show_places_left ) : false;
		$closed_message    = $form ? ( $form->closed_message ?? '' ) : '';
		$accepting_responses = $form ? Form::accepts_responses( $form ) : true;
		$access              = $form ? Form::access_mode( $form ) : 'public';
		$access_roles        = $form ? Form::access_roles( $form ) : [];
		$access_message      = $form ? ( $form->access_message ?? '' ) : '';
		$access_roles_missing = $form ? Form::missing_access_roles( $form ) : [];
		// datetime-local inputs expect "Y-m-d\TH:i".
		$registration_opens  = $form && ! empty( $form->registration_opens ) ? str_replace( ' ', 'T', substr( $form->registration_opens, 0, 16 ) ) : '';
		$registration_closes = $form && ! empty( $form->registration_closes ) ? str_replace( ' ', 'T', substr( $form->registration_closes, 0, 16 ) ) : '';
		// New forms default to notifying the admin; existing forms keep their saved settings.
		$notifications = $form ? (array) ( $form->notifications ?? [] ) : [ 'admin_enabled' => true ];
		// Light mode hides the delivery details; a form without its own choice
		// follows the site-wide default.
		$light_mode    = Form::is_light_mode( $form );
		// The form's own spam settings, if it has any. A form that follows
		// the site starts the panel from the site's own values, so switching
		// the override on shows what it is about to take over rather than a
		// row of unrelated defaults.
		$security_overrides = $form ? Form::security_overrides( $form ) : [];
		$security           = array_merge( Settings::get_settings(), $security_overrides );
		$security_override  = ! empty( $security_overrides );

		// A form that was never a quiz starts from the defaults rather than
		// from every switch off; see Quiz::sanitize_settings(). A starter
		// template may say it is a quiz, and only has to name what it differs
		// on - the union with the defaults fills in the rest.
		$quiz          = $form
			? Quiz::settings( $form )
			: Quiz::sanitize_settings( (array) ( $starter['quiz'] ?? [] ) + Quiz::default_settings() );

		if ( $form && $form->page_id ) {
			$page_url = get_permalink( $form->page_id );
		}

		// Show where the page actually lives (its real parent) once it
		// exists; otherwise show the default parent new forms are created
		// under, so the admin isn't misled about a page that hasn't moved.
		$existing_page = $form && $form->page_id ? get_post( $form->page_id ) : null;
		if ( $existing_page && $existing_page->post_parent ) {
			$slug_prefix = trailingslashit( get_page_uri( $existing_page->post_parent ) );
		} elseif ( ! $existing_page && Page::forms_base_slug() ) {
			$slug_prefix = trailingslashit( Page::forms_base_slug() );
		} else {
			$slug_prefix = '';
		}
		$slug_prefix_url = home_url( '/' . $slug_prefix );
		?>
		<div class="wrap localform-edit-page<?php echo ! empty( $quiz['enabled'] ) ? ' is-quiz-mode' : ''; ?>">
			<?php
			// WordPress relocates every admin notice to just after the first
			// heading inside .wrap. The builder's own chrome has no heading, so
			// without this marker the notices land after the diagram panel's
			// <h2> - inside a panel that is hidden until the diagram is opened.
			?>
			<h1 class="screen-reader-text"><?php echo $form_id ? esc_html__( 'Edit form', 'localform' ) : esc_html__( 'Add New Form', 'localform' ); ?></h1>
			<hr class="wp-header-end">

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice for an already-verified save.
			if ( isset( $_GET['saved'] ) ) :
				// The first form a site saves is the one save where "Form
				// saved." is not enough. It is published and reachable from
				// this second, and every way of getting to it - the link, the
				// shortcode, the check that its notification email actually
				// leaves the server - is behind a control this user has not
				// met yet. Shown once, decided from the form count rather
				// than from a stored flag, so there is nothing to reset and
				// nothing that can show a second time.
				if ( ! empty( $page_url ) && Onboarding::is_first_form() ) :
					$first_embed = sprintf( '[localform id="%d"]', $form_id );
					?>
					<div class="notice notice-success is-dismissible localform-first-save">
						<p class="localform-first-save-title"><?php esc_html_e( 'Your form is saved and live. Here is how to use it.', 'localform' ); ?></p>
						<ol class="localform-first-save-steps">
							<li>
								<span class="localform-first-save-step"><?php esc_html_e( 'Send people this link', 'localform' ); ?></span>
								<span class="localform-first-save-row">
									<code><?php echo esc_html( $page_url ); ?></code>
									<button type="button" class="button button-small localform-share-copy" data-copy="<?php echo esc_attr( $page_url ); ?>"><?php esc_html_e( 'Copy', 'localform' ); ?></button>
									<a class="button button-small" href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open', 'localform' ); ?></a>
								</span>
							</li>
							<li>
								<span class="localform-first-save-step"><?php esc_html_e( 'Or show it inside a page you already have', 'localform' ); ?></span>
								<span class="localform-first-save-row">
									<code><?php echo esc_html( $first_embed ); ?></code>
									<button type="button" class="button button-small localform-share-copy" data-copy="<?php echo esc_attr( $first_embed ); ?>"><?php esc_html_e( 'Copy', 'localform' ); ?></button>
								</span>
							</li>
							<?php
							// Only worth raising while the form is actually set
							// to email someone. Silent mail is the failure this
							// plugin cannot see from here, and the first
							// response is a bad time to discover it.
							if ( ! empty( $notifications['admin_enabled'] ) ) :
								?>
								<li>
									<span class="localform-first-save-step"><?php esc_html_e( 'Check that responses will reach you', 'localform' ); ?></span>
									<span class="localform-first-save-row">
										<span class="description"><?php esc_html_e( 'This form emails you whenever someone answers it. Plenty of hosts send no mail at all, and the only way to find out is to try it.', 'localform' ); ?></span>
										<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=localform-settings&section=email' ) ); ?>"><?php esc_html_e( 'Send a test email', 'localform' ); ?></a>
									</span>
								</li>
							<?php endif; ?>
						</ol>
						<p class="localform-first-save-footer"><?php esc_html_e( 'The share button in the bar above has all of this again whenever you need it.', 'localform' ); ?></p>
					</div>
				<?php else : ?>
					<div class="notice notice-success is-dismissible">
						<p><?php esc_html_e( 'Form saved.', 'localform' ); ?></p>
					</div>
					<?php
				endif;
			endif;
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'localform_save_form', 'localform_save_form_nonce' ); ?>
				<input type="hidden" name="action" value="localform_save_form">
				<input type="hidden" name="form_id" value="<?php echo esc_attr( (string) $form_id ); ?>">

				<!-- Top bar: Google/Microsoft Forms-style tabs, no left field-type rail -->
				<header class="localform-top-bar">
					<div class="localform-top-bar-left">
						<a class="localform-logo" href="<?php echo esc_url( admin_url( 'admin.php?page=localform' ) ); ?>" title="<?php esc_attr_e( 'Back to Forms', 'localform' ); ?>">
							<svg width="20" height="20" viewBox="0 0 16 16" fill="none" aria-hidden="true">
								<rect x="1" y="1" width="6" height="6" rx="1" fill="#6264a7"></rect>
								<rect x="9" y="1" width="6" height="6" rx="1" fill="#6264a7" opacity=".4"></rect>
								<rect x="1" y="9" width="6" height="6" rx="1" fill="#6264a7" opacity=".4"></rect>
								<rect x="9" y="9" width="6" height="6" rx="1" fill="#6264a7" opacity=".7"></rect>
							</svg>
						</a>
						<input type="text" id="localform_title" class="localform-title-mirror" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'Form title', 'localform' ); ?>">
					</div>

					<nav class="localform-builder-tabs" role="tablist">
						<button type="button" class="localform-builder-tab is-active" data-tab="questions" role="tab" aria-selected="true"><?php esc_html_e( 'Questions', 'localform' ); ?></button>
						<button type="button" class="localform-builder-tab" data-tab="design" role="tab" aria-selected="false"><?php esc_html_e( 'Design', 'localform' ); ?></button>
						<?php if ( $has_saved_form ) : ?>
							<button type="button" class="localform-builder-tab" data-tab="responses" role="tab" aria-selected="false"><?php esc_html_e( 'Responses', 'localform' ); ?></button>
						<?php else : ?>
							<span class="localform-builder-tab is-disabled" title="<?php esc_attr_e( 'Save the form to view responses.', 'localform' ); ?>"><?php esc_html_e( 'Responses', 'localform' ); ?></span>
						<?php endif; ?>
						<button type="button" class="localform-builder-tab" data-tab="settings" role="tab" aria-selected="false"><?php esc_html_e( 'Settings', 'localform' ); ?></button>
					</nav>

					<div class="localform-top-bar-right">
						<input type="hidden" name="status" id="localform_status_input" value="<?php echo esc_attr( $status ); ?>">
						<button type="button" class="localform-status-toggle localform-status-toggle--<?php echo esc_attr( $status ); ?>" id="localform-status-toggle" aria-label="<?php esc_attr_e( 'Toggle form status', 'localform' ); ?>">
							<span class="localform-status-toggle-label"><?php echo $status === 'publish' ? esc_html__( 'Published', 'localform' ) : esc_html__( 'Draft', 'localform' ); ?></span>
						</button>
						<?php
						if ( ! empty( $page_url ) ) :
							$embed_code = sprintf( '[localform id="%d"]', $form_id );
							// A QR code only fits a URL of a certain length; a
							// pathologically long permalink gets the rest of
							// the dialog without it, rather than a broken box.
							$share_qr = QR_Code::svg( $page_url );
							$qr_file  = ( sanitize_title( $title ) ? sanitize_title( $title ) : 'localform-' . $form_id ) . '-qr.svg';
							?>
							<div class="localform-share-wrap">
								<button type="button" class="localform-icon-btn localform-share-btn" id="localform-share-btn" aria-expanded="false" aria-controls="localform-share-panel" title="<?php esc_attr_e( 'Share', 'localform' ); ?>">
									<svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="18" cy="5" r="3" stroke="#605e5c" stroke-width="1.4"/><circle cx="6" cy="12" r="3" stroke="#605e5c" stroke-width="1.4"/><circle cx="18" cy="19" r="3" stroke="#605e5c" stroke-width="1.4"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49" stroke="#605e5c" stroke-width="1.4"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49" stroke="#605e5c" stroke-width="1.4"/></svg>
								</button>
								<div class="localform-share-panel" id="localform-share-panel" hidden>
									<p class="localform-share-panel-heading"><?php esc_html_e( 'Share', 'localform' ); ?></p>

									<p class="localform-share-section-label"><?php esc_html_e( 'Link', 'localform' ); ?></p>
									<div class="localform-share-row">
										<input type="text" class="localform-share-field" value="<?php echo esc_attr( $page_url ); ?>" readonly>
										<button type="button" class="button button-small localform-share-copy" data-copy="<?php echo esc_attr( $page_url ); ?>"><?php esc_html_e( 'Copy', 'localform' ); ?></button>
									</div>

									<?php if ( '' !== $share_qr ) : ?>
										<p class="localform-share-section-label"><?php esc_html_e( 'QR code', 'localform' ); ?></p>
										<div class="localform-share-qr" id="localform-share-qr">
											<?php
											// Generated by QR_Code from a fixed alphabet of SVG
											// primitives - no user input reaches the markup.
											echo $share_qr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
											?>
										</div>
										<button type="button" class="button button-small localform-share-qr-download" data-filename="<?php echo esc_attr( $qr_file ); ?>"><?php esc_html_e( 'Download QR code', 'localform' ); ?></button>
									<?php endif; ?>

									<p class="localform-share-section-label"><?php esc_html_e( 'Embed', 'localform' ); ?></p>
									<div class="localform-share-row">
										<input type="text" class="localform-share-field" value="<?php echo esc_attr( $embed_code ); ?>" readonly>
										<button type="button" class="button button-small localform-share-copy" data-copy="<?php echo esc_attr( $embed_code ); ?>"><?php esc_html_e( 'Copy', 'localform' ); ?></button>
									</div>
									<p class="localform-share-hint"><?php esc_html_e( 'Paste into any post or page to show the form there.', 'localform' ); ?></p>
								</div>
							</div>
						<?php endif; ?>

						<?php
						/**
						 * Fires in the builder's top bar, before the diagram and
						 * design buttons, for an add-on that wants a control of
						 * its own next to them. Anything rendered here sits
						 * inside the form element, so use `type="button"`.
						 *
						 * @param object|null $form The form being edited, null when creating.
						 */
						do_action( 'localform_builder_actions', $form );
						?>

						<button type="button" class="localform-icon-btn localform-preview-btn" id="localform-preview-btn" aria-pressed="false" aria-controls="localform-preview" title="<?php esc_attr_e( 'Preview', 'localform' ); ?>">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M2.5 12S6 5.5 12 5.5 21.5 12 21.5 12 18 18.5 12 18.5 2.5 12 2.5 12Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/><circle cx="12" cy="12" r="2.75" stroke="currentColor" stroke-width="1.4"/></svg>
						</button>

						<button type="button" class="localform-icon-btn localform-diagram-btn" id="localform-diagram-btn" aria-pressed="false" aria-controls="localform-diagram" title="<?php esc_attr_e( 'Diagram view', 'localform' ); ?>">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><rect x="8.5" y="2.5" width="7" height="5" rx="1.2" stroke="currentColor" stroke-width="1.4"/><rect x="2.5" y="16.5" width="7" height="5" rx="1.2" stroke="currentColor" stroke-width="1.4"/><rect x="14.5" y="16.5" width="7" height="5" rx="1.2" stroke="currentColor" stroke-width="1.4"/><path d="M12 7.5v4.5M6 16.5V12h12v4.5" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</button>

						<?php
						/*
						 * Design used to be a popover hanging off this button.
						 * It is a tab now - the controls outgrew a popover, and
						 * they belong beside a preview rather than on top of
						 * one. The button stays where the muscle memory is and
						 * opens the tab, with a pointer for the people who knew
						 * it as a panel.
						 */
						?>
						<div class="localform-design-wrap">
							<button type="button" class="localform-icon-btn localform-design-btn" id="localform-design-btn" data-tab-target="design" title="<?php esc_attr_e( 'Design', 'localform' ); ?>">
								<svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3C7.03 3 3 7.03 3 12s4.03 9 9 9c.83 0 1.5-.67 1.5-1.5 0-.39-.15-.74-.39-1.01C11.88 18.23 11.73 17.88 11.73 17.5c0-.83.67-1.5 1.5-1.5H16c2.76 0 5-2.24 5-5 0-4.42-4.03-8-9-8z" stroke="#605e5c" stroke-width="1.4"/><circle cx="6.5" cy="11.5" r="1.5" fill="#605e5c"/><circle cx="9.5" cy="7.5" r="1.5" fill="#605e5c"/><circle cx="14.5" cy="7.5" r="1.5" fill="#605e5c"/><circle cx="17.5" cy="11.5" r="1.5" fill="#605e5c"/></svg>
							</button>
							<?php if ( self::show_design_moved_hint( $has_saved_form ) ) : ?>
								<div class="localform-design-moved" id="localform-design-moved" role="status">
									<p class="localform-design-moved-title"><?php esc_html_e( 'Design has moved', 'localform' ); ?></p>
									<p><?php esc_html_e( 'The colors, background and typography that used to open here are now the Design tab, next to a live preview of your form.', 'localform' ); ?></p>
									<div class="localform-design-moved-actions">
										<button type="button" class="button button-small button-primary localform-design-moved-go" data-tab-target="design"><?php esc_html_e( 'Take me there', 'localform' ); ?></button>
										<button type="button" class="button-link localform-design-moved-dismiss"><?php esc_html_e( 'Got it', 'localform' ); ?></button>
									</div>
								</div>
							<?php endif; ?>
						</div>

						<?php submit_button( __( 'Save Form', 'localform' ), 'primary', 'submit', false, [ 'class' => 'button button-primary localform-save-btn' ] ); ?>
					</div>
				</header>

				<div class="localform-builder-body">

					<!-- Questions tab -->
					<div class="localform-builder-tabpanel" data-tabpanel="questions">
						<div class="localform-builder-canvas<?php echo $canvas_font_size !== 'md' ? ' localform-font-' . esc_attr( $canvas_font_size ) : ''; ?>" id="localform-builder-canvas">
							<div class="localform-builder-canvas-inner">

								<?php
								// Both are drawn empty and hidden rather than left out, so
								// choosing a picture on the Design tab has something on the
								// canvas to appear in without a round trip to the server.
								?>
								<div class="localform-canvas-logo" data-site-logo="<?php echo esc_url( $site_logo_src ); ?>"<?php echo ( $show_logo && '' !== $canvas_logo_src ) ? '' : ' style="display:none"'; ?>>
									<img src="<?php echo esc_url( $canvas_logo_src ); ?>" alt="">
								</div>

								<div class="localform-canvas-cover"<?php echo '' === $canvas_cover ? ' style="display:none"' : ''; ?>>
									<img src="<?php echo esc_url( $canvas_cover ); ?>" alt="">
								</div>

								<div class="localform-title-card">
								<input type="text" name="title" id="localform_title_card" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php esc_attr_e( 'Form title', 'localform' ); ?>" required>
								<textarea name="description" id="localform_description" class="localform-description-input" data-richtext="minimal" rows="2" placeholder="<?php esc_attr_e( 'Form description', 'localform' ); ?>"><?php echo esc_textarea( $description ); ?></textarea>
								</div>

								<div class="localform-fields-list">
									<?php foreach ( $fields as $field ) : ?>
										<?php self::render_admin_field( $field ); ?>
									<?php endforeach; ?>
								</div>

								<div class="localform-add-question-bar">
									<div class="localform-add-question-wrap">
										<button type="button" class="localform-add-question-btn" title="<?php esc_attr_e( 'Add question', 'localform' ); ?>" aria-haspopup="true" aria-expanded="false">
											<span class="dashicons dashicons-plus"></span>
										</button>
										<!-- Filled in on click: the free plugin adds a question straight
										     away, add-ons (Pro's field templates) turn this into a menu. -->
										<div class="localform-add-menu" role="menu"></div>
									</div>
								</div>

								<!-- Floating toolbar (Google Forms hallmark) -->
								<div class="localform-floating-toolbar">
									<button type="button" class="localform-floating-btn" data-add-type="text" title="<?php esc_attr_e( 'Add question', 'localform' ); ?>">
										<span class="dashicons dashicons-plus-alt2"></span>
									</button>
									<button type="button" class="localform-floating-btn" data-add-type="text_block" title="<?php esc_attr_e( 'Add title and description', 'localform' ); ?>">
										<span class="dashicons dashicons-editor-textcolor"></span>
									</button>
									<button type="button" class="localform-floating-btn" data-add-type="image_block" title="<?php esc_attr_e( 'Add image', 'localform' ); ?>">
										<span class="dashicons dashicons-format-image"></span>
									</button>
<button type="button" class="localform-floating-btn" data-add-type="section" title="<?php esc_attr_e( 'Add section', 'localform' ); ?>">
										<span class="dashicons dashicons-menu-alt"></span>
									</button>
								</div>

								<?php
								$canvas_footer = Settings::get_footer_text();
								?>
								<div class="localform-canvas-footer" <?php echo $show_footer ? '' : 'style="display:none"'; ?>>
									<?php if ( $canvas_footer ) : ?>
										<?php echo wp_kses_post( $canvas_footer ); ?>
									<?php else : ?>
										<em><?php esc_html_e( 'Footer - configure content under LocalForm → Settings.', 'localform' ); ?></em>
									<?php endif; ?>
								</div>

							</div>
						</div>

						<!-- Diagram view: a read-only overview of sections and
						     the logic between questions, built client-side from
						     the builder cards so it follows unsaved edits. -->
						<div class="localform-diagram localform-canvas-view" id="localform-diagram" hidden>
							<div class="localform-diagram-inner">
								<div class="localform-diagram-head">
									<h2><?php esc_html_e( 'Form diagram', 'localform' ); ?></h2>
									<p><?php esc_html_e( 'An overview of your sections and the questions in each one. Select a question to open it in the builder.', 'localform' ); ?></p>
								</div>
								<div class="localform-diagram-flow"></div>
							</div>
						</div>

						<!-- Preview: the real front-end render of whatever the
						     builder is holding right now, unsaved edits and all,
						     inside an iframe so wp-admin's styling stays out of
						     it and its inputs stay out of the next save. -->
						<div class="localform-preview localform-canvas-view" id="localform-preview" hidden>
							<div class="localform-preview-bar">
								<div class="localform-preview-bar-text">
									<h2><?php esc_html_e( 'Preview', 'localform' ); ?></h2>
									<p><?php esc_html_e( 'What visitors see, including edits you have not saved. Nothing filled in here is sent or stored.', 'localform' ); ?></p>
								</div>
								<div class="localform-preview-widths" role="group" aria-label="<?php esc_attr_e( 'Preview width', 'localform' ); ?>">
									<button type="button" class="localform-preview-width is-active" data-width="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'localform' ); ?></button>
									<button type="button" class="localform-preview-width" data-width="mobile" aria-pressed="false"><?php esc_html_e( 'Mobile', 'localform' ); ?></button>
								</div>
							</div>
							<div class="localform-preview-notices" hidden></div>
							<div class="localform-preview-stage">
								<p class="localform-preview-status" role="status" hidden></p>
								<iframe class="localform-preview-frame" title="<?php esc_attr_e( 'Form preview', 'localform' ); ?>" hidden></iframe>
							</div>
						</div>
					</div>

					<?php
					/*
					 * Design tab: every presentation setting a form has, beside
					 * a preview of what they do to it.
					 *
					 * The inputs are the same names the popover posted, so a
					 * form saved before this tab existed - and any add-on
					 * reading the request - sees no change at all. What moved
					 * is where they are read, not what they are called.
					 */
					?>
					<div class="localform-builder-tabpanel" data-tabpanel="design" hidden>
						<div class="localform-builder-design">
							<div class="localform-design-controls">
								<?php
								/*
								 * Presets are a starting point, not a setting:
								 * the button writes its values into the
								 * controls below and stores nothing of its
								 * own. See LocalForm\Themes for why.
								 */
								?>
								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Start from', 'localform' ); ?></h3>
									<div class="localform-design-presets">
										<?php foreach ( Themes::all() as $preset_slug => $preset ) : ?>
											<?php $preset_values = Themes::values( $preset_slug ); ?>
											<button type="button" class="localform-design-preset" data-preset="<?php echo esc_attr( (string) wp_json_encode( $preset_values ) ); ?>" title="<?php echo esc_attr( $preset['description'] ); ?>">
												<span class="localform-design-preset-swatch" aria-hidden="true">
													<span style="background: <?php echo esc_attr( $preset_values['background_color'] ); ?>">
														<span style="background: <?php echo esc_attr( $preset_values['card_color'] ); ?>">
															<span style="background: <?php echo esc_attr( $preset_values['primary_color'] ); ?>"></span>
														</span>
													</span>
												</span>
												<span class="localform-design-preset-label"><?php echo esc_html( $preset['label'] ); ?></span>
											</button>
										<?php endforeach; ?>
									</div>
									<p class="description"><?php esc_html_e( 'Fills in the settings below. Change any of them afterwards; nothing is locked to a preset.', 'localform' ); ?></p>
								</div>
								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Page', 'localform' ); ?></h3>
									<label class="localform-toggle localform-design-logo-toggle" for="localform_show_logo">
										<input type="checkbox" class="localform-switch-input" id="localform_show_logo" name="style_settings[show_logo]" value="1" <?php checked( $show_logo ); ?>>
										<?php esc_html_e( 'Show logo', 'localform' ); ?>
									</label>
									<?php self::render_design_image_field( 'logo_image', $canvas_logo, __( 'Choose logo', 'localform' ) ); ?>
									<p class="description"><?php esc_html_e( 'Leave the logo empty to use the one from your site identity. A picture chosen here is used on this form only.', 'localform' ); ?></p>
									<label class="localform-toggle" for="localform_show_footer">
										<input type="checkbox" class="localform-switch-input" id="localform_show_footer" name="style_settings[show_footer]" value="1" <?php checked( $show_footer ); ?>>
										<?php esc_html_e( 'Show footer', 'localform' ); ?>
									</label>
									<p class="description"><?php esc_html_e( 'The footer comes from LocalForm settings.', 'localform' ); ?></p>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Cover photo', 'localform' ); ?></h3>
									<?php self::render_design_image_field( 'cover_image', $canvas_cover, __( 'Choose image', 'localform' ) ); ?>
									<p class="description"><?php esc_html_e( 'A banner across the top of the form, above the title. Wide pictures work best - around 1600 by 400 pixels.', 'localform' ); ?></p>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Colors', 'localform' ); ?></h3>
									<div class="localform-design-colors">
										<label class="localform-design-color-row" for="localform_primary_color">
											<input type="color" name="style_settings[primary_color]" id="localform_primary_color" value="<?php echo esc_attr( $canvas_primary ); ?>">
											<span><?php esc_html_e( 'Primary', 'localform' ); ?></span>
										</label>
										<label class="localform-design-color-row" for="localform_background_color">
											<input type="color" name="style_settings[background_color]" id="localform_background_color" value="<?php echo esc_attr( $canvas_background ); ?>">
											<span><?php esc_html_e( 'Background', 'localform' ); ?></span>
										</label>
										<label class="localform-design-color-row" for="localform_card_color">
											<input type="color" name="style_settings[card_color]" id="localform_card_color" value="<?php echo esc_attr( $canvas_card ); ?>">
											<span><?php esc_html_e( 'Card', 'localform' ); ?></span>
										</label>
										<label class="localform-design-color-row" for="localform_text_color">
											<input type="color" name="style_settings[text_color]" id="localform_text_color" value="<?php echo esc_attr( $canvas_text ); ?>">
											<span><?php esc_html_e( 'Text', 'localform' ); ?></span>
										</label>
									</div>
									<p class="description">
										<?php
										printf(
											/* translators: %s: link to the LocalForm settings screen, already wrapped in an anchor and reading "Settings". */
											esc_html__( 'Starting colors for every form are set under %s.', 'localform' ),
											sprintf(
												'<a href="%1$s">%2$s</a>',
												esc_url( admin_url( 'admin.php?page=localform-settings&section=appearance' ) ),
												esc_html__( 'Settings', 'localform' )
											)
										);
										?>
									</p>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Background image', 'localform' ); ?></h3>
									<?php self::render_design_image_field( 'background_image', $canvas_bg_image, __( 'Choose image', 'localform' ) ); ?>
									<p class="description"><?php esc_html_e( 'Sits behind the form, filling the page.', 'localform' ); ?></p>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Typography', 'localform' ); ?></h3>
									<div class="localform-design-typography">
										<label class="localform-design-type-row" for="localform_font_family">
											<span><?php esc_html_e( 'Font', 'localform' ); ?></span>
											<select name="style_settings[font_family]" id="localform_font_family">
												<option value="" <?php selected( ! isset( $style_settings['font_family'] ) ); ?>>
													<?php
													/* translators: %s: the font set under Settings > Appearance, e.g. "Inter". */
													printf( esc_html__( 'Site default (%s)', 'localform' ), esc_html( Fonts::all()[ Frontend::typography( [], 'font_family' ) ]['label'] ?? '' ) );
													?>
												</option>
												<?php foreach ( Fonts::all() as $font_slug => $font ) : ?>
													<option value="<?php echo esc_attr( $font_slug ); ?>" <?php selected( $style_settings['font_family'] ?? '', $font_slug ); ?>><?php echo esc_html( $font['label'] ); ?></option>
												<?php endforeach; ?>
											</select>
										</label>
										<label class="localform-design-type-row" for="localform_font_size">
											<span><?php esc_html_e( 'Size', 'localform' ); ?></span>
											<select name="style_settings[font_size]" id="localform_font_size">
											<?php $size_labels = [ 'sm' => __( 'Small', 'localform' ), 'md' => __( 'Medium', 'localform' ), 'lg' => __( 'Large', 'localform' ) ]; ?>
											<option value="" <?php selected( ! isset( $style_settings['font_size'] ) ); ?>>
												<?php
												/* translators: %s: the size set under Settings > Appearance, e.g. "Medium". */
												printf( esc_html__( 'Site default (%s)', 'localform' ), esc_html( $size_labels[ Frontend::typography( [], 'font_size' ) ] ?? '' ) );
												?>
											</option>
											<?php foreach ( $size_labels as $size_slug => $size_label ) : ?>
												<option value="<?php echo esc_attr( $size_slug ); ?>" <?php selected( $style_settings['font_size'] ?? '', $size_slug ); ?>><?php echo esc_html( $size_label ); ?></option>
											<?php endforeach; ?>
											</select>
										</label>
									</div>
									<p class="description"><?php esc_html_e( 'Every font is served from this site. Choosing one never contacts a third party.', 'localform' ); ?></p>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Shape', 'localform' ); ?></h3>
									<div class="localform-design-typography">
										<?php foreach ( [ 'corner_style' => __( 'Corners', 'localform' ), 'shadow' => __( 'Shadow', 'localform' ), 'width' => __( 'Width', 'localform' ) ] as $setting => $label ) : ?>
											<label class="localform-design-type-row" for="localform_<?php echo esc_attr( $setting ); ?>">
												<span><?php echo esc_html( $label ); ?></span>
												<select name="style_settings[<?php echo esc_attr( $setting ); ?>]" id="localform_<?php echo esc_attr( $setting ); ?>" data-design-shape="<?php echo esc_attr( $setting ); ?>">
													<?php
													/*
													 * An explicit "follow the site" rather than
													 * only an implicit one. Without it every save
													 * would record a choice - a select always
													 * posts - and a form built today would stop
													 * following Settings > Appearance tomorrow,
													 * which is most of what that screen is for.
													 * The empty value stores nothing: the
													 * sanitizer keeps only known slugs.
													 */
													$site_choice = Styles::registries()[ $setting ][ Styles::site_default( $setting ) ]['label'] ?? '';
													?>
													<option value="" <?php selected( ! isset( $style_settings[ $setting ] ) ); ?>>
														<?php
														/* translators: %s: the name of the choice set under Settings > Appearance, e.g. "Rounded". */
														printf( esc_html__( 'Site default (%s)', 'localform' ), esc_html( $site_choice ) );
														?>
													</option>
													<?php foreach ( Styles::registries()[ $setting ] as $choice_slug => $choice ) : ?>
														<option value="<?php echo esc_attr( $choice_slug ); ?>" <?php selected( $style_settings[ $setting ] ?? '', $choice_slug ); ?>><?php echo esc_html( $choice['label'] ); ?></option>
													<?php endforeach; ?>
												</select>
											</label>
										<?php endforeach; ?>
									</div>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'Layout', 'localform' ); ?></h3>
									<div class="localform-design-layouts">
										<label class="localform-design-layout-row" for="localform_layout_site">
											<input type="radio" name="style_settings[layout]" id="localform_layout_site" value="" <?php checked( ! isset( $style_settings['layout'] ) ); ?>>
											<span>
												<strong>
													<?php
													/* translators: %s: the layout set under Settings > Appearance, e.g. "Card". */
													printf( esc_html__( 'Site default (%s)', 'localform' ), esc_html( Styles::layouts()[ Styles::site_default( 'layout' ) ]['label'] ?? '' ) );
													?>
												</strong>
												<em><?php esc_html_e( 'Follows Settings - Appearance, including when that changes.', 'localform' ); ?></em>
											</span>
										</label>
										<?php foreach ( Styles::layouts() as $layout_slug => $choice ) : ?>
											<label class="localform-design-layout-row" for="localform_layout_<?php echo esc_attr( $layout_slug ); ?>">
												<input type="radio" name="style_settings[layout]" id="localform_layout_<?php echo esc_attr( $layout_slug ); ?>" value="<?php echo esc_attr( $layout_slug ); ?>" <?php checked( $style_settings['layout'] ?? '', $layout_slug ); ?>>
												<span>
													<strong><?php echo esc_html( $choice['label'] ); ?></strong>
													<em><?php echo esc_html( $choice['description'] ); ?></em>
												</span>
											</label>
										<?php endforeach; ?>
									</div>
								</div>

								<div class="localform-design-group">
									<h3><?php esc_html_e( 'CSS class', 'localform' ); ?></h3>
									<input type="text" class="localform-design-css-class" name="style_settings[css_class]" id="localform_css_class" value="<?php echo esc_attr( $style_settings['css_class'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'my-form', 'localform' ); ?>">
									<p class="description"><?php esc_html_e( 'Added to the form so a theme stylesheet can target this one. Separate several with spaces.', 'localform' ); ?></p>
								</div>
							</div>

							<?php
							/*
							 * The same server-rendered preview the top bar's
							 * eye opens, standing still beside the controls
							 * rather than replacing the canvas. Colour, font
							 * and size changes are applied to the frame as
							 * they are picked; only a change of structure
							 * needs the round trip that Refresh does.
							 */
							?>
							<div class="localform-design-preview" id="localform-design-preview">
								<div class="localform-preview-bar">
									<div class="localform-preview-bar-text">
										<h2><?php esc_html_e( 'Preview', 'localform' ); ?></h2>
										<p><?php esc_html_e( 'What visitors see, including edits you have not saved.', 'localform' ); ?></p>
									</div>
									<div class="localform-preview-widths" role="group" aria-label="<?php esc_attr_e( 'Preview width', 'localform' ); ?>">
										<button type="button" class="localform-preview-width is-active" data-width="desktop" aria-pressed="true"><?php esc_html_e( 'Desktop', 'localform' ); ?></button>
										<button type="button" class="localform-preview-width" data-width="mobile" aria-pressed="false"><?php esc_html_e( 'Mobile', 'localform' ); ?></button>
										<button type="button" class="button button-small localform-preview-refresh"><?php esc_html_e( 'Refresh', 'localform' ); ?></button>
									</div>
								</div>
								<div class="localform-preview-notices" hidden></div>
								<div class="localform-preview-stage">
									<p class="localform-preview-status" role="status" hidden></p>
									<iframe class="localform-preview-frame" title="<?php esc_attr_e( 'Form preview', 'localform' ); ?>" hidden></iframe>
								</div>
							</div>
						</div>
					</div>

					<?php
				if ( $include_responses ) {
					self::render_responses_tab( $form, $form_id );
				}
				?>

					<!-- Settings tab -->
					<div class="localform-builder-tabpanel" data-tabpanel="settings" hidden>
						<div class="localform-builder-settings<?php echo $light_mode ? ' is-light-mode' : ''; ?>">
							<div class="localform-builder-settings-inner">
						<div class="localform-settings-card" id="localform-section-general">
						<h3><?php esc_html_e( 'General', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p>
								<label for="localform_slug"><?php esc_html_e( 'Page slug', 'localform' ); ?></label>
								<div class="localform-slug-field">
									<span class="localform-slug-prefix"><?php echo esc_html( $slug_prefix_url ); ?></span>
									<input type="text" name="slug" id="localform_slug" value="<?php echo esc_attr( $slug ); ?>" required>
								</div>
							</p>
							<?php // Hidden, never dropped: the tag inputs still post, so a form keeps the tags it has. ?>
							<p <?php Builder_Features::print_row_attributes( 'tags' ); ?>>
								<label for="localform_tags_input"><?php esc_html_e( 'Tags', 'localform' ); ?></label>
								<div class="localform-tags-field">
									<div class="localform-tags-list">
										<?php foreach ( $tags as $tag ) : ?>
											<span class="localform-tag-pill">
												<?php echo esc_html( $tag ); ?>
												<button type="button" class="localform-tag-remove" aria-label="<?php esc_attr_e( 'Remove tag', 'localform' ); ?>">&times;</button>
												<input type="hidden" name="tags[]" value="<?php echo esc_attr( $tag ); ?>">
											</span>
										<?php endforeach; ?>
									</div>
									<input type="text" id="localform_tags_input" class="localform-tags-input" placeholder="<?php esc_attr_e( 'Add a tag…', 'localform' ); ?>" list="localform_tags_datalist">
								</div>
								<datalist id="localform_tags_datalist">
									<?php foreach ( Form::all_tags() as $existing_tag ) : ?>
										<option value="<?php echo esc_attr( $existing_tag ); ?>"></option>
									<?php endforeach; ?>
								</datalist>
								<span class="description"><?php esc_html_e( 'Press Enter or comma to add a tag.', 'localform' ); ?></span>
							</p>
							<p>
								<label for="localform_success_message"><?php esc_html_e( 'Success message', 'localform' ); ?></label>
								<textarea name="success_message" id="localform_success_message" data-richtext="1" rows="3" placeholder="<?php esc_attr_e( 'Message shown after successful submission', 'localform' ); ?>"><?php echo esc_textarea( $success_message ); ?></textarea>
							</p>
							<?php
							// The placeholder is the label this form would use if the box
							// stayed empty - the one set under Settings - so "follows the
							// site" is readable without leaving the form.
							?>
							<p>
								<label for="localform_form_submit_label"><?php esc_html_e( 'Submit button label', 'localform' ); ?></label>
								<input type="text" name="submit_label" id="localform_form_submit_label" value="<?php echo esc_attr( $submit_label ); ?>" placeholder="<?php echo esc_attr( Settings::get_submit_label() ); ?>">
								<span class="description"><?php esc_html_e( 'What this form\'s button says. Leave it empty to follow the label set under LocalForm - Settings.', 'localform' ); ?></span>
							</p>
							<p class="localform-advanced-setting">
								<label for="localform_webhook_url"><?php esc_html_e( 'Webhook URL', 'localform' ); ?></label>
								<input type="url" name="webhook_url" id="localform_webhook_url" value="<?php echo esc_attr( $webhook_url ); ?>">
								<?php if ( '' !== $default_webhook_url && '' === (string) $webhook_url && ! $disable_default_webhook ) : ?>
									<span class="description"><?php esc_html_e( 'Empty, so this form delivers to the default webhook set under LocalForm - Settings.', 'localform' ); ?></span>
								<?php endif; ?>
							</p>
							<?php
							// Only worth a switch on a site that has a default
							// address to opt out of - on any other site it is a
							// question about nothing.
							if ( '' !== $default_webhook_url ) :
								?>
							<p class="localform-advanced-setting">
								<label class="localform-toggle" for="localform_disable_default_webhook">
									<input type="checkbox" class="localform-switch-input" id="localform_disable_default_webhook" name="disable_default_webhook" value="1" <?php checked( $disable_default_webhook ); ?>>
									<?php esc_html_e( 'Do not use the default webhook', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'This form skips the site-wide webhook set under LocalForm - Settings. It still delivers to its own Webhook URL above, if it has one.', 'localform' ); ?></span>
							</p>
							<?php endif; ?>
							<p class="localform-advanced-setting">
								<label for="localform_redirect_url"><?php esc_html_e( 'Redirect URL', 'localform' ); ?></label>
								<input type="url" name="redirect_url" id="localform_redirect_url" value="<?php echo esc_attr( $form->redirect_url ?? '' ); ?>">
								<span class="description"><?php esc_html_e( 'Redirect to this URL after a successful submission. Overrides any redirect returned by the webhook.', 'localform' ); ?></span>
							</p>
							<p>
								<label class="localform-toggle" for="localform_save_submissions">
									<input type="checkbox" class="localform-switch-input" id="localform_save_submissions" name="save_submissions" value="1" <?php checked( $save_submissions ); ?>>
									<?php esc_html_e( 'Save submissions in WordPress', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Uncheck to send only to webhook.', 'localform' ); ?></span>
							</p>
							<p>
						</div>
						</div>

						<?php // Appearance is a separate card rather than the tail of General: how a form
						// looks is not the same question as where it lives and where its answers go, and
						// three rendering switches under a page slug read as leftovers. ?>
						<div class="localform-settings-card" id="localform-section-appearance">
						<h3><?php esc_html_e( 'Appearance', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p>
								<label class="localform-toggle" for="localform_use_theme_style">
									<input type="checkbox" class="localform-switch-input" id="localform_use_theme_style" name="use_theme_style" value="1" <?php checked( $use_theme_style ); ?>>
									<?php esc_html_e( 'Use site theme styling', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Use the active theme page template instead of the fullscreen template.', 'localform' ); ?></span>
							</p>
							<p>
								<label class="localform-toggle" for="localform_show_event_card">
									<input type="checkbox" class="localform-switch-input" id="localform_show_event_card" name="show_event_card" value="1" <?php checked( $show_event_card ); ?>>
									<?php esc_html_e( 'Show event card on form page', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Display the event details card above the form. Uncheck to hide it.', 'localform' ); ?></span>
							</p>
							<p>
								<?php // Always posted, so a saved form keeps its own choice instead of falling back to the global default. ?>
								<input type="hidden" name="light_mode" value="0">
								<label class="localform-toggle" for="localform_light_mode">
									<input type="checkbox" class="localform-switch-input" id="localform_light_mode" name="light_mode" value="1" <?php checked( $light_mode ); ?>>
									<?php esc_html_e( 'Light mode', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Hides the webhook URL, the redirect URL and the custom fields for this form. Nothing is cleared - hidden settings keep working. The default for new forms is set under LocalForm → Settings → General.', 'localform' ); ?></span>
							</p>
						</div>
						</div>

						<?php self::render_settings_section_event( $form ); ?>

						<div <?php Builder_Features::print_card_attributes( 'access' ); ?> id="localform-section-form-access">
						<h3><?php esc_html_e( 'Access', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<fieldset class="localform-access-modes">
								<legend><?php esc_html_e( 'Who can fill in this form', 'localform' ); ?></legend>
								<?php foreach ( self::access_mode_choices() as $mode => $choice ) : ?>
									<label class="localform-access-mode" for="localform_access_<?php echo esc_attr( $mode ); ?>">
										<input type="radio" id="localform_access_<?php echo esc_attr( $mode ); ?>" name="access" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $access, $mode ); ?>>
										<span class="localform-access-mode-label"><?php echo esc_html( $choice['label'] ); ?></span>
										<span class="description"><?php echo esc_html( $choice['description'] ); ?></span>
									</label>
								<?php endforeach; ?>
							</fieldset>

							<div class="localform-access-roles" data-shown-when="roles">
								<?php // Always posted, so clearing every box is stored as the choice it is. ?>
								<input type="hidden" name="access_roles_submitted" value="1">
								<?php $_assignable = Capabilities::assignable_roles(); ?>
								<?php if ( $_assignable ) : ?>
									<ul class="localform-access-role-list">
										<?php foreach ( $_assignable as $role_slug => $name ) : ?>
											<li>
												<label for="localform_access_role_<?php echo esc_attr( $role_slug ); ?>">
													<input type="checkbox" id="localform_access_role_<?php echo esc_attr( $role_slug ); ?>" name="access_roles[]" value="<?php echo esc_attr( $role_slug ); ?>" <?php checked( in_array( $role_slug, $access_roles, true ) ); ?>>
													<?php echo esc_html( $name ); ?>
												</label>
											</li>
										<?php endforeach; ?>
									</ul>
								<?php endif; ?>
								<span class="description"><?php esc_html_e( 'Administrators can always fill in any form, whatever is ticked here - so a restricted form can still be previewed without a test account. Tick nothing and any signed-in user can answer.', 'localform' ); ?></span>
								<?php if ( $access_roles_missing ) : ?>
									<div class="notice notice-warning inline localform-access-role-warning">
										<p>
											<?php
											printf(
												/* translators: %s: comma-separated list of role slugs that no longer exist. */
												esc_html__( 'This form is limited to a role that no longer exists on this site: %s. Until it comes back, or you tick another role, nobody can fill this form in.', 'localform' ),
												'<code>' . esc_html( implode( '</code>, <code>', $access_roles_missing ) ) . '</code>'
											);
											?>
										</p>
									</div>
								<?php endif; ?>
							</div>

							<p class="localform-access-message" data-shown-when="members roles">
								<label for="localform_access_message"><?php esc_html_e( 'Message for people who cannot fill it in', 'localform' ); ?></label>
								<textarea name="access_message" id="localform_access_message" data-richtext="1" rows="2" placeholder="<?php esc_attr_e( 'Shown instead of the form to someone who is not allowed to fill it in.', 'localform' ); ?>"><?php echo esc_textarea( $access_message ); ?></textarea>
								<span class="description"><?php esc_html_e( 'Leave empty for the default. Someone who is simply not signed in also gets a Sign in button; someone signed in with the wrong role does not, since it would only bring them back here.', 'localform' ); ?></span>
							</p>
						</div>
						</div>

						<div <?php Builder_Features::print_card_attributes( 'limits' ); ?> id="localform-section-limits">
						<h3><?php esc_html_e( 'Registration Limits', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p>
								<?php // Always posted, so unticking it is stored as the choice it is. ?>
								<input type="hidden" name="accepting_responses" value="0">
								<label class="localform-toggle" for="localform_accepting_responses">
									<input type="checkbox" class="localform-switch-input" id="localform_accepting_responses" name="accepting_responses" value="1" <?php checked( $accepting_responses ); ?>>
									<?php esc_html_e( 'Accepting responses', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Off shows the closed message instead of the form, whatever the dates below say. Responses already collected are untouched.', 'localform' ); ?></span>
							</p>
							<?php // A cap, a countdown and an opening date all describe a form that is
							// taking answers. With "Accepting responses" off none of them is doing
							// anything, so they step aside - the closed message below does not, since
							// that is the one thing a closed form still shows. ?>
							<div data-localform-shown-when="localform_accepting_responses">
							<p>
								<label for="localform_max_submissions"><?php esc_html_e( 'Maximum registrations', 'localform' ); ?></label>
								<input type="number" name="max_submissions" id="localform_max_submissions" value="<?php echo esc_attr( $max_submissions ); ?>" min="1" step="1">
								<span class="description"><?php esc_html_e( 'Leave empty for unlimited. Requires "Save submissions in WordPress".', 'localform' ); ?></span>
							</p>
							<p>
								<?php // Always posted, so unticking it is stored as the choice it is. ?>
								<input type="hidden" name="show_places_left" value="0">
								<label class="localform-toggle" for="localform_show_places_left">
									<input type="checkbox" class="localform-switch-input" id="localform_show_places_left" name="show_places_left" value="1" <?php checked( $show_places_left ); ?>>
									<?php esc_html_e( 'Show how many places are left', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Prints "12 places left" with the event facts, counting down as registrations arrive. Off by default: on an event with two hundred seats and three registrations, saying so in public advertises how empty it is.', 'localform' ); ?></span>
							</p>
							<p>
								<label for="localform_registration_opens"><?php esc_html_e( 'Registration opens', 'localform' ); ?></label>
								<input type="datetime-local" name="registration_opens" id="localform_registration_opens" value="<?php echo esc_attr( $registration_opens ); ?>">
							</p>
							<p>
								<label for="localform_registration_closes"><?php esc_html_e( 'Registration closes', 'localform' ); ?></label>
								<input type="datetime-local" name="registration_closes" id="localform_registration_closes" value="<?php echo esc_attr( $registration_closes ); ?>">
									<span class="description"><?php esc_html_e( 'Shown in your browser\'s date format, interpreted in the site timezone.', 'localform' ); ?></span>
							</p>
							</div>
							<p>
								<label for="localform_closed_message"><?php esc_html_e( 'Closed message', 'localform' ); ?></label>
								<textarea name="closed_message" id="localform_closed_message" data-richtext="1" rows="2" placeholder="<?php esc_attr_e( 'Shown instead of the form when registration is closed or full.', 'localform' ); ?>"><?php echo esc_textarea( $closed_message ); ?></textarea>
								<span class="description"><?php esc_html_e( 'Leave empty to use the default messages.', 'localform' ); ?></span>
							</p>
						</div>
						</div>

						<div <?php Builder_Features::print_card_attributes( 'spam', '', 'localform_security_override' ); ?> id="localform-section-spam">
						<h3><?php esc_html_e( 'Spam Protection', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p>
								<?php // Always posted, so switching the override back off is stored as the choice it is. ?>
								<input type="hidden" name="security[submitted]" value="1">
								<label class="localform-toggle" for="localform_security_override">
									<input type="checkbox" class="localform-switch-input" id="localform_security_override" name="security[override]" value="1" <?php checked( $security_override ); ?>>
									<?php esc_html_e( 'Give this form its own spam settings', 'localform' ); ?>
								</label>
								<span class="description">
									<?php esc_html_e( 'Off means the form follows Settings - Security, which is right for almost every form. Switch it on for the exceptions: a form your colleagues all fill in from one office address, or the one public form that keeps getting hit.', 'localform' ); ?>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-settings&section=security' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the site settings', 'localform' ); ?></a>
								</span>
							</p>
							<div class="localform-security-settings">
								<p>
									<label class="localform-toggle" for="localform_security_honeypot">
										<input type="checkbox" class="localform-switch-input" id="localform_security_honeypot" name="security[enable_honeypot]" value="1" <?php checked( ! empty( $security['enable_honeypot'] ) ); ?>>
										<?php esc_html_e( 'Enable honeypot field', 'localform' ); ?>
									</label>
								</p>
								<p>
									<label class="localform-toggle" for="localform_security_bot_token">
										<input type="checkbox" class="localform-switch-input" id="localform_security_bot_token" name="security[enable_bot_token]" value="1" <?php checked( ! empty( $security['enable_bot_token'] ) ); ?>>
										<?php esc_html_e( 'Require a browser check', 'localform' ); ?>
									</label>
								</p>
								<p>
									<label for="localform_security_min_fill"><?php esc_html_e( 'Minimum fill time', 'localform' ); ?></label>
									<input type="number" id="localform_security_min_fill" name="security[min_fill_seconds]" value="<?php echo esc_attr( (string) (int) ( $security['min_fill_seconds'] ?? 3 ) ); ?>" min="0" max="600" step="1" class="small-text">
									<?php esc_html_e( 'seconds', 'localform' ); ?>
								</p>
								<p>
									<label class="localform-toggle" for="localform_security_rate_limit">
										<input type="checkbox" class="localform-switch-input" id="localform_security_rate_limit" name="security[rate_limit_enabled]" value="1" <?php checked( ! empty( $security['rate_limit_enabled'] ) ); ?>>
										<?php esc_html_e( 'Limit submissions per IP address', 'localform' ); ?>
									</label>
								</p>
								<p>
									<label for="localform_security_rate_max"><?php esc_html_e( 'Max submissions', 'localform' ); ?></label>
									<input type="number" id="localform_security_rate_max" name="security[rate_limit_max_attempts]" value="<?php echo esc_attr( (string) (int) ( $security['rate_limit_max_attempts'] ?? 10 ) ); ?>" min="1" step="1" class="small-text">
									<?php esc_html_e( 'per', 'localform' ); ?>
									<input type="number" id="localform_security_rate_window" name="security[rate_limit_window]" value="<?php echo esc_attr( (string) (int) ( $security['rate_limit_window'] ?? 3600 ) ); ?>" min="60" step="60" class="small-text">
									<?php esc_html_e( 'seconds', 'localform' ); ?>
								</p>
								<p>
									<label class="localform-toggle" for="localform_security_duplicate">
										<input type="checkbox" class="localform-switch-input" id="localform_security_duplicate" name="security[duplicate_check_enabled]" value="1" <?php checked( ! empty( $security['duplicate_check_enabled'] ) ); ?>>
										<?php esc_html_e( 'Block repeated identical submissions', 'localform' ); ?>
									</label>
									<input type="hidden" name="security[duplicate_check_window]" value="<?php echo esc_attr( (string) (int) ( $security['duplicate_check_window'] ?? 300 ) ); ?>">
								</p>
								<p>
									<label class="localform-toggle" for="localform_security_content_filter">
										<input type="checkbox" class="localform-switch-input" id="localform_security_content_filter" name="security[content_filter_enabled]" value="1" <?php checked( ! empty( $security['content_filter_enabled'] ) ); ?>>
										<?php esc_html_e( 'Check what was submitted', 'localform' ); ?>
									</label>
								</p>
								<p>
									<label for="localform_security_max_links"><?php esc_html_e( 'Maximum links', 'localform' ); ?></label>
									<input type="number" id="localform_security_max_links" name="security[max_links]" value="<?php echo esc_attr( (string) (int) ( $security['max_links'] ?? 5 ) ); ?>" min="0" step="1" class="small-text">
									<span class="description"><?php esc_html_e( 'The blocked word, email domain and IP lists stay site-wide.', 'localform' ); ?></span>
								</p>
								<p>
									<label for="localform_security_captcha_mode"><?php esc_html_e( 'Challenge', 'localform' ); ?></label>
									<select id="localform_security_captcha_mode" name="security[captcha_mode]">
										<option value="off" <?php selected( $security['captcha_mode'] ?? 'off', 'off' ); ?>><?php esc_html_e( 'Never', 'localform' ); ?></option>
										<option value="escalate" <?php selected( $security['captcha_mode'] ?? 'off', 'escalate' ); ?>><?php esc_html_e( 'Only after repeated spam signals', 'localform' ); ?></option>
										<option value="always" <?php selected( $security['captcha_mode'] ?? 'off', 'always' ); ?>><?php esc_html_e( 'On every submission', 'localform' ); ?></option>
									</select>
									<span class="description">
										<?php
										echo Captcha::is_configured()
											? esc_html__( 'Uses the provider and keys from the site settings.', 'localform' )
											: esc_html__( 'No challenge provider is set up yet, so this has no effect until one is added in Settings - Security.', 'localform' );
										?>
									</span>
								</p>
							</div>
						</div>
						</div>

						<div <?php Builder_Features::print_card_attributes( 'quiz', '', 'localform_quiz_enabled' ); ?> id="localform-section-quiz">
						<h3><?php esc_html_e( 'Quiz', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<?php // Always posted, so unticking every switch below is stored as the choice it is rather than read as "never configured". ?>
							<input type="hidden" name="quiz[configured]" value="1">
							<p>
								<label class="localform-toggle" for="localform_quiz_enabled">
									<input type="checkbox" class="localform-switch-input" id="localform_quiz_enabled" name="quiz[enabled]" value="1" <?php checked( ! empty( $quiz['enabled'] ) ); ?>>
									<?php esc_html_e( 'Grade this form as a quiz', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Adds an answer key to every multiple choice, dropdown, checkbox, short text and number question. Questions you leave without one are asked but not marked.', 'localform' ); ?></span>
							</p>
							<div class="localform-quiz-settings">
								<p>
									<label for="localform_quiz_pass_mark"><?php esc_html_e( 'Pass mark', 'localform' ); ?></label>
									<input type="number" name="quiz[pass_mark]" id="localform_quiz_pass_mark" value="<?php echo esc_attr( (string) ( $quiz['pass_mark'] ?: '' ) ); ?>" min="0" max="100" step="1" class="small-text">
									<span class="description"><?php esc_html_e( 'Percentage needed to pass. Leave empty to report a score without passing or failing anyone.', 'localform' ); ?></span>
								</p>
								<p>
									<label class="localform-toggle" for="localform_quiz_show_score">
										<input type="checkbox" class="localform-switch-input" id="localform_quiz_show_score" name="quiz[show_score]" value="1" <?php checked( ! empty( $quiz['show_score'] ) ); ?>>
										<?php esc_html_e( 'Show the score after submitting', 'localform' ); ?>
									</label>
								</p>
								<p>
									<label class="localform-toggle" for="localform_quiz_show_answers">
										<input type="checkbox" class="localform-switch-input" id="localform_quiz_show_answers" name="quiz[show_answers]" value="1" <?php checked( ! empty( $quiz['show_answers'] ) ); ?>>
										<?php esc_html_e( 'Show which answers were right, and why', 'localform' ); ?>
									</label>
									<span class="description"><?php esc_html_e( 'Lists every marked question with the answer given, the correct one, and the explanation you wrote for it. Switch it off for a test people may retake.', 'localform' ); ?></span>
								</p>
								<p>
									<label class="localform-toggle" for="localform_quiz_email_score">
										<input type="checkbox" class="localform-switch-input" id="localform_quiz_email_score" name="quiz[email_score]" value="1" <?php checked( ! empty( $quiz['email_score'] ) ); ?>>
										<?php esc_html_e( 'Include the score in the confirmation email', 'localform' ); ?>
									</label>
									<span class="description"><?php esc_html_e( 'Only sent when the confirmation email below is switched on. Gives the person a record of their result.', 'localform' ); ?></span>
								</p>
								<p class="description">
									<?php esc_html_e( 'Scores are worked out from the answer key each time they are read, never stored. Correcting a key re-marks the responses you already have.', 'localform' ); ?>
								</p>
							</div>
						</div>
						</div>

						<?php if ( ! Settings::emails_enabled() ) : ?>
						<div <?php Builder_Features::print_card_attributes( 'notifications' ); ?> id="localform-section-notifications">
						<h3><?php esc_html_e( 'Email Notifications', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p class="description">
								<?php esc_html_e( 'Notification emails are switched off for the whole site, so there is nothing to configure here.', 'localform' ); ?>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-settings&section=email' ) ); ?>"><?php esc_html_e( 'Turn them back on under Settings - Email.', 'localform' ); ?></a>
							</p>
						</div>
						</div>
						<?php else : ?>
						<div <?php Builder_Features::print_card_attributes( 'notifications' ); ?> id="localform-section-notifications">
						<h3><?php esc_html_e( 'Email Notifications', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p>
								<label class="localform-toggle" for="localform_notify_admin">
									<input type="checkbox" class="localform-switch-input" id="localform_notify_admin" name="notifications[admin_enabled]" value="1" <?php checked( ! empty( $notifications['admin_enabled'] ) ); ?>>
									<?php esc_html_e( 'Email the admin on each registration', 'localform' ); ?>
								</label>
							</p>
							<p data-localform-shown-when="localform_notify_admin">
								<label for="localform_notify_admin_email"><?php esc_html_e( 'Admin notification email', 'localform' ); ?></label>
								<input type="email" multiple name="notifications[admin_email]" id="localform_notify_admin_email" value="<?php echo esc_attr( $notifications['admin_email'] ?? '' ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
								<span class="description">
									<?php
									printf(
										/* translators: %d: maximum number of admin notification recipients. */
										esc_html__( 'Separate several addresses with commas, up to %d. Leave empty to use the site admin email.', 'localform' ),
										(int) Form::MAX_NOTIFICATION_RECIPIENTS
									);
									?>
								</span>
							</p>
							<p>
								<label class="localform-toggle" for="localform_confirmation_enabled">
									<input type="checkbox" class="localform-switch-input" id="localform_confirmation_enabled" name="notifications[confirmation_enabled]" value="1" <?php checked( ! empty( $notifications['confirmation_enabled'] ) ); ?>>
									<?php esc_html_e( 'Send a confirmation email to the registrant', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Sent to the first email field, or the field named below.', 'localform' ); ?></span>
							</p>
							<?php // Subject, message and the calendar file are all parts of one email.
							// They have nothing to say until it is being sent, and they kept saying it
							// anyway: five controls under a switch that was off. ?>
							<div data-localform-shown-when="localform_confirmation_enabled">
							<p>
								<label for="localform_confirmation_field"><?php esc_html_e( 'Registrant email field name', 'localform' ); ?></label>
								<input type="text" name="notifications[confirmation_field]" id="localform_confirmation_field" value="<?php echo esc_attr( $notifications['confirmation_field'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. email', 'localform' ); ?>">
							</p>
							<p>
								<label for="localform_confirmation_subject"><?php esc_html_e( 'Confirmation subject', 'localform' ); ?></label>
								<input type="text" name="notifications[confirmation_subject]" id="localform_confirmation_subject" value="<?php echo esc_attr( $notifications['confirmation_subject'] ?? '' ); ?>" placeholder="<?php esc_attr_e( 'Your registration for {form_title}', 'localform' ); ?>">
							</p>
							<p>
								<label for="localform_confirmation_message"><?php esc_html_e( 'Confirmation message', 'localform' ); ?></label>
								<textarea name="notifications[confirmation_message]" id="localform_confirmation_message" rows="4" placeholder="<?php esc_attr_e( 'Thank you for your registration.', 'localform' ); ?>"><?php echo esc_textarea( $notifications['confirmation_message'] ?? '' ); ?></textarea>
								<span class="description"><?php esc_html_e( 'Placeholders: {form_title}, {event_date}, {event_when}, {event_time}, {event_location}, {event_url}, or any field name in braces, e.g. {first_name}. A summary of the submission is appended automatically.', 'localform' ); ?></span>
							</p>
							<p>
								<label class="localform-toggle" for="localform_confirmation_ics">
									<input type="checkbox" class="localform-switch-input" id="localform_confirmation_ics" name="notifications[confirmation_ics]" value="1" <?php checked( ! empty( $notifications['confirmation_ics'] ) ); ?>>
									<?php esc_html_e( 'Attach a calendar invitation (.ics)', 'localform' ); ?>
								</label>
								<span class="description"><?php esc_html_e( 'Lets the registrant add the event to their own calendar from the confirmation email. Only attached when the form has an event date; an event without a time is added as an all-day event.', 'localform' ); ?></span>
							</p>
							</div>
						</div>
						</div>
						<?php endif; ?>

						<?php // Hidden in light mode, never dropped: its inputs still post, so a form keeps its custom fields (and any Pro override written into them). ?>
						<div <?php Builder_Features::print_card_attributes( 'custom_fields', 'localform-advanced-setting' ); ?> id="localform-section-custom-fields">
						<h3><?php esc_html_e( 'Custom Fields', 'localform' ); ?></h3>
						<div class="localform-form-settings">
							<p class="description"><?php esc_html_e( 'These key-value pairs are sent to the webhook but are not shown in the form.', 'localform' ); ?></p>
							<div class="localform-custom-fields-list">
								<?php foreach ( $custom_fields as $key => $value ) : ?>
									<?php self::render_admin_custom_field( $key, $value ); ?>
								<?php endforeach; ?>
							</div>
							<button type="button" class="button localform-add-custom-field"><?php esc_html_e( 'Add custom field', 'localform' ); ?></button>
						</div>
						</div>

							</div>
						</div>
					</div>

				</div>
			</form>
		</div>
			<?php
		}

	/**
	 * Renders the builder's "Responses" tabpanel - the same per-question
	 * summary shown on the standalone Responses admin page, so it's visible
	 * without leaving the builder. Renders nothing for an unsaved form
	 * (there is nothing to summarize yet); the top-bar tab is disabled in
	 * that case too.
	 *
	 * @param object|null $form    The form record, or null if unsaved.
	 * @param int         $form_id The form's ID (0 if unsaved).
	 */
	private static function render_responses_tab( ?object $form, int $form_id ): void {
		if ( ! $form ) {
			return;
		}
		?>
		<!-- Responses tab -->
		<div class="localform-builder-tabpanel" data-tabpanel="responses" hidden>
			<div class="localform-builder-responses">
				<div class="localform-builder-responses-inner">
					<?php if ( ! $form->save_submissions ) : ?>
						<div class="notice notice-info inline">
							<p><?php esc_html_e( 'Responses are not stored for this form (webhook-only mode). Check the webhook logs to verify deliveries.', 'localform' ); ?></p>
						</div>
					<?php endif; ?>
					<?php self::render_response_summary( $form ); ?>
					<p class="localform-responses-more">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-submissions&form_id=' . $form_id . '&view=individual' ) ); ?>"><?php esc_html_e( 'View individual responses and export XLSX', 'localform' ); ?> →</a>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	public static function render_admin_custom_field( string $key = '', string $value = '' ): void {
		?>
		<div class="localform-custom-field-row">
			<input type="text" name="custom_fields[key][]" value="<?php echo esc_attr( $key ); ?>" placeholder="<?php esc_attr_e( 'Key', 'localform' ); ?>">
			<input type="text" name="custom_fields[value][]" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php esc_attr_e( 'Value', 'localform' ); ?>">
			<button type="button" class="button localform-remove-custom-field"><span class="dashicons dashicons-no-alt"></span></button>
		</div>
		<?php
	}

	public static function render_admin_field( array $field = [] ): void {
		$field = wp_parse_args(
			$field,
			[
				'id'          => uniqid( 'field_' ),
				'label'       => '',
				'name'        => '',
				'type'        => 'text',
				'required'    => false,
				'placeholder' => '',
				'options'     => [],
				'content'     => '',
				'images'      => [],
				'min_value'   => '',
				'max_value'   => '',
				'number_step' => '',
				'max_length'  => '',
				'rating_min'  => 1,
				'rating_max'  => 5,
				'rating_style' => 'numbers',
				'matrix_rows'        => [],
				'allocation_total'   => Matrix::DEFAULT_TOTAL,
				'allocation_unit'    => '',
				'slider_step'        => 1,
				'slider_min_label'   => '',
				'slider_max_label'   => '',
				'likert_scale'       => Likert::DEFAULT_SCALE,
				'likert_points'      => Likert::DEFAULT_POINTS,
				'likert_labels'      => [],
				'likert_na'          => false,
				'matrix_require_all' => true,
				'date_range_both_required' => true,
				'quiz_answers'  => [],
				'quiz_points'   => 1,
				'quiz_feedback' => '',
			]
		);

		$is_consent     = 'consent' === $field['type'];
		$is_text_block  = 'text_block' === $field['type'];
		$is_image_block = 'image_block' === $field['type'];
		$is_section     = 'section' === $field['type'];
		$is_static      = in_array( $field['type'], Form::static_field_types(), true );
		$is_gradable    = Quiz::is_gradable_type( (string) $field['type'] );
		// The answer key of a choice question lives on its option rows; a
		// free-text one is typed out. Both are rendered whatever quiz mode is
		// set to, and hidden with CSS while it is off - so saving a form that
		// is not currently a quiz never wipes the key it was given.
		$quiz_answers   = array_map( 'strval', (array) $field['quiz_answers'] );

		ob_start();
		?>
		<div class="localform-field-card<?php echo $is_static ? ' is-static-block' : ''; ?><?php echo $is_text_block ? ' is-text-block' : ''; ?><?php echo $is_image_block ? ' is-image-block' : ''; ?><?php echo $is_section ? ' is-section' : ''; ?>" data-field-id="<?php echo esc_attr( $field['id'] ); ?>">
			<div class="localform-field-card-inner">
				<div class="localform-field-header">
					<div class="localform-field-handle" title="<?php esc_attr_e( 'Drag to reorder', 'localform' ); ?>"></div>
				</div>

				<input type="hidden" name="fields[<?php echo esc_attr( $field['id'] ); ?>][id]" value="<?php echo esc_attr( $field['id'] ); ?>">

				<div class="localform-field-body">
					<div class="localform-field-row localform-field-row--question">
						<div class="localform-field-question">
							<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][label]" value="<?php echo esc_attr( $field['label'] ); ?>" placeholder="<?php echo esc_attr( $is_section ? __( 'Section title', 'localform' ) : ( $is_static ? __( 'Heading (optional)', 'localform' ) : __( 'Question', 'localform' ) ) ); ?>" class="localform-field-label-input">
						</div>
						<div class="localform-field-type">
							<select name="fields[<?php echo esc_attr( $field['id'] ); ?>][type]" class="localform-field-type-select">
								<?php foreach ( Form::allowed_field_types() as $type ) : ?>
									<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $field['type'], $type ); ?>><?php echo esc_html( localform_admin_field_label( $type ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
						<div class="localform-field-actions">
							<div class="localform-field-menu-wrap">
								<button type="button" class="localform-field-menu-toggle" title="<?php esc_attr_e( 'Field settings', 'localform' ); ?>">
									<span class="dashicons dashicons-ellipsis"></span>
								</button>
								<div class="localform-field-menu">
									<button type="button" class="localform-field-menu-item localform-toggle-name-visibility">
										<span><?php esc_html_e( 'Show field name', 'localform' ); ?></span>
										<span class="dashicons dashicons-yes"></span>
									</button>
									<button type="button" class="localform-field-menu-item localform-duplicate-field">
										<span><?php esc_html_e( 'Duplicate', 'localform' ); ?></span>
										<span class="dashicons dashicons-admin-page"></span>
									</button>
								</div>
							</div>
							<button type="button" class="localform-remove-field" title="<?php esc_attr_e( 'Delete question', 'localform' ); ?>">
								<span class="dashicons dashicons-trash"></span>
							</button>
						</div>
					</div>

					<div class="localform-field-row localform-field-row--name">
						<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][name]" value="<?php echo esc_attr( $field['name'] ); ?>" placeholder="<?php esc_attr_e( 'Field name (used in database)', 'localform' ); ?>" class="localform-field-name-input" required>
					</div>

					<div class="localform-field-row localform-field-row--placeholder">
						<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][placeholder]" value="<?php echo esc_attr( $field['placeholder'] ); ?>" placeholder="<?php esc_attr_e( 'Placeholder text', 'localform' ); ?>">
					</div>

<?php if ( $is_text_block || $is_section || $is_consent ) : ?>
					<div class="localform-field-row localform-field-row--content">
						<?php
						if ( $is_section ) {
							$content_placeholder = __( 'Section description (optional)', 'localform' );
						} elseif ( $is_consent ) {
							$content_placeholder = __( 'I agree that my answers are stored on this site.', 'localform' );
						} else {
							$content_placeholder = __( 'Write your text here…', 'localform' );
						}
						?>
						<textarea name="fields[<?php echo esc_attr( $field['id'] ); ?>][content]" data-richtext="1" rows="<?php echo $is_consent ? 2 : 4; ?>" placeholder="<?php echo esc_attr( $content_placeholder ); ?>"><?php echo esc_textarea( $field['content'] ); ?></textarea>
						<?php if ( $is_consent ) : ?>
							<p class="description"><?php esc_html_e( 'Shown next to the tick box. Links are allowed - point one at your privacy policy.', 'localform' ); ?></p>
						<?php endif; ?>
						</div>
					<?php endif; ?>

					<?php if ( $is_image_block ) : ?>
						<div class="localform-field-row localform-field-row--images">
							<div class="localform-image-block-preview">
								<?php foreach ( (array) $field['images'] as $image_id ) : ?>
									<?php
									$image_id = (int) $image_id;
									$thumb    = wp_get_attachment_image( $image_id, 'thumbnail' );
									if ( ! $thumb ) {
										continue;
									}
									?>
									<div class="localform-image-block-item" data-id="<?php echo esc_attr( (string) $image_id ); ?>">
										<?php echo $thumb; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() output is already escaped by core. ?>
										<button type="button" class="localform-image-block-remove" title="<?php esc_attr_e( 'Remove image', 'localform' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
										<input type="hidden" name="fields[<?php echo esc_attr( $field['id'] ); ?>][images][]" value="<?php echo esc_attr( (string) $image_id ); ?>">
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" class="button localform-image-block-select"><?php esc_html_e( 'Select Images', 'localform' ); ?></button>
						</div>
					<?php endif; ?>

					<?php if ( in_array( $field['type'], [ 'dropdown', 'checkbox', 'radio', 'grid', 'checkbox_grid' ], true ) ) : ?>
						<div class="localform-field-options">
							<label><?php echo esc_html( in_array( $field['type'], [ 'grid', 'checkbox_grid' ], true ) ? __( 'Columns', 'localform' ) : __( 'Options', 'localform' ) ); ?></label>
							<div class="localform-options-list">
								<?php foreach ( array_values( (array) $field['options'] ) as $option_index => $option ) : ?>
									<div class="localform-option-row">
										<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][options][]" value="<?php echo esc_attr( $option ); ?>" placeholder="<?php esc_attr_e( 'Option', 'localform' ); ?>">
										<?php // Posted by index, not by text: an option can be renamed in the same save that marks it correct. ?>
										<label class="localform-option-correct" title="<?php esc_attr_e( 'Correct answer', 'localform' ); ?>">
											<input type="checkbox" name="fields[<?php echo esc_attr( $field['id'] ); ?>][quiz_correct][]" value="<?php echo esc_attr( (string) $option_index ); ?>" <?php checked( in_array( (string) $option, $quiz_answers, true ) ); ?>>
											<span class="dashicons dashicons-yes"></span>
											<span class="screen-reader-text"><?php esc_html_e( 'Correct answer', 'localform' ); ?></span>
										</label>
										<button type="button" class="localform-remove-option"><span class="dashicons dashicons-no-alt"></span></button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" class="button localform-add-option"><?php esc_html_e( 'Add option', 'localform' ); ?></button>
						</div>
					<?php endif; ?>

					<?php if ( 'number' === $field['type'] ) : ?>
						<div class="localform-field-row localform-field-row--range">
							<label><?php esc_html_e( 'Range', 'localform' ); ?></label>
							<div class="localform-range-inputs">
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][min_value]" value="<?php echo esc_attr( (string) ( $field['min_value'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Min', 'localform' ); ?>" step="any">
								<span class="localform-range-sep">–</span>
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][max_value]" value="<?php echo esc_attr( (string) ( $field['max_value'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Max', 'localform' ); ?>" step="any">
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][number_step]" value="<?php echo esc_attr( (string) ( $field['number_step'] ?? '' ) ); ?>" min="0" step="any" aria-label="<?php esc_attr_e( 'Step', 'localform' ); ?>" placeholder="<?php esc_attr_e( 'Step', 'localform' ); ?>">
							</div>
						</div>
					<?php endif; ?>

					<?php if ( 'rating' === $field['type'] ) : ?>
						<div class="localform-field-row localform-field-row--rating<?php echo 'nps' === ( $field['rating_style'] ?? '' ) ? ' is-nps' : ''; ?>">
							<label><?php esc_html_e( 'Rating scale', 'localform' ); ?></label>
							<div class="localform-range-inputs">
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][rating_min]" value="<?php echo esc_attr( (string) ( $field['rating_min'] ?? 1 ) ); ?>" min="0" max="9" step="1">
								<span class="localform-range-sep">–</span>
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][rating_max]" value="<?php echo esc_attr( (string) ( $field['rating_max'] ?? 5 ) ); ?>" min="1" max="10" step="1">
							</div>
							<select name="fields[<?php echo esc_attr( $field['id'] ); ?>][rating_style]" aria-label="<?php esc_attr_e( 'Rating style', 'localform' ); ?>">
								<option value="numbers" <?php selected( $field['rating_style'] ?? 'numbers', 'numbers' ); ?>><?php esc_html_e( 'Numbers', 'localform' ); ?></option>
								<option value="stars" <?php selected( $field['rating_style'] ?? 'numbers', 'stars' ); ?>><?php esc_html_e( 'Stars', 'localform' ); ?></option>
								<option value="nps" <?php selected( $field['rating_style'] ?? 'numbers', 'nps' ); ?>><?php esc_html_e( 'Net Promoter Score', 'localform' ); ?></option>
							</select>
							<?php // Drawn by the builder script: what the scale will look like to whoever answers it. ?>
							<div class="localform-rating-preview" aria-hidden="true"></div>
						</div>
					<?php endif; ?>

					<?php if ( Matrix::is_matrix( (string) $field['type'] ) ) : ?>
						<?php self::render_admin_field_matrix( $field ); ?>
					<?php endif; ?>

					<?php if ( 'allocation' === $field['type'] ) : ?>
						<div class="localform-field-row localform-field-row--allocation">
							<label for="localform-allocation-total-<?php echo esc_attr( $field['id'] ); ?>"><?php esc_html_e( 'Total to share out', 'localform' ); ?></label>
							<input type="number" class="localform-allocation-total" id="localform-allocation-total-<?php echo esc_attr( $field['id'] ); ?>" name="fields[<?php echo esc_attr( $field['id'] ); ?>][allocation_total]" value="<?php echo esc_attr( (string) ( $field['allocation_total'] ?? Matrix::DEFAULT_TOTAL ) ); ?>" min="1" step="1">
							<input type="text" class="localform-allocation-unit" name="fields[<?php echo esc_attr( $field['id'] ); ?>][allocation_unit]" value="<?php echo esc_attr( (string) ( $field['allocation_unit'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Unit (optional)', 'localform' ); ?>">
						</div>
					<?php endif; ?>

					<?php if ( 'slider' === $field['type'] ) : ?>
						<div class="localform-field-row localform-field-row--slider">
							<label><?php esc_html_e( 'Slider', 'localform' ); ?></label>
							<div class="localform-range-inputs">
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][min_value]" value="<?php echo esc_attr( (string) ( $field['min_value'] ?? 0 ) ); ?>" placeholder="<?php esc_attr_e( 'Min', 'localform' ); ?>" step="any" aria-label="<?php esc_attr_e( 'Lowest value', 'localform' ); ?>">
								<span class="localform-range-sep">–</span>
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][max_value]" value="<?php echo esc_attr( (string) ( $field['max_value'] ?? 100 ) ); ?>" placeholder="<?php esc_attr_e( 'Max', 'localform' ); ?>" step="any" aria-label="<?php esc_attr_e( 'Highest value', 'localform' ); ?>">
								<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][slider_step]" value="<?php echo esc_attr( (string) ( $field['slider_step'] ?? 1 ) ); ?>" min="0" step="any" aria-label="<?php esc_attr_e( 'Step', 'localform' ); ?>" placeholder="<?php esc_attr_e( 'Step', 'localform' ); ?>">
							</div>
							<div class="localform-range-inputs">
								<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][slider_min_label]" value="<?php echo esc_attr( (string) ( $field['slider_min_label'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Label at the low end (optional)', 'localform' ); ?>">
								<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][slider_max_label]" value="<?php echo esc_attr( (string) ( $field['slider_max_label'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Label at the high end (optional)', 'localform' ); ?>">
							</div>
							<?php // Drawn by the builder script: the track as it will be dragged. ?>
							<div class="localform-slider-preview" aria-hidden="true"></div>
						</div>
					<?php endif; ?>

					<?php if ( 'date_range' === $field['type'] ) : ?>
						<div class="localform-field-row localform-field-row--daterange">
							<label class="localform-required-toggle">
								<input type="checkbox" class="localform-switch-input" name="fields[<?php echo esc_attr( $field['id'] ); ?>][date_range_both_required]" value="1" <?php checked( ! isset( $field['date_range_both_required'] ) || $field['date_range_both_required'] ); ?>>
								<span><?php esc_html_e( 'Require both start and end date', 'localform' ); ?></span>
							</label>
						</div>
					<?php endif; ?>

					<?php if ( $is_gradable ) : ?>
						<?php self::render_admin_field_quiz( $field, $quiz_answers ); ?>
					<?php endif; ?>
				</div>

				<div class="localform-field-footer">
					<label class="localform-required-toggle">
						<input type="checkbox" class="localform-switch-input" name="fields[<?php echo esc_attr( $field['id'] ); ?>][required]" value="1" <?php checked( $field['required'] ); ?>>
						<span><?php esc_html_e( 'Required', 'localform' ); ?></span>
					</label>
					<?php
					/*
					 * Down here with Required, rather than up among the
					 * question's own settings, for the same reason the Pro
					 * condition and prefill toggles are: this is something you
					 * set *about* a question, not part of asking it.
					 *
					 * It also earns its keep by being where the footer is -
					 * only on the card being worked on. It applies to text,
					 * long text, email and phone, so as a row it would be the
					 * most repeated control in the builder and the least used
					 * one: almost every question should keep its type's own
					 * default, and this is for the one answer that has to be
					 * short, or the one that has to be much longer than usual.
					 */
					if ( in_array( $field['type'], [ 'text', 'textarea', 'email', 'phone' ], true ) ) :
						?>
						<label class="localform-maxlength-control" title="<?php esc_attr_e( 'Characters. Leave empty for the default for this field type.', 'localform' ); ?>">
							<span><?php esc_html_e( 'Maximum length', 'localform' ); ?></span>
							<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][max_length]" value="<?php echo esc_attr( ! empty( $field['max_length'] ) ? (string) (int) $field['max_length'] : '' ); ?>" min="1" step="1" placeholder="<?php esc_attr_e( 'Default', 'localform' ); ?>">
						</label>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
		echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered markup above is built entirely from esc_*()'d values.
	}

	/**
	 * The statements of one matrix question, and - on a Likert - the scale they
	 * are answered on. A grid takes its columns from the options editor above
	 * instead, the same editor every other choice question uses.
	 *
	 * The statement rows carry a hidden id alongside their wording, and that
	 * id is the whole point: it is what answers are stored against, so
	 * rewording a statement keeps the answers already collected attached to
	 * it. A row added in the builder posts an empty id and is given one on
	 * save.
	 *
	 * What is rendered here is the question's data: the statements, the scale
	 * it is asked on, and the two toggles. The grid *around* them - the column
	 * headings and the answer dots that make this look like the question it
	 * will become - is drawn by the builder script over this markup, because
	 * how many columns there are follows from the scale and changes as it is
	 * chosen. Without the script the inputs still stand on their own and still
	 * save, which is why the custom labels are stored in a hidden list here
	 * rather than only existing as the headings the script draws.
	 *
	 * @param array $field The field definition, already defaulted.
	 */
	public static function render_admin_field_matrix( array $field ): void {
		$rows        = Matrix::rows( $field );
		$scale       = (string) ( $field['likert_scale'] ?? Likert::DEFAULT_SCALE );
		$is_custom   = 'custom' === $scale;
		$custom      = array_values( array_map( 'strval', (array) ( $field['likert_labels'] ?? [] ) ) );
		$type        = (string) $field['type'];
		$is_likert   = Likert::TYPE === $type;
		$lists_items = in_array( $type, [ 'ranking', 'allocation' ], true );

		$has_rows = (bool) $rows;

		// An unsaved question starts with somewhere to type, not with an empty
		// list and a button to press first.
		if ( ! $rows ) {
			$rows = [
				[ 'id' => '', 'label' => '' ],
				[ 'id' => '', 'label' => '' ],
				[ 'id' => '', 'label' => '' ],
			];
		}
		?>
		<div class="localform-field-matrix<?php echo $is_custom ? ' is-custom-scale' : ''; ?><?php echo $has_rows ? '' : ' has-no-statements'; ?>" data-matrix-type="<?php echo esc_attr( $type ); ?>">
			<label>
				<?php
				echo esc_html(
					$lists_items
						? __( 'Items', 'localform' )
						: __( 'Statements', 'localform' )
				);
				?>
			</label>

			<?php if ( $is_likert ) : ?>
			<div class="localform-field-row localform-field-row--likert-scale">
				<label for="localform-likert-scale-<?php echo esc_attr( $field['id'] ); ?>"><?php esc_html_e( 'Scale', 'localform' ); ?></label>
				<select id="localform-likert-scale-<?php echo esc_attr( $field['id'] ); ?>" name="fields[<?php echo esc_attr( $field['id'] ); ?>][likert_scale]" class="localform-likert-scale-select">
					<?php foreach ( Likert::presets() as $slug => $preset ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $scale, $slug ); ?>><?php echo esc_html( (string) $preset['label'] ); ?></option>
					<?php endforeach; ?>
					<option value="custom" <?php selected( $scale, 'custom' ); ?>><?php esc_html_e( 'Custom', 'localform' ); ?></option>
				</select>
				<select name="fields[<?php echo esc_attr( $field['id'] ); ?>][likert_points]" class="localform-likert-points-select" aria-label="<?php esc_attr_e( 'Points on the scale', 'localform' ); ?>">
					<?php foreach ( Likert::preset_widths() as $width ) : ?>
						<option value="<?php echo esc_attr( (string) $width ); ?>" <?php selected( (int) ( $field['likert_points'] ?? Likert::DEFAULT_POINTS ), $width ); ?>>
							<?php
							printf(
								/* translators: %d: number of points on a Likert scale. */
								esc_html( _n( '%d point', '%d points', $width, 'localform' ) ),
								(int) $width
							);
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php endif; ?>

			<div class="localform-matrix-grid">
				<div class="localform-matrix-head"></div>
				<div class="localform-matrix-rows">
					<?php foreach ( $rows as $row ) : ?>
						<div class="localform-option-row localform-matrix-row">
							<input type="hidden" name="fields[<?php echo esc_attr( $field['id'] ); ?>][matrix_rows][id][]" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
							<input type="text" name="fields[<?php echo esc_attr( $field['id'] ); ?>][matrix_rows][label][]" value="<?php echo esc_attr( (string) $row['label'] ); ?>" placeholder="<?php echo esc_attr( $lists_items ? __( 'Item', 'localform' ) : __( 'Statement', 'localform' ) ); ?>">
							<button type="button" class="localform-remove-matrix-row"><span class="dashicons dashicons-no-alt"></span></button>
						</div>
					<?php endforeach; ?>
				</div>
			</div>

			<button type="button" class="button localform-add-matrix-row"><?php echo esc_html( $lists_items ? __( 'Add item', 'localform' ) : __( 'Add statement', 'localform' ) ); ?></button>

			<?php
			/*
			 * A grid with no statements has nothing to answer, so the form
			 * leaves it off rather than printing a heading with a blank under
			 * it. Said here, on the card, because the alternative is finding
			 * out from the published form that a question is missing.
			 */
			?>
			<p class="localform-matrix-empty-note">
				<?php
				echo esc_html(
					$lists_items
						? __( 'Add an item, or this question is left off the form.', 'localform' )
						: __( 'Add a statement, or this question is left off the form.', 'localform' )
				);
				?>
			</p>

			<?php if ( $is_likert ) : ?>
			<?php
			/*
			 * The custom scale is written into the column headings above, which
			 * only exist once the builder script has drawn them. This list is
			 * where those labels live until then - and where they stay while a
			 * preset is selected, so that switching to a preset and saving does
			 * not throw away a custom scale that was typed out earlier.
			 */
			?>
			<div class="localform-likert-custom-store" hidden>
				<?php foreach ( $custom as $label ) : ?>
					<input type="hidden" name="fields[<?php echo esc_attr( $field['id'] ); ?>][likert_labels][]" value="<?php echo esc_attr( $label ); ?>">
				<?php endforeach; ?>
			</div>

			<label class="localform-required-toggle">
				<input type="checkbox" class="localform-switch-input localform-likert-na-input" name="fields[<?php echo esc_attr( $field['id'] ); ?>][likert_na]" value="1" <?php checked( ! empty( $field['likert_na'] ) ); ?>>
				<span><?php esc_html_e( 'Offer a "Not applicable" column', 'localform' ); ?></span>
			</label>
			<?php endif; ?>

			<label class="localform-required-toggle">
				<?php
				/*
				 * This one defaults to on, so the box has to post something
				 * when it is unticked - an unticked checkbox posts nothing at
				 * all, and a definition that does not mention the key means
				 * "no opinion, use the default", which is on.
				 */
				?>
				<input type="hidden" name="fields[<?php echo esc_attr( $field['id'] ); ?>][matrix_require_all]" value="0">
				<input type="checkbox" class="localform-switch-input" name="fields[<?php echo esc_attr( $field['id'] ); ?>][matrix_require_all]" value="1" <?php checked( ! isset( $field['matrix_require_all'] ) || $field['matrix_require_all'] ); ?>>
				<span><?php echo esc_html( $lists_items ? __( 'Require an answer to every item', 'localform' ) : __( 'Require an answer to every statement', 'localform' ) ); ?></span>
			</label>
		</div>
		<?php
	}

	/**
	 * The answer key of one gradable question.
	 *
	 * Only ever rendered for a type `Quiz::is_gradable_type()` accepts, and
	 * shown or hidden by the builder's own quiz-mode class rather than by
	 * being left out - a form saved while quiz mode is off must keep the key
	 * it was given, the way the delivery details survive light mode.
	 *
	 * A choice question is marked on its option rows, so all that is left
	 * here is what the question is worth and what to say about it afterwards.
	 *
	 * @param array    $field        The field definition, already defaulted.
	 * @param string[] $quiz_answers The stored answer key.
	 */
	public static function render_admin_field_quiz( array $field, array $quiz_answers ): void {
		$is_choice = in_array( $field['type'], [ 'radio', 'dropdown', 'checkbox' ], true );
		?>
		<div class="localform-field-row localform-field-row--quiz">
			<label><?php esc_html_e( 'Answer key', 'localform' ); ?></label>

			<?php if ( $is_choice ) : ?>
				<p class="description">
					<?php
					echo esc_html(
						'checkbox' === $field['type']
							? __( 'Tick every option that has to be selected. An answer counts only when it matches the full set.', 'localform' )
							: __( 'Tick the option that is correct. Ticking several accepts any of them.', 'localform' )
					);
					?>
				</p>
			<?php else : ?>
				<textarea name="fields[<?php echo esc_attr( $field['id'] ); ?>][quiz_answers_text]" rows="2" placeholder="<?php esc_attr_e( 'Accepted answers, one per line', 'localform' ); ?>"><?php echo esc_textarea( implode( "\n", $quiz_answers ) ); ?></textarea>
				<p class="description">
					<?php
					echo esc_html(
						'number' === $field['type']
							? __( 'Compared as numbers, so 7 and 7.0 are the same answer. Leave empty to ask the question without marking it.', 'localform' )
							: __( 'Compared without regard for capitals or surrounding spaces. Leave empty to ask the question without marking it.', 'localform' )
					);
					?>
				</p>
			<?php endif; ?>

			<div class="localform-quiz-field-meta">
				<label class="localform-quiz-points">
					<span><?php esc_html_e( 'Points', 'localform' ); ?></span>
					<input type="number" name="fields[<?php echo esc_attr( $field['id'] ); ?>][quiz_points]" value="<?php echo esc_attr( (string) ( $field['quiz_points'] ?? 1 ) ); ?>" min="0" max="1000" step="0.5">
				</label>
				<input type="text" class="localform-quiz-feedback" name="fields[<?php echo esc_attr( $field['id'] ); ?>][quiz_feedback]" value="<?php echo esc_attr( (string) ( $field['quiz_feedback'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Explanation shown with the result (optional)', 'localform' ); ?>">
			</div>
		</div>
		<?php
	}

	public static function render_submissions_page(): void {
		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.
		$forms   = Form::all();

		if ( ! $form_id && ! empty( $forms ) ) {
			$form_id = $forms[0]->id;
		}

		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'summary'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.
		if ( ! in_array( $view, [ 'summary', 'individual' ], true ) ) {
			$view = 'summary';
		}

		$form    = $form_id ? Form::get( $form_id ) : null;
		$filters = self::submission_filters_from_request();
		$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing, no state change.

		$total       = 0;
		$submissions = [];

		if ( $form && 'individual' === $view ) {
			$total = Submission::count_by_form( $form_id, $filters );

			// A filter that empties the last page - or a stale ?paged= in a
			// bookmark - would otherwise show nothing at all.
			$max_pages = max( 1, (int) ceil( $total / self::SUBMISSIONS_PER_PAGE ) );
			$paged     = min( $paged, $max_pages );

			$submissions = Submission::get_by_form(
				$form_id,
				$filters + [
					'limit'  => self::SUBMISSIONS_PER_PAGE,
					'offset' => ( $paged - 1 ) * self::SUBMISSIONS_PER_PAGE,
				]
			);
		}

		// Text blocks are static content, not submitted data - exclude them from the table columns.
		$data_fields = $form ? Export::data_fields( $form ) : [];

		$tab_base = add_query_arg(
			array_filter(
				[
					'page'      => 'localform-submissions',
					'form_id'   => $form_id,
					'date_from' => $filters['date_from'],
					'date_to'   => $filters['date_to'],
					's'         => $filters['search'],
				],
				static fn( $value ) => '' !== $value && null !== $value
			),
			admin_url( 'admin.php' )
		);

		/**
		 * Filters the extra columns shown in the responses table.
		 *
		 * Each entry is a column header keyed by a slug, appended after the
		 * form's own questions and before Date. Fill the cells by answering
		 * `localform_submission_column` with the same slug.
		 *
		 * The submissions on screen are passed too, so an add-on whose column
		 * comes from a table of its own can load a whole screenful in one
		 * query instead of one per row.
		 *
		 * @since 2.4.0
		 *
		 * @param array<string, string> $columns     Column headers keyed by slug.
		 * @param object|null           $form        The form being listed, or null when none is selected.
		 * @param array                 $submissions The submissions on screen.
		 */
		$extra_columns = $form ? (array) apply_filters( 'localform_submission_columns', [], $form, $submissions ) : [];

		// Only once there is somebody to name: a public form never grows an
		// empty column, and a form whose login gate was switched off later
		// keeps showing who left the responses it already has.
		$show_submitter = $form && Submission::has_attributed_responses( (int) $form->id );
		?>
		<div class="wrap localform-admin-page">
			<?php self::render_brand_strip(); ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Responses', 'localform' ); ?></h1>
			<hr class="wp-header-end">

			<div class="localform-submission-toolbar">
				<form method="get" class="localform-submission-filter">
					<input type="hidden" name="page" value="localform-submissions">
					<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
					<select name="form_id" onchange="this.form.submit()">
						<?php foreach ( $forms as $f ) : ?>
							<option value="<?php echo esc_attr( $f->id ); ?>" <?php selected( $form_id, $f->id ); ?>><?php echo esc_html( $f->title ); ?></option>
						<?php endforeach; ?>
					</select>

					<?php if ( $form && 'individual' === $view ) : ?>
						<label for="localform-date-from" class="screen-reader-text"><?php esc_html_e( 'Responses from', 'localform' ); ?></label>
						<input type="date" id="localform-date-from" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" placeholder="<?php esc_attr_e( 'From', 'localform' ); ?>">

						<label for="localform-date-to" class="screen-reader-text"><?php esc_html_e( 'Responses until', 'localform' ); ?></label>
						<input type="date" id="localform-date-to" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" placeholder="<?php esc_attr_e( 'Until', 'localform' ); ?>">

						<label for="localform-response-search" class="screen-reader-text"><?php esc_html_e( 'Search responses', 'localform' ); ?></label>
						<input type="search" id="localform-response-search" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="<?php esc_attr_e( 'Search answers', 'localform' ); ?>">

						<button type="submit" class="button"><?php esc_html_e( 'Filter', 'localform' ); ?></button>

						<?php if ( self::has_submission_filters( $filters ) ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-submissions&view=individual&form_id=' . $form_id ) ); ?>" class="button-link"><?php esc_html_e( 'Clear', 'localform' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
				</form>

				<?php if ( $form ) : ?>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="localform-submission-export">
						<input type="hidden" name="action" value="localform_export_submissions">
						<input type="hidden" name="form_id" value="<?php echo esc_attr( $form_id ); ?>">
						<input type="hidden" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>">
						<input type="hidden" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>">
						<input type="hidden" name="s" value="<?php echo esc_attr( $filters['search'] ); ?>">
						<?php wp_nonce_field( 'localform_export_submissions_' . $form_id ); ?>

						<label for="localform-export-format" class="screen-reader-text"><?php esc_html_e( 'Export format', 'localform' ); ?></label>
						<select id="localform-export-format" name="format">
							<?php foreach ( Export::formats( $form ) as $slug => $label ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button"><?php esc_html_e( 'Export', 'localform' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<?php if ( ! $form ) : ?>
				<p><?php esc_html_e( 'Select a form to view responses.', 'localform' ); ?></p>
			<?php else : ?>
				<h2><?php echo esc_html( $form->title ); ?></h2>

				<?php if ( ! $form->save_submissions ) : ?>
					<div class="notice notice-info inline">
						<p><?php esc_html_e( 'Responses are not stored for this form (webhook-only mode). Check the webhook logs to verify deliveries.', 'localform' ); ?></p>
					</div>
				<?php endif; ?>

				<nav class="nav-tab-wrapper localform-responses-tabs">
					<a href="<?php echo esc_url( $tab_base . '&view=summary' ); ?>" class="nav-tab <?php echo 'summary' === $view ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Summary', 'localform' ); ?></a>
					<a href="<?php echo esc_url( $tab_base . '&view=individual' ); ?>" class="nav-tab <?php echo 'individual' === $view ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Individual', 'localform' ); ?></a>
				</nav>

				<?php if ( 'summary' === $view ) : ?>
					<?php self::render_response_summary( $form ); ?>
				<?php else : ?>
				<?php self::render_submissions_pagination( $total, $paged, $filters, $tab_base ); ?>
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
								<th><?php esc_html_e( 'ID', 'localform' ); ?></th>
								<?php foreach ( $data_fields as $field ) : ?>
									<th><?php echo esc_html( $field['label'] ); ?></th>
								<?php endforeach; ?>
								<?php foreach ( $extra_columns as $extra_label ) : ?>
									<th><?php echo esc_html( $extra_label ); ?></th>
								<?php endforeach; ?>
								<?php if ( $show_submitter ) : ?>
									<th><?php esc_html_e( 'Submitted by', 'localform' ); ?></th>
								<?php endif; ?>
								<th><?php esc_html_e( 'Date', 'localform' ); ?></th>
								<th><?php esc_html_e( 'Actions', 'localform' ); ?></th>
							</tr>
					</thead>
					<tbody>
						<?php foreach ( $submissions as $submission ) : ?>
							<tr>
								<td><?php echo esc_html( $submission->id ); ?></td>
								<?php foreach ( $data_fields as $field ) : ?>
									<td>
										<?php
										$value = $submission->data[ $field['name'] ] ?? '';
										echo wp_kses_post( Export::format_field_value( $value, $field, $submission ) );
										?>
									</td>
								<?php endforeach; ?>
								<?php foreach ( array_keys( $extra_columns ) as $extra_key ) : ?>
									<td>
										<?php
										/**
										 * Filters one cell of an add-on's column in the responses table.
										 *
										 * The same escaping contract as
										 * `localform_format_field_value`: the
										 * return value is echoed through
										 * `wp_kses_post()`, so return escaped
										 * text or simple markup.
										 *
										 * @since 2.4.0
										 *
										 * @param string $content    Cell content so far (empty by default).
										 * @param string $column     Column slug, as registered.
										 * @param object $submission The submission record (data already decoded).
										 * @param object $form       The form being listed.
										 */
										echo wp_kses_post( (string) apply_filters( 'localform_submission_column', '', $extra_key, $submission, $form ) );
										?>
									</td>
								<?php endforeach; ?>
								<?php if ( $show_submitter ) : ?>
									<td>
										<?php
										$_submitter = Submission::submitter_name( $submission );
										echo $_submitter
											? esc_html( $_submitter )
											: '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not signed in', 'localform' ) . '</span>';
										?>
									</td>
								<?php endif; ?>
								<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $submission->created_at ) ); ?></td>
								<td>
									<a href="<?php echo esc_url( Submission_Print::url( (int) $submission->id ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Print', 'localform' ); ?></a>
									<?php if ( Capabilities::can_manage() ) : ?>
										|
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_delete_submission&submission_id=' . $submission->id . '&form_id=' . $form_id ), 'localform_delete_submission_' . $submission->id ) ); ?>" onclick="return confirm('<?php esc_attr_e( 'Delete this submission?', 'localform' ); ?>');"><?php esc_html_e( 'Delete', 'localform' ); ?></a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						<?php if ( ! $submissions ) : ?>
							<tr>
								<td colspan="<?php echo esc_attr( (string) ( count( $data_fields ) + count( $extra_columns ) + ( $show_submitter ? 4 : 3 ) ) ); ?>">
									<?php
									echo esc_html(
										self::has_submission_filters( $filters )
											? __( 'No responses match this filter.', 'localform' )
											: __( 'No responses yet.', 'localform' )
									);
									?>
								</td>
							</tr>
						<?php endif; ?>
					</tbody>
				</table>
				<?php self::render_submissions_pagination( $total, $paged, $filters, $tab_base ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Responses shown per page in the individual view, and per query while an
	 * export streams.
	 */
	private const SUBMISSIONS_PER_PAGE = 50;

	/**
	 * Reads the responses screen's filters off the request.
	 *
	 * The same shape `Submission::get_by_form()` and `Export::download()`
	 * take, so what is on screen and what is exported can never drift.
	 *
	 * @return array{date_from:string,date_to:string,search:string}
	 */
	private static function submission_filters_from_request(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filtering, no state change.
		return [
			'date_from' => Submission::sanitize_filter_date( isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '' ),
			'date_to'   => Submission::sanitize_filter_date( isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '' ),
			'search'    => isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '',
		];
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The Access card's three choices, in the order they are offered - from
	 * open to narrow, so the list reads as a scale rather than a set of
	 * unrelated options.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	private static function access_mode_choices(): array {
		return [
			'public'  => [
				'label'       => __( 'Anyone with the link', 'localform' ),
				'description' => __( 'No sign-in needed. How every form works unless you change it.', 'localform' ),
			],
			'members' => [
				'label'       => __( 'Anyone signed in to this site', 'localform' ),
				'description' => __( 'Any account, whatever its role. Everyone else gets a sign-in link instead of the form.', 'localform' ),
			],
			'roles'   => [
				'label'       => __( 'Only these roles', 'localform' ),
				'description' => __( 'Someone signed in with another role is told they do not have access.', 'localform' ),
			],
		];
	}

	/**
	 * Whether any filter is actually narrowing the list.
	 *
	 * @param array $filters As returned by submission_filters_from_request().
	 */
	private static function has_submission_filters( array $filters ): bool {
		return '' !== ( $filters['date_from'] ?? '' )
			|| '' !== ( $filters['date_to'] ?? '' )
			|| '' !== ( $filters['search'] ?? '' );
	}

	/**
	 * Renders the count and page links above and below the responses table.
	 *
	 * @param int    $total    Responses matching the current filters.
	 * @param int    $paged    Page being shown, 1-based.
	 * @param array  $filters  Active filters, for the wording of the count.
	 * @param string $tab_base Screen URL carrying page, form and filters.
	 */
	private static function render_submissions_pagination( int $total, int $paged, array $filters, string $tab_base ): void {
		if ( $total <= 0 ) {
			return;
		}

		$per_page = self::SUBMISSIONS_PER_PAGE;
		$pages    = (int) ceil( $total / $per_page );

		$count = self::has_submission_filters( $filters )
			/* translators: %s: number of responses. */
			? sprintf( _n( '%s response matches', '%s responses match', $total, 'localform' ), number_format_i18n( $total ) )
			/* translators: %s: number of responses. */
			: sprintf( _n( '%s response', '%s responses', $total, 'localform' ), number_format_i18n( $total ) );
		?>
		<div class="tablenav">
			<div class="tablenav-pages<?php echo $pages < 2 ? ' one-page' : ''; ?>">
				<span class="displaying-num"><?php echo esc_html( $count ); ?></span>
				<?php if ( $pages > 1 ) : ?>
					<span class="pagination-links">
						<?php
						echo wp_kses_post(
							paginate_links(
								[
									'base'      => $tab_base . '&view=individual&paged=%#%',
									'format'    => '',
									'prev_text' => '&lsaquo;',
									'next_text' => '&rsaquo;',
									'total'     => $pages,
									'current'   => $paged,
								]
							)
						);
						?>
					</span>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the per-question summary cards for a form's responses.
	 *
	 * @param object $form The form record.
	 */
	/**
	 * How a quiz's responses did, at the top of the Responses summary.
	 *
	 * Two questions, in the order they get asked: how did the group do, and
	 * which question was it that everybody got wrong. The second is why the
	 * per-question table is here at all - a list of averages would answer the
	 * first and stop.
	 *
	 * @param array $quiz A result from `Quiz::summarize()`.
	 */
	private static function render_quiz_summary( array $quiz ): void {
		?>
		<div class="localform-summary-card is-quiz">
			<h3 class="localform-summary-question"><?php esc_html_e( 'Quiz results', 'localform' ); ?></h3>
			<p class="localform-summary-answered">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of graded responses. */
						_n( '%s graded response', '%s graded responses', (int) $quiz['graded'], 'localform' ),
						number_format_i18n( $quiz['graded'] )
					)
				);
				?>
			</p>

			<div class="localform-summary-stats">
				<div class="localform-summary-stat">
					<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $quiz['average'], 1 ) ); ?>%</span>
					<span class="localform-summary-stat-label"><?php esc_html_e( 'Average score', 'localform' ); ?></span>
				</div>
				<div class="localform-summary-stat">
					<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $quiz['lowest'], 1 ) ); ?>%</span>
					<span class="localform-summary-stat-label"><?php esc_html_e( 'Lowest', 'localform' ); ?></span>
				</div>
				<div class="localform-summary-stat">
					<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $quiz['highest'], 1 ) ); ?>%</span>
					<span class="localform-summary-stat-label"><?php esc_html_e( 'Highest', 'localform' ); ?></span>
				</div>
				<?php if ( $quiz['pass_mark'] > 0 ) : ?>
					<div class="localform-summary-stat">
						<span class="localform-summary-stat-value">
							<?php
							echo esc_html(
								sprintf(
									/* translators: 1: number who passed, 2: number graded. */
									__( '%1$s of %2$s', 'localform' ),
									number_format_i18n( $quiz['passed'] ),
									number_format_i18n( $quiz['graded'] )
								)
							);
							?>
						</span>
						<span class="localform-summary-stat-label">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: the pass mark as a percentage. */
									__( 'Passed (%s%% needed)', 'localform' ),
									number_format_i18n( $quiz['pass_mark'] )
								)
							);
							?>
						</span>
					</div>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $quiz['questions'] ) ) : ?>
				<table class="localform-quiz-question-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Question', 'localform' ); ?></th>
							<th><?php esc_html_e( 'Correct', 'localform' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $quiz['questions'] as $question ) : ?>
							<?php
							$rate = $quiz['graded'] > 0 ? round( 100 * $question['correct'] / $quiz['graded'] ) : 0;
							// Under half right is the mark of a question worth
							// rereading - either the group missed it or it was
							// asked badly, and both are worth being shown.
							$weak = $rate < 50;
							?>
							<tr class="<?php echo $weak ? 'is-weak' : ''; ?>">
								<td><?php echo esc_html( $question['label'] ); ?></td>
								<td>
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: number who answered correctly, 2: number graded, 3: percentage. */
											__( '%1$s of %2$s (%3$s%%)', 'localform' ),
											number_format_i18n( $question['correct'] ),
											number_format_i18n( $quiz['graded'] ),
											number_format_i18n( $rate )
										)
									);
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_response_summary( object $form ): void {
		$summary = Response_Summary::summarize( $form );

		$default_colors = Settings::get_default_colors();
		$style_settings = (array) ( $form->style_settings ?? [] );
		// esc_attr() below stops the value leaving the attribute, but not a
		// value like `red; background: url(...)` adding declarations inside it.
		$accent         = sanitize_hex_color( (string) ( $style_settings['primary_color'] ?? '' ) )
			?: $default_colors['primary_color'];

		if ( 0 === $summary['total'] ) {
			?>
			<p class="localform-summary-empty"><?php esc_html_e( 'No responses yet. Share your form to start collecting.', 'localform' ); ?></p>
			<?php
			return;
		}
		?>
		<div class="localform-summary" style="--localform-summary-accent: <?php echo esc_attr( $accent ); ?>;">
			<p class="localform-summary-total">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of responses. */
						_n( '%s response', '%s responses', $summary['total'], 'localform' ),
						number_format_i18n( $summary['total'] )
					)
				);
				?>
			</p>

			<?php if ( ! empty( $summary['capped'] ) ) : ?>
				<div class="notice notice-info inline">
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of responses. */
								__( 'This summary covers the newest %s responses. Older ones are not counted here - the Individual tab and the export still have all of them.', 'localform' ),
								number_format_i18n( Response_Summary::MAX_SUBMISSIONS )
							)
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $summary['quiz'] ) ) : ?>
				<?php self::render_quiz_summary( $summary['quiz'] ); ?>
			<?php endif; ?>

			<?php foreach ( $summary['fields'] as $field ) : ?>
				<div class="localform-summary-card">
					<h3 class="localform-summary-question"><?php echo esc_html( $field['label'] ); ?></h3>
					<p class="localform-summary-answered">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of answers to this question. */
								_n( '%s answer', '%s answers', $field['answered'], 'localform' ),
								number_format_i18n( $field['answered'] )
							)
						);
						?>
					</p>

					<?php if ( 'choice' === $field['kind'] || 'date' === $field['kind'] ) : ?>
						<?php $max = max( 1, ...array_values( $field['counts'] ?: [ 0 ] ) ); ?>
						<div class="localform-summary-bars">
							<?php foreach ( $field['counts'] as $option => $count ) : ?>
								<?php $pct = $field['answered'] > 0 ? round( 100 * $count / $field['answered'] ) : 0; ?>
								<div class="localform-summary-bar-row">
									<span class="localform-summary-bar-label"><?php echo esc_html( (string) $option ); ?></span>
									<span class="localform-summary-bar-track">
										<span class="localform-summary-bar" style="width: <?php echo esc_attr( (string) round( 100 * $count / $max ) ); ?>%;"></span>
									</span>
									<span class="localform-summary-bar-count">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: answer count, 2: percentage of answers. */
												__( '%1$s (%2$s%%)', 'localform' ),
												number_format_i18n( $count ),
												number_format_i18n( $pct )
											)
										);
										?>
									</span>
								</div>
							<?php endforeach; ?>
						</div>
					<?php elseif ( 'number' === $field['kind'] && isset( $field['avg'] ) ) : ?>
						<div class="localform-summary-stats">
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['min'], 2 ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Minimum', 'localform' ); ?></span>
							</div>
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['avg'], 2 ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Average', 'localform' ); ?></span>
							</div>
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['max'], 2 ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Maximum', 'localform' ); ?></span>
							</div>
						</div>
					<?php elseif ( 'rating' === $field['kind'] && isset( $field['avg'] ) ) : ?>
						<div class="localform-summary-stats">
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['avg'], 1 ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Average rating', 'localform' ); ?></span>
							</div>
						</div>
						<?php $max = max( 1, ...array_values( $field['counts'] ?: [ 0 ] ) ); ?>
						<div class="localform-summary-bars">
							<?php foreach ( $field['counts'] as $rating_value => $count ) : ?>
								<?php $pct = $field['answered'] > 0 ? round( 100 * $count / $field['answered'] ) : 0; ?>
								<div class="localform-summary-bar-row">
									<span class="localform-summary-bar-label"><?php echo esc_html( (string) $rating_value ); ?></span>
									<span class="localform-summary-bar-track">
										<span class="localform-summary-bar" style="width: <?php echo esc_attr( (string) round( 100 * $count / $max ) ); ?>%;"></span>
									</span>
									<span class="localform-summary-bar-count">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: answer count, 2: percentage of answers. */
												__( '%1$s (%2$s%%)', 'localform' ),
												number_format_i18n( $count ),
												number_format_i18n( $pct )
											)
										);
										?>
									</span>
								</div>
							<?php endforeach; ?>
						</div>
					<?php elseif ( 'nps' === $field['kind'] && isset( $field['score'] ) ) : ?>
						<div class="localform-summary-stats">
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['score'] ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Net Promoter Score', 'localform' ); ?></span>
							</div>
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['promoters'] ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Promoters (9-10)', 'localform' ); ?></span>
							</div>
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['passives'] ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Passives (7-8)', 'localform' ); ?></span>
							</div>
							<div class="localform-summary-stat">
								<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['detractors'] ) ); ?></span>
								<span class="localform-summary-stat-label"><?php esc_html_e( 'Detractors (0-6)', 'localform' ); ?></span>
							</div>
						</div>
						<?php $max = max( 1, ...array_values( $field['counts'] ?: [ 0 ] ) ); ?>
						<div class="localform-summary-bars">
							<?php foreach ( $field['counts'] as $score => $count ) : ?>
								<?php $pct = $field['answered'] > 0 ? round( 100 * $count / $field['answered'] ) : 0; ?>
								<div class="localform-summary-bar-row">
									<span class="localform-summary-bar-label"><?php echo esc_html( (string) $score ); ?></span>
									<span class="localform-summary-bar-track">
										<span class="localform-summary-bar" style="width: <?php echo esc_attr( (string) round( 100 * $count / $max ) ); ?>%;"></span>
									</span>
									<span class="localform-summary-bar-count">
										<?php
										echo esc_html(
											sprintf(
												/* translators: 1: answer count, 2: percentage of answers. */
												__( '%1$s (%2$s%%)', 'localform' ),
												number_format_i18n( $count ),
												number_format_i18n( $pct )
											)
										);
										?>
									</span>
								</div>
							<?php endforeach; ?>
						</div>
					<?php elseif ( 'matrix' === $field['kind'] ) : ?>
						<?php if ( isset( $field['avg'] ) ) : ?>
							<div class="localform-summary-stats">
								<div class="localform-summary-stat">
									<span class="localform-summary-stat-value"><?php echo esc_html( number_format_i18n( $field['avg'], 1 ) ); ?></span>
									<span class="localform-summary-stat-label"><?php esc_html_e( 'Average across all statements', 'localform' ); ?></span>
								</div>
							</div>
						<?php endif; ?>
						<?php
						// A grid is read across as well as down, so it is
						// reported as one: a row per statement, a column per
						// answer, and - where the answers are a scale rather
						// than a set of choices - the mean where the eye ends up.
						$has_na  = (bool) array_filter( array_map( fn( $statement ) => ! empty( $statement['na'] ), (array) $field['rows'] ) );
						$has_avg = (bool) array_filter( array_map( fn( $statement ) => array_key_exists( 'avg', $statement ), (array) $field['rows'] ) );
						?>
						<div class="localform-summary-matrix-wrap">
							<table class="localform-summary-matrix">
								<thead>
									<tr>
										<td></td>
										<?php foreach ( (array) $field['labels'] as $point_label ) : ?>
											<th scope="col"><?php echo esc_html( (string) $point_label ); ?></th>
										<?php endforeach; ?>
										<?php if ( $has_na ) : ?>
											<th scope="col"><?php esc_html_e( 'N/A', 'localform' ); ?></th>
										<?php endif; ?>
										<?php if ( $has_avg ) : ?>
											<th scope="col"><?php esc_html_e( 'Average', 'localform' ); ?></th>
										<?php endif; ?>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( (array) $field['rows'] as $statement ) : ?>
										<tr>
											<th scope="row"><?php echo esc_html( (string) $statement['label'] ); ?></th>
											<?php foreach ( (array) $statement['counts'] as $count ) : ?>
												<td><?php echo esc_html( number_format_i18n( (int) $count ) ); ?></td>
											<?php endforeach; ?>
											<?php if ( $has_na ) : ?>
												<td><?php echo esc_html( number_format_i18n( (int) ( $statement['na'] ?? 0 ) ) ); ?></td>
											<?php endif; ?>
											<?php if ( $has_avg ) : ?>
												<td class="localform-summary-matrix-avg">
													<?php echo isset( $statement['avg'] ) ? esc_html( number_format_i18n( (float) $statement['avg'], 1 ) ) : '&mdash;'; ?>
												</td>
											<?php endif; ?>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					<?php elseif ( 'text' === $field['kind'] && ! empty( $field['samples'] ) ) : ?>
						<ul class="localform-summary-samples">
							<?php foreach ( $field['samples'] as $sample ) : ?>
								<li><?php echo esc_html( $sample ); ?></li>
							<?php endforeach; ?>
						</ul>
						<?php if ( $field['answered'] > count( $field['samples'] ) ) : ?>
							<p class="localform-summary-more"><?php esc_html_e( 'Latest answers shown. See the Individual tab for all responses.', 'localform' ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * One picture on the Design tab: the hidden URL the form posts, a
	 * thumbnail of what is chosen, and the two buttons that change it.
	 *
	 * The same field three times over - the page background, the cover photo
	 * and the form's own logo - because from the builder's side they are the
	 * same question. Which of the three a picker is drives what the live
	 * preview paints, and that is decided in admin.js by the `data-image` key
	 * rather than by a class per picture.
	 *
	 * @param string $key    Style setting the picker writes, e.g. `cover_image`.
	 * @param string $value  URL currently stored, '' for none.
	 * @param string $choose Wording for the button that opens the media library.
	 */
	private static function render_design_image_field( string $key, string $value, string $choose ): void {
		$id = 'localform_' . $key;
		?>
		<div class="localform-design-image" data-image="<?php echo esc_attr( $key ); ?>">
			<input type="hidden" name="style_settings[<?php echo esc_attr( $key ); ?>]" id="<?php echo esc_attr( $id ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<div class="localform-design-image-preview"<?php echo '' === $value ? ' style="display:none"' : ''; ?>>
				<img src="<?php echo esc_url( $value ); ?>" alt="">
			</div>
			<div class="localform-design-image-btns">
				<button type="button" class="button button-small localform-select-image"><?php echo esc_html( $choose ); ?></button>
				<button type="button" class="button button-small localform-remove-image"<?php echo '' === $value ? ' style="display:none"' : ''; ?>><?php esc_html_e( 'Remove', 'localform' ); ?></button>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Event Details card inside the form builder's Settings tab.
	 *
	 * @param object|null $form Current form object, or null for a new form.
	 */
	public static function render_settings_section_event( ?object $form ): void {
		$event_date      = $form ? (string) ( $form->event_date ?? '' ) : '';
		$event_time      = $form ? (string) ( $form->event_time ?? '' ) : '';
		$event_end_date  = $form ? (string) ( $form->event_end_date ?? '' ) : '';
		$event_end_time  = $form ? (string) ( $form->event_end_time ?? '' ) : '';
		$event_url       = $form ? (string) ( $form->event_url ?? '' ) : '';
		$event_location  = $form ? (string) ( $form->event_location ?? '' ) : '';
		$event_organizer = $form ? (string) ( $form->event_organizer ?? '' ) : '';
		$payment_price   = $form ? (string) ( $form->payment_price ?? '' ) : '';
		?>
		<div <?php Builder_Features::print_card_attributes( 'event' ); ?> id="localform-section-event">
			<h3><?php esc_html_e( 'Event Details', 'localform' ); ?></h3>
			<div class="localform-form-settings">
				<p>
					<label for="localform_event_date"><?php esc_html_e( 'Event Date', 'localform' ); ?></label>
					<input type="date" name="event_date" id="localform_event_date" value="<?php echo esc_attr( $event_date ); ?>">
				</p>
				<p>
					<label for="localform_event_time"><?php esc_html_e( 'Event Time', 'localform' ); ?></label>
					<input type="time" name="event_time" id="localform_event_time" value="<?php echo esc_attr( $event_time ); ?>">
					<?php // ponytail: native date/time inputs render in the browser locale, not the site locale - no attribute controls this. ?>
					<span class="description"><?php esc_html_e( 'Date and time are shown in your browser\'s format. The date visitors see follows the site language.', 'localform' ); ?></span>
				</p>
				<p>
					<label for="localform_event_end_date"><?php esc_html_e( 'Ends', 'localform' ); ?></label>
					<?php // One setting, so one line - and the time box is the only control in this card without a visible label of its own. ?>
					<span class="localform-field-inline">
						<input type="date" name="event_end_date" id="localform_event_end_date" value="<?php echo esc_attr( $event_end_date ); ?>">
						<input type="time" name="event_end_time" id="localform_event_end_time" value="<?php echo esc_attr( $event_end_time ); ?>" aria-label="<?php esc_attr_e( 'End time', 'localform' ); ?>">
					</span>
					<span class="description"><?php esc_html_e( 'Optional. Leave the date empty for an event that ends on the day it starts; an end time alone gives it a finishing time. This is what the calendar file people get with their confirmation runs until.', 'localform' ); ?></span>
				</p>
				<p>
					<label for="localform_event_location"><?php esc_html_e( 'Location', 'localform' ); ?></label>
					<input type="text" name="event_location" id="localform_event_location" value="<?php echo esc_attr( $event_location ); ?>">
					<span class="description"><?php esc_html_e( 'Venue name or address shown on the form page.', 'localform' ); ?></span>
				</p>
				<p>
					<label for="localform_event_url"><?php esc_html_e( 'Online link', 'localform' ); ?></label>
					<input type="url" name="event_url" id="localform_event_url" value="<?php echo esc_attr( $event_url ); ?>" placeholder="https://">
					<span class="description"><?php esc_html_e( 'Where an online or hybrid event is joined - a meeting link, or the page it is streamed on. It goes in the confirmation email and the calendar file, not on the public form page, so only the people who registered have it.', 'localform' ); ?></span>
				</p>
				<p>
					<label for="localform_event_organizer"><?php esc_html_e( 'Organizer', 'localform' ); ?></label>
					<input type="text" name="event_organizer" id="localform_event_organizer" value="<?php echo esc_attr( $event_organizer ); ?>">
				</p>
				<p>
					<label for="localform_payment_price"><?php esc_html_e( 'Payment Price', 'localform' ); ?></label>
					<span class="localform-field-inline">
						<span class="localform-price-currency"><?php echo esc_html( Settings::get_currency() ); ?></span>
						<input type="number" name="payment_price" id="localform_payment_price" value="<?php echo esc_attr( $payment_price ); ?>" step="0.01" min="0">
					</span>
				</p>
				<?php
				/**
				 * Fires at the bottom of the Event Details card in the form
				 * builder's Settings tab.
				 *
				 * Echo further form controls here; whatever they post is
				 * available to an add-on through `localform_form_data` and
				 * `localform_form_saved`. The callback is responsible for
				 * escaping its output.
				 *
				 * @since 1.5.0
				 *
				 * @param object|null $form Current form record, or null for a new form.
				 */
				do_action( 'localform_admin_settings_after_event', $form );
				?>
			</div>
		</div>
		<?php
		/**
		 * Fires after the Event Details card in the form builder's Settings
		 * tab, between cards rather than inside one.
		 *
		 * This is where a panel of any size belongs. `localform_admin_settings_after_event`
		 * puts its output *inside* the Event Details card, which is right for
		 * another line or two about the event and wrong for anything bigger:
		 * six add-on panels stacked in there turned one card into a column
		 * nobody could read, all of it behind a single entry in this tab's
		 * section menu.
		 *
		 * Echo a `<div class="localform-settings-card" id="localform-section-...">`
		 * with an `<h3>` in it and the section menu lists it on its own, with
		 * its own place to jump to - the menu is built by reading the cards on
		 * the page, so nothing has to be registered for that to happen.
		 * Whatever the controls post is available through `localform_form_data`
		 * and `localform_form_saved`, exactly as before. The callback is
		 * responsible for escaping its output.
		 *
		 * @since 2.7.0
		 *
		 * @param object|null $form Current form record, or null for a new form.
		 */
		do_action( 'localform_admin_settings_after_event_card', $form );
	}

	/**
	 * Echoes the LocalForm logo mark (four rounded squares) as inline SVG.
	 *
	 * @param string $class CSS class for sizing/placement.
	 */
	public static function render_logo_mark( string $class ): void {
		?>
		<svg class="<?php echo esc_attr( $class ); ?>" viewBox="0 0 40 40" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="<?php esc_attr_e( 'LocalForm', 'localform' ); ?>">
			<rect x="2" y="2" width="16" height="16" rx="4" fill="var(--lf-purple)"/>
			<rect x="22" y="2" width="16" height="16" rx="4" fill="var(--lf-purple)" opacity="0.35"/>
			<rect x="2" y="22" width="16" height="16" rx="4" fill="var(--lf-purple)" opacity="0.35"/>
			<rect x="22" y="22" width="16" height="16" rx="4" fill="var(--lf-purple)" opacity="0.7"/>
		</svg>
		<?php
	}

	/**
	 * Echoes a small "LocalForm" brand strip (logo + wordmark) above a page's
	 * native WordPress heading.
	 */
	public static function render_brand_strip(): void {
		?>
		<div class="localform-page-header">
			<?php self::render_logo_mark( 'localform-page-header-logo' ); ?>
			<span class="localform-page-header-title"><?php esc_html_e( 'LocalForm', 'localform' ); ?></span>
		</div>
		<?php
	}

	public static function render_settings_page(): void {
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		/**
		 * Filters the sections shown on the LocalForm Settings page.
		 *
		 * Each entry is keyed by section slug and contains:
		 *   'label'    (string)   Human-readable nav label.
		 *   'icon'     (string)   Dashicon slug (without the "dashicons-" prefix).
		 *   'callback' (callable) Renders the section body (no .wrap wrapper).
		 *
		 * @since 0.6.0
		 *
		 * @param array<string, array{label: string, icon: string, callback: callable}> $sections
		 */
		$sections = (array) apply_filters(
			'localform_settings_sections',
			[
				'general'    => [
					'label'    => __( 'General', 'localform' ),
					'icon'     => 'admin-settings',
					'callback' => [ self::class, 'render_settings_section_general' ],
				],
				'webhooks'   => [
					'label'    => __( 'Webhooks', 'localform' ),
					'icon'     => 'rest-api',
					'callback' => [ self::class, 'render_settings_section_webhooks' ],
				],
				'appearance' => [
					'label'    => __( 'Appearance', 'localform' ),
					'icon'     => 'admin-appearance',
					'callback' => [ self::class, 'render_settings_section_appearance' ],
				],
				'security'   => [
					'label'    => __( 'Security', 'localform' ),
					'icon'     => 'shield',
					'callback' => [ self::class, 'render_settings_section_security' ],
				],
				'email'      => [
					'label'    => __( 'Email', 'localform' ),
					'icon'     => 'email',
					'callback' => [ self::class, 'render_settings_section_email' ],
				],
				'data'       => [
					'label'    => __( 'Data', 'localform' ),
					'icon'     => 'database',
					'callback' => [ self::class, 'render_settings_section_data' ],
				],
			]
		);

		if ( ! array_key_exists( $section, $sections ) ) {
			$section = 'general';
		}
		?>
		<div class="wrap localform-settings-page">
			<h1 class="screen-reader-text"><?php esc_html_e( 'LocalForm Settings', 'localform' ); ?></h1>
			<div class="localform-settings-header">
				<?php self::render_logo_mark( 'localform-settings-header-logo' ); ?>
				<div class="localform-settings-header-text">
					<p class="localform-settings-header-title"><?php esc_html_e( 'LocalForm', 'localform' ); ?></p>
					<p class="localform-settings-header-subtitle">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: plugin version number */
								__( 'Settings - v%s', 'localform' ),
								LOCALFORM_VERSION
							)
						);
						?>
					</p>
				</div>
			</div>
			<div class="localform-settings-layout">
				<nav class="localform-settings-sidebar" aria-label="<?php esc_attr_e( 'Settings sections', 'localform' ); ?>">
					<p class="localform-settings-sidebar-heading"><?php esc_html_e( 'Settings', 'localform' ); ?></p>
					<?php foreach ( $sections as $id => $s ) : ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-settings&section=' . $id ) ); ?>"
						   class="localform-settings-sidebar-item<?php echo $section === $id ? ' is-active' : ''; ?>">
							<span class="dashicons dashicons-<?php echo esc_attr( $s['icon'] ); ?>"></span>
							<?php echo esc_html( $s['label'] ); ?>
						</a>
					<?php endforeach; ?>
					<?php
					/**
					 * Fires at the foot of the Settings page's section menu,
					 * below the last section link.
					 *
					 * For a card belonging to the plugin rather than to a
					 * section - a pointer, a status line, a link out. Echoed
					 * as-is, so escape it. Anything that is a *setting*
					 * belongs in a section of its own, registered through
					 * `localform_settings_sections`.
					 *
					 * @since 2.7.0
					 *
					 * @param string $section Slug of the section on screen.
					 */
					do_action( 'localform_settings_sidebar', $section );
					?>
				</nav>
				<div class="localform-settings-content">
					<h2 class="localform-settings-content-title"><?php echo esc_html( $sections[ $section ]['label'] ); ?></h2>
					<?php
					$callback = $sections[ $section ]['callback'] ?? null;
					if ( is_callable( $callback ) ) {
						call_user_func( $callback );
					}
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the General settings section.
	 */
	public static function render_settings_section_general(): void {
		$settings = Settings::get_settings();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="general">

			<div class="localform-settings-card" id="localform-section-form-defaults">
				<h3><?php esc_html_e( 'Form Defaults', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label for="localform_submit_label"><?php esc_html_e( 'Submit button label', 'localform' ); ?></label>
						<input type="text" id="localform_submit_label" name="localform_settings[submit_label]" value="<?php echo esc_attr( $settings['submit_label'] ?? '' ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Register', 'localform' ); ?>">
						<span class="description"><?php esc_html_e( 'Label shown on the submit button for all forms. Leave empty to use &#8220;Register&#8221;.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_currency"><?php esc_html_e( 'Currency', 'localform' ); ?></label>
						<input type="text" id="localform_currency" name="localform_settings[currency]" value="<?php echo esc_attr( $settings['currency'] ?? '' ); ?>" class="small-text" placeholder="&euro;">
						<span class="description"><?php esc_html_e( 'Shown in front of every price. Leave empty to use &#8364;.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_default_success_message"><?php esc_html_e( 'Default success message', 'localform' ); ?></label>
						<textarea id="localform_default_success_message" name="localform_settings[default_success_message]" data-richtext="1" rows="3" class="widefat" placeholder="<?php esc_attr_e( 'Thank you for your registration.', 'localform' ); ?>"><?php echo esc_textarea( $settings['default_success_message'] ?? '' ); ?></textarea>
						<span class="description"><?php esc_html_e( 'Shown after a successful submission when no per-form message is configured.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-builder">
				<h3><?php esc_html_e( 'Form Builder', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<?php // Paired hidden field: tells sanitize() the toggle was submitted, even unchecked. ?>
						<input type="hidden" name="localform_settings[default_light_mode]" value="0">
						<label class="localform-toggle" for="localform_default_light_mode">
							<input type="checkbox" class="localform-switch-input" id="localform_default_light_mode" name="localform_settings[default_light_mode]" value="1" <?php checked( Settings::default_light_mode() ); ?>>
							<?php esc_html_e( 'Light mode by default', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Hides the webhook URL, the redirect URL and the custom fields in the form editor, for every form that has not set its own preference. Each form can switch light mode on or off in its General settings.', 'localform' ); ?></span>
					</p>
					<fieldset class="localform-builder-features">
						<legend><?php esc_html_e( 'Features available in the form editor', 'localform' ); ?></legend>
						<p class="description">
							<?php esc_html_e( 'Untick a feature to take it out of the form editor for everyone on this site. Nothing a form already stores is changed or lost - a setting you hide keeps working exactly as it was, and ticking the feature again brings it back untouched.', 'localform' ); ?>
						</p>
						<?php // Tells sanitize() the list was on the page, so unticking every box is stored as the choice it is. ?>
						<input type="hidden" name="localform_settings[builder_features][_submitted]" value="1">
						<?php foreach ( Builder_Features::registry() as $slug => $feature ) : ?>
							<p class="localform-builder-feature">
								<label class="localform-toggle" for="localform_builder_feature_<?php echo esc_attr( $slug ); ?>">
									<input type="checkbox" class="localform-switch-input" id="localform_builder_feature_<?php echo esc_attr( $slug ); ?>" name="localform_settings[builder_features][<?php echo esc_attr( $slug ); ?>]" value="1" <?php checked( Builder_Features::is_enabled( $slug ) ); ?>>
									<?php echo esc_html( $feature['label'] ); ?>
								</label>
								<span class="description"><?php echo esc_html( $feature['description'] ); ?></span>
							</p>
						<?php endforeach; ?>
					</fieldset>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-access">
				<h3><?php esc_html_e( 'Access', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p class="description">
						<?php esc_html_e( 'Administrators can always do both. Give another role the responses on their own, so the person who reads the registrations does not need an administrator account to do it.', 'localform' ); ?>
					</p>
					<?php
					$role_caps  = Capabilities::role_settings();
					$cap_labels = Capabilities::labels();
					?>
					<table class="localform-settings-table localform-role-caps">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Role', 'localform' ); ?></th>
								<?php foreach ( $cap_labels as $cap => $label ) : ?>
									<th><?php echo esc_html( $label ); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<tr>
								<td><strong><?php echo esc_html( translate_user_role( 'Administrator' ) ); ?></strong></td>
								<?php foreach ( $cap_labels as $cap => $label ) : ?>
									<td>
										<input type="checkbox" checked disabled>
										<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
									</td>
								<?php endforeach; ?>
							</tr>
							<?php foreach ( Capabilities::assignable_roles() as $slug => $name ) : ?>
								<tr>
									<td><?php echo esc_html( $name ); ?></td>
									<?php foreach ( $cap_labels as $cap => $label ) : ?>
										<?php $id = 'localform_role_' . $slug . '_' . $cap; ?>
										<td>
											<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" name="localform_settings[role_caps][<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $cap ); ?>]" value="1" <?php checked( in_array( $cap, $role_caps[ $slug ] ?? [], true ) ); ?>>
											<label for="<?php echo esc_attr( $id ); ?>" class="screen-reader-text">
												<?php
												printf(
													/* translators: 1: capability name, 2: role name */
													esc_html__( '%1$s for %2$s', 'localform' ),
													esc_html( $label ),
													esc_html( $name )
												);
												?>
											</label>
										</td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<p class="description">
						<?php esc_html_e( 'Managing forms includes viewing responses. A role plugin such as Members or User Role Editor sees these two permissions as well, and either screen can grant them.', 'localform' ); ?>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-review-request">
				<h3><?php esc_html_e( 'Feedback and credit', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<?php // Paired hidden field: tells sanitize() the toggle was submitted, even unchecked. ?>
						<input type="hidden" name="localform_settings[review_requests_enabled]" value="0">
						<label class="localform-toggle" for="localform_review_requests_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_review_requests_enabled" name="localform_settings[review_requests_enabled]" value="1" <?php checked( Settings::review_requests_enabled() ); ?>>
							<?php esc_html_e( 'Ask for a review on WordPress.org', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Shows one dismissible notice on the Forms and Responses screens once this site has collected 25 responses, and keeps a "Rate LocalForm" link on the Plugins row. Switch it off and LocalForm never asks. Nothing is sent anywhere either way - the link opens WordPress.org in your browser.', 'localform' ); ?></span>
					</p>
					<p>
						<?php // Paired hidden field: tells sanitize() the toggle was submitted, even unchecked. ?>
						<input type="hidden" name="localform_settings[credit_enabled]" value="0">
						<label class="localform-toggle" for="localform_credit_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_credit_enabled" name="localform_settings[credit_enabled]" value="1" <?php checked( Settings::credit_enabled() ); ?>>
							<?php esc_html_e( 'Credit LocalForm under my forms', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Adds a small "Powered by LocalForm" line under every form on your site, linking to localform.dev. Off unless you switch it on, and nothing about the form changes either way. The link carries nothing about your site, and nobody who follows it is reported back to you or to us.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Renders the Email settings section.
	 */
	public static function render_settings_section_email(): void {
		$settings = Settings::get_settings();
		$base_url = admin_url( 'admin.php?page=localform-settings&section=email' );

		$sub = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : 'config'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $sub, [ 'config', 'log' ], true ) ) {
			$sub = 'config';
		}
		?>
		<nav class="localform-settings-sub-nav" aria-label="<?php esc_attr_e( 'Email sub-sections', 'localform' ); ?>">
			<a href="<?php echo esc_url( $base_url . '&sub=config' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo 'config' === $sub ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Configuration', 'localform' ); ?>
			</a>
			<a href="<?php echo esc_url( $base_url . '&sub=log' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo 'log' === $sub ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Delivery log', 'localform' ); ?>
			</a>
		</nav>
		<?php
		if ( 'log' === $sub ) {
			self::render_settings_section_email_log();
			return;
		}

		self::render_test_email_notice();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="email">

			<div class="localform-settings-card" id="localform-section-email-notifications">
				<h3><?php esc_html_e( 'Email Notifications', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<?php // Paired hidden field: tells sanitize() the toggle was submitted, even unchecked. ?>
						<input type="hidden" name="localform_settings[emails_enabled]" value="0">
						<label class="localform-toggle" for="localform_emails_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_emails_enabled" name="localform_settings[emails_enabled]" value="1" <?php checked( Settings::emails_enabled() ); ?>>
							<?php esc_html_e( 'Send notification emails', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Off means LocalForm sends no admin notifications and no registrant confirmations, for any form, and the Email Notifications panel is hidden in the form editor. Each form keeps its saved settings for when you switch this back on.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-email-sender">
				<h3><?php esc_html_e( 'Email Sender', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label for="localform_email_from_name"><?php esc_html_e( 'From name', 'localform' ); ?></label>
						<input type="text" id="localform_email_from_name" name="localform_settings[email_from_name]" value="<?php echo esc_attr( $settings['email_from_name'] ?? '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'blogname' ) ); ?>">
						<span class="description"><?php esc_html_e( 'Sender name shown in email clients. Leave empty to use the site name.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_email_from_address"><?php esc_html_e( 'From email', 'localform' ); ?></label>
						<input type="email" id="localform_email_from_address" name="localform_settings[email_from_address]" value="<?php echo esc_attr( $settings['email_from_address'] ?? '' ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<span class="description"><?php esc_html_e( 'Sender address. Leave empty to use the WordPress admin email.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_email_reply_to"><?php esc_html_e( 'Reply-To', 'localform' ); ?></label>
						<input type="email" id="localform_email_reply_to" name="localform_settings[email_reply_to]" value="<?php echo esc_attr( $settings['email_reply_to'] ?? '' ); ?>" class="regular-text">
						<span class="description"><?php esc_html_e( 'Optional. Replies go to this address instead of the from address.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>

		<?php self::render_test_email_card(); ?>
		<?php
	}

	/**
	 * The result of the last test send, shown once on return from it.
	 */
	private static function render_test_email_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of the result of an already-verified request.
		$result = isset( $_GET['localform_test_email'] ) ? sanitize_key( wp_unslash( $_GET['localform_test_email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'sent' === $result ) {
			?>
			<div class="notice notice-success">
				<p><?php esc_html_e( 'The test email was handed to the mailer. If it does not arrive, the problem is between this site and the inbox - check spam, then the delivery log below.', 'localform' ); ?></p>
			</div>
			<?php
		} elseif ( 'failed' === $result ) {
			?>
			<div class="notice notice-error">
				<p><?php esc_html_e( 'The test email could not be sent. The delivery log has what the mailer said.', 'localform' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * The "does mail leave this site at all?" button.
	 *
	 * Its own form rather than a control inside the settings form: it posts to
	 * admin-post.php and sends a message, which is not something to do by
	 * saving a settings screen.
	 */
	private static function render_test_email_card(): void {
		$current = wp_get_current_user();
		?>
		<div class="localform-settings-card" id="localform-section-email-test">
			<h3><?php esc_html_e( 'Test Delivery', 'localform' ); ?></h3>
			<div class="localform-form-settings">
				<p class="description"><?php esc_html_e( 'Sends one message from this site, using the sender settings above, and records the result in the delivery log. Nothing else is changed.', 'localform' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'localform_send_test_email' ); ?>
					<input type="hidden" name="action" value="localform_send_test_email">
					<p>
						<label for="localform_test_email"><?php esc_html_e( 'Send a test email to', 'localform' ); ?></label>
						<input type="email" id="localform_test_email" name="test_email" value="<?php echo esc_attr( $current->user_email ); ?>" class="regular-text">
					</p>
					<?php submit_button( __( 'Send test email', 'localform' ), 'secondary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the email delivery log.
	 *
	 * Deliberately the same shape as the webhook log next door: the question
	 * ("did this actually go out, and what did the other end say?") is the
	 * same one, and answering it in two different layouts would be the only
	 * difference worth noticing.
	 */
	public static function render_settings_section_email_log(): void {
		$base_url = admin_url( 'admin.php?page=localform-settings&section=email&sub=log' );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters, no state change.
		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;
		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $status, [ 'sent', 'failed' ], true ) ) {
			$status = '';
		}

		$per_page = 25;
		$forms    = Form::all();
		$titles   = [];
		foreach ( $forms as $f ) {
			$titles[ (int) $f->id ] = $f->title;
		}

		$args = [ 'form_id' => $form_id, 'status' => $status ];

		$total       = Email_Log::count_logs( $args );
		$total_pages = (int) ceil( $total / $per_page );
		$paged       = min( $paged, max( 1, $total_pages ) );
		$logs        = Email_Log::get_logs( $args + [ 'limit' => $per_page, 'offset' => ( $paged - 1 ) * $per_page ] );

		$type_labels = [
			'admin'        => __( 'Notification', 'localform' ),
			'confirmation' => __( 'Confirmation', 'localform' ),
			'test'         => __( 'Test', 'localform' ),
		];
		?>
		<div class="localform-settings-card">
			<form method="get" class="localform-log-filter">
				<input type="hidden" name="page" value="localform-settings">
				<input type="hidden" name="section" value="email">
				<input type="hidden" name="sub" value="log">
				<select name="form_id" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All forms', 'localform' ); ?></option>
					<?php foreach ( $forms as $f ) : ?>
						<option value="<?php echo esc_attr( $f->id ); ?>" <?php selected( $form_id, $f->id ); ?>><?php echo esc_html( $f->title ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="status" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All statuses', 'localform' ); ?></option>
					<option value="sent" <?php selected( $status, 'sent' ); ?>><?php esc_html_e( 'Sent', 'localform' ); ?></option>
					<option value="failed" <?php selected( $status, 'failed' ); ?>><?php esc_html_e( 'Failed', 'localform' ); ?></option>
				</select>
			</form>

			<table class="localform-settings-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Form', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Type', 'localform' ); ?></th>
						<th><?php esc_html_e( 'To', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Subject', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Status', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Date', 'localform' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr>
							<td colspan="6" class="localform-table-empty"><?php esc_html_e( 'No emails logged yet.', 'localform' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $logs as $log ) : ?>
						<tr>
							<td><?php echo $log->form_id && isset( $titles[ (int) $log->form_id ] ) ? esc_html( $titles[ (int) $log->form_id ] ) : esc_html__( '-', 'localform' ); ?></td>
							<td><?php echo esc_html( $type_labels[ $log->type ] ?? $log->type ); ?></td>
							<td><?php echo esc_html( $log->recipient ); ?></td>
							<td><?php echo esc_html( $log->subject ); ?></td>
							<td>
								<span class="localform-status localform-status--<?php echo esc_attr( sanitize_html_class( $log->status ) ); ?>">
									<?php echo 'sent' === $log->status ? esc_html__( 'Sent', 'localform' ) : esc_html__( 'Failed', 'localform' ); ?>
								</span>
							</td>
							<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $log->created_at ) ); ?></td>
						</tr>
						<?php if ( ! empty( $log->error ) ) : ?>
							<tr class="localform-table-detail-row">
								<td colspan="6"><code><?php echo esc_html( $log->error ); ?></code></td>
							</tr>
						<?php endif; ?>
					<?php endforeach; ?>
				</tbody>
			</table>

			<p class="description">
				<?php
				printf(
					/* translators: %d: number of days email logs are kept */
					esc_html__( 'Entries are deleted after %d days. Message bodies are never stored - only who a message went to and whether the mailer took it.', 'localform' ),
					(int) Settings::get_email_log_retention_days()
				);
				?>
			</p>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="localform-table-pagination">
					<?php
					echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() output is already escaped by core.
						[
							'base'      => add_query_arg( 'paged', '%#%', $base_url ),
							'format'    => '',
							'prev_text' => __( '&laquo;', 'localform' ),
							'next_text' => __( '&raquo;', 'localform' ),
							'total'     => $total_pages,
							'current'   => $paged,
						]
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the Data settings section.
	 */
	public static function render_settings_section_data(): void {
		$settings = Settings::get_settings();

		self::render_import_notice();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="data">

			<div class="localform-settings-card" id="localform-section-retention">
				<h3><?php esc_html_e( 'Data Retention', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label for="localform_submission_retention_days"><?php esc_html_e( 'Keep submissions for', 'localform' ); ?></label>
						<input type="number" id="localform_submission_retention_days" name="localform_settings[submission_retention_days]" value="<?php echo esc_attr( (string) (int) ( $settings['submission_retention_days'] ?? 0 ) ); ?>" min="0" step="1" class="small-text">
						<?php esc_html_e( 'days', 'localform' ); ?>
						<span class="description"><?php esc_html_e( 'Submissions older than this are deleted automatically. Set to 0 to keep them indefinitely.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_webhook_log_retention_days"><?php esc_html_e( 'Keep webhook logs for', 'localform' ); ?></label>
						<input type="number" id="localform_webhook_log_retention_days" name="localform_settings[webhook_log_retention_days]" value="<?php echo esc_attr( (string) (int) ( $settings['webhook_log_retention_days'] ?? 30 ) ); ?>" min="1" step="1" class="small-text">
						<?php esc_html_e( 'days', 'localform' ); ?>
					</p>
					<p>
						<label for="localform_email_log_retention_days"><?php esc_html_e( 'Keep email logs for', 'localform' ); ?></label>
						<input type="number" id="localform_email_log_retention_days" name="localform_settings[email_log_retention_days]" value="<?php echo esc_attr( (string) (int) ( $settings['email_log_retention_days'] ?? 30 ) ); ?>" min="1" step="1" class="small-text">
						<?php esc_html_e( 'days', 'localform' ); ?>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-encryption">
				<h3><?php esc_html_e( 'Encryption at Rest', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<?php if ( Encryption::is_available() ) : ?>
						<p>
							<label class="localform-toggle" for="localform_encrypt_submissions">
								<input type="checkbox" class="localform-switch-input" id="localform_encrypt_submissions" name="localform_settings[encrypt_submissions]" value="1" <?php checked( ! empty( $settings['encrypt_submissions'] ) ); ?>>
								<?php esc_html_e( 'Encrypt stored responses', 'localform' ); ?>
							</label>
							<span class="description">
								<?php esc_html_e( 'Answers are encrypted before they are written to the database, so a copy of the database is not a copy of everyone\'s answers. The key lives in wp-config.php and is never stored in the database.', 'localform' ); ?>
							</span>
						</p>
						<?php if ( ! empty( $settings['encrypt_submissions'] ) ) : ?>
							<p class="description">
								<?php esc_html_e( 'New responses are being encrypted. Responses stored before you switched this on are still readable in the database - convert them with:', 'localform' ); ?>
								<code>wp localform encrypt-submissions</code>
							</p>
							<p class="description">
								<?php esc_html_e( 'Searching responses is slower while encryption is on, because answers have to be decrypted before they can be matched.', 'localform' ); ?>
							</p>
						<?php endif; ?>
					<?php else : ?>
						<p>
							<?php if ( Encryption::key_is_too_short() ) : ?>
								<?php esc_html_e( 'The encryption key in your wp-config.php is too short to use. It needs to be at least 32 characters.', 'localform' ); ?>
							<?php else : ?>
								<?php esc_html_e( 'To encrypt stored responses, add a key to your wp-config.php. Generate a long random string, keep a copy somewhere safe, and add:', 'localform' ); ?>
							<?php endif; ?>
						</p>
						<p>
							<code>define( 'LOCALFORM_ENCRYPTION_KEY', '<?php echo esc_html( wp_generate_password( 64, false ) ); ?>' );</code>
						</p>
						<p class="description">
							<strong><?php esc_html_e( 'Keep this key safe.', 'localform' ); ?></strong>
							<?php esc_html_e( 'Responses encrypted with it cannot be read without it - losing it means losing them. Do not store it in the same place as your database backups, because keeping the two apart is the entire point.', 'localform' ); ?>
						</p>
					<?php endif; ?>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-uninstall">
				<h3><?php esc_html_e( 'Plugin Removal', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_keep_data_on_uninstall">
							<input type="checkbox" class="localform-switch-input" id="localform_keep_data_on_uninstall" name="localform_settings[keep_data_on_uninstall]" value="1" <?php checked( Settings::keep_data_on_uninstall() ); ?>>
							<?php esc_html_e( 'Keep my data when the plugin is deleted', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'By default, deleting LocalForm permanently removes every form, submission and webhook log. Enable this to leave that data in the database so it is still there if you reinstall later.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>

		<?php self::render_backup_card(); ?>
		<?php
	}

	/**
	 * Renders the notice summarising the outcome of a backup import.
	 */
	private static function render_import_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of the result of an already-verified request.
		if ( isset( $_GET['localform_import_error'] ) ) {
			?>
			<div class="notice notice-error is-dismissible">
				<p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['localform_import_error'] ) ) ); ?></p>
			</div>
			<?php
			return;
		}

		if ( ! isset( $_GET['localform_imported'] ) ) {
			return;
		}

		$created     = isset( $_GET['localform_created'] ) ? absint( $_GET['localform_created'] ) : 0;
		$replaced    = isset( $_GET['localform_replaced'] ) ? absint( $_GET['localform_replaced'] ) : 0;
		$skipped     = isset( $_GET['localform_skipped'] ) ? absint( $_GET['localform_skipped'] ) : 0;
		$submissions = isset( $_GET['localform_submissions'] ) ? absint( $_GET['localform_submissions'] ) : 0;
		$failed      = isset( $_GET['localform_failed'] ) ? absint( $_GET['localform_failed'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="notice notice-<?php echo $failed > 0 ? 'warning' : 'success'; ?> is-dismissible">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of forms created, 2: forms replaced, 3: forms skipped, 4: submissions restored */
						__( 'Backup restored: %1$d forms added, %2$d replaced, %3$d skipped, %4$d submissions restored.', 'localform' ),
						$created,
						$replaced,
						$skipped,
						$submissions
					)
				);
				?>
				<?php if ( $failed > 0 ) : ?>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of entries that could not be restored */
							_n( '%d entry could not be restored.', '%d entries could not be restored.', $failed, 'localform' ),
							$failed
						)
					);
					?>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Renders the Backup & Restore card.
	 */
	private static function render_backup_card(): void {
		?>
		<div class="localform-settings-card" id="localform-section-backup">
			<h3><?php esc_html_e( 'Backup &amp; Restore', 'localform' ); ?></h3>
			<div class="localform-form-settings">
				<p>
					<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_export_backup' ), 'localform_export_backup' ) ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Download backup', 'localform' ); ?>
					</a>
					<span class="description"><?php esc_html_e( 'Downloads a JSON file with every form, its submissions and your plugin settings. Webhook logs are not included. Keep the file somewhere safe: it contains all the personal data your forms have collected.', 'localform' ); ?></span>
				</p>
			</div>

			<h4><?php esc_html_e( 'Restore a backup', 'localform' ); ?></h4>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="localform-form-settings">
				<?php wp_nonce_field( 'localform_import_backup', 'localform_import_backup_nonce' ); ?>
				<input type="hidden" name="action" value="localform_import_backup">

				<p>
					<label for="localform_backup_file"><?php esc_html_e( 'Backup file', 'localform' ); ?></label>
					<input type="file" id="localform_backup_file" name="backup_file" accept=".json,application/json" required>
				</p>
				<p>
					<label for="localform_import_mode"><?php esc_html_e( 'If a form in the file already exists here', 'localform' ); ?></label>
					<select id="localform_import_mode" name="import_mode">
						<option value="skip"><?php esc_html_e( 'Leave the existing form untouched', 'localform' ); ?></option>
						<option value="replace"><?php esc_html_e( 'Replace it with the version from the backup', 'localform' ); ?></option>
					</select>
					<span class="description"><?php esc_html_e( 'Forms are matched on their slug. Forms in the file that do not exist here are always added. Replacing a form also replaces its submissions with the ones from the backup.', 'localform' ); ?></span>
				</p>
				<p>
					<label class="localform-toggle" for="localform_import_submissions">
						<input type="checkbox" class="localform-switch-input" id="localform_import_submissions" name="import_submissions" value="1" checked>
						<?php esc_html_e( 'Restore submissions as well as forms', 'localform' ); ?>
					</label>
				</p>
				<p>
					<label class="localform-toggle" for="localform_import_settings">
						<input type="checkbox" class="localform-switch-input" id="localform_import_settings" name="import_settings" value="1">
						<?php esc_html_e( 'Also overwrite my plugin settings with the ones in the file', 'localform' ); ?>
					</label>
				</p>

				<?php submit_button( __( 'Restore backup', 'localform' ), 'secondary', 'submit', true, [ 'onclick' => "return confirm('" . esc_js( __( 'Restore this backup? Existing forms are only changed if you chose to replace them.', 'localform' ) ) . "');" ] ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the Webhooks settings section with sub-tabs for Configuration and Logs.
	 */
	public static function render_settings_section_webhooks(): void {
		/**
		 * Filters the sub-tabs rendered inside the Webhooks settings section.
		 * Each entry must contain: 'slug' (string), 'label' (string), 'callback' (callable).
		 * Slugs are inserted between Configuration and Logs.
		 *
		 * @since 0.7.0
		 *
		 * @param array $tabs Extra sub-tab definitions.
		 */
		$extra_tabs = (array) apply_filters( 'localform_webhook_sub_tabs', [] );

		// Keep only the last definition per slug, so a later registration
		// replaces an earlier one instead of rendering both side by side.
		$by_slug = [];
		foreach ( $extra_tabs as $tab ) {
			if ( ! empty( $tab['slug'] ) ) {
				$by_slug[ $tab['slug'] ] = $tab;
			}
		}
		$extra_tabs = array_values( $by_slug );

		$allowed = [ 'config', 'logs' ];
		foreach ( $extra_tabs as $tab ) {
			if ( ! empty( $tab['slug'] ) ) {
				$allowed[] = sanitize_key( $tab['slug'] );
			}
		}

		$sub = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : 'config'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $sub, $allowed, true ) ) {
			$sub = 'config';
		}
		$base_url = admin_url( 'admin.php?page=localform-settings&section=webhooks' );
		$settings = Settings::get_settings();
		?>
		<nav class="localform-settings-sub-nav" aria-label="<?php esc_attr_e( 'Webhook sub-sections', 'localform' ); ?>">
			<a href="<?php echo esc_url( $base_url . '&sub=config' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo $sub === 'config' ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Configuration', 'localform' ); ?>
			</a>
			<?php foreach ( $extra_tabs as $tab ) : ?>
				<a href="<?php echo esc_url( $base_url . '&sub=' . rawurlencode( $tab['slug'] ) ); ?>"
				   class="localform-settings-sub-nav-item<?php echo $sub === $tab['slug'] ? ' is-active' : ''; ?>">
					<?php echo esc_html( $tab['label'] ); ?>
				</a>
			<?php endforeach; ?>
			<a href="<?php echo esc_url( $base_url . '&sub=logs' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo $sub === 'logs' ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Logs', 'localform' ); ?>
			</a>
		</nav>
		<?php
		foreach ( $extra_tabs as $tab ) {
			if ( $sub === $tab['slug'] && is_callable( $tab['callback'] ) ) {
				call_user_func( $tab['callback'] );
				return;
			}
		}

		if ( $sub === 'logs' ) {
			self::render_settings_section_webhook_logs();
			return;
		}
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="webhooks">

			<div class="localform-settings-card" id="localform-section-delivery">
				<h3><?php esc_html_e( 'Delivery', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label for="localform_default_webhook_url"><?php esc_html_e( 'Default Webhook URL', 'localform' ); ?></label>
						<input type="url" id="localform_default_webhook_url" name="localform_settings[default_webhook_url]" value="<?php echo esc_attr( $settings['default_webhook_url'] ?? '' ); ?>" class="widefat">
						<span class="description"><?php esc_html_e( 'Used as fallback when a form does not define its own webhook URL. A single form can step out of it with "Do not use the default webhook" in its General panel.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_webhook_secret"><?php esc_html_e( 'Webhook Secret Key', 'localform' ); ?></label>
						<input type="text" id="localform_webhook_secret" name="localform_settings[webhook_secret]" value="<?php echo esc_attr( $settings['webhook_secret'] ?? '' ); ?>" class="widefat">
						<span class="description"><?php esc_html_e( 'Used to sign outgoing webhooks with HMAC-SHA256.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-redirect">
				<h3><?php esc_html_e( 'Redirect', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label for="localform_webhook_redirect_key"><?php esc_html_e( 'Response key', 'localform' ); ?></label>
						<input type="text" id="localform_webhook_redirect_key" name="localform_settings[webhook_redirect_key]" value="<?php echo esc_attr( $settings['webhook_redirect_key'] ?? 'redirect_url' ); ?>" class="regular-text">
						<span class="description"><?php esc_html_e( 'The key in the webhook\'s JSON response body that contains the redirect URL. Default: redirect_url', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_webhook_redirect_header"><?php esc_html_e( 'Response header', 'localform' ); ?></label>
						<input type="text" id="localform_webhook_redirect_header" name="localform_settings[webhook_redirect_header]" value="<?php echo esc_attr( $settings['webhook_redirect_header'] ?? 'X-LocalForm-Redirect' ); ?>" class="regular-text">
						<span class="description"><?php esc_html_e( 'The HTTP response header name the webhook can set to trigger a redirect. Default: X-LocalForm-Redirect', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Renders the Appearance settings section.
	 */
	public static function render_settings_section_appearance(): void {
		$settings = Settings::get_settings();
		$colors   = Settings::get_default_colors();
		$footer_enabled = ! isset( $settings['footer_enabled'] ) || ! empty( $settings['footer_enabled'] );
		$color_labels   = [
			'primary_color'    => __( 'Primary', 'localform' ),
			'background_color' => __( 'Background', 'localform' ),
			'card_color'       => __( 'Card', 'localform' ),
			'text_color'       => __( 'Text', 'localform' ),
		];
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="appearance">

			<div class="localform-settings-card" id="localform-section-colors">
				<h3><?php esc_html_e( 'Default Colors', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label><?php esc_html_e( 'Form Colors', 'localform' ); ?></label>
						<span style="display:flex;gap:20px;flex-wrap:wrap;margin-top:6px">
							<?php foreach ( $color_labels as $key => $label ) : ?>
								<label for="localform_default_<?php echo esc_attr( $key ); ?>" style="display:flex;align-items:center;gap:6px;font-weight:400">
									<input type="color" id="localform_default_<?php echo esc_attr( $key ); ?>" name="localform_settings[default_colors][<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $colors[ $key ] ); ?>">
									<?php echo esc_html( $label ); ?>
								</label>
							<?php endforeach; ?>
						</span>
						<span class="description"><?php esc_html_e( 'Starting colors for new forms and fallback for forms without custom styles.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-footer">
				<h3><?php esc_html_e( 'Form Footer', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_footer_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_footer_enabled" name="localform_settings[footer_enabled]" value="1" <?php checked( $footer_enabled ); ?>>
							<?php esc_html_e( 'Show footer on all forms by default', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Can be overridden per form on the form\'s Design tab.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_footer_text"><?php esc_html_e( 'Footer Content', 'localform' ); ?></label>
						<textarea id="localform_footer_text" name="localform_settings[footer_text]" data-richtext="1" rows="3" class="widefat"><?php echo esc_textarea( $settings['footer_text'] ?? '' ); ?></textarea>
						<span class="description"><?php esc_html_e( 'Shown at the bottom of every form. HTML is allowed, e.g. links to your privacy policy.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Renders the Security settings section.
	 */
	public static function render_settings_section_security(): void {
		$sub = isset( $_GET['sub'] ) ? sanitize_key( wp_unslash( $_GET['sub'] ) ) : 'config'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $sub, [ 'config', 'log' ], true ) ) {
			$sub = 'config';
		}

		$base_url = admin_url( 'admin.php?page=localform-settings&section=security' );
		?>
		<nav class="localform-settings-sub-nav" aria-label="<?php esc_attr_e( 'Security sub-sections', 'localform' ); ?>">
			<a href="<?php echo esc_url( $base_url . '&sub=config' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo 'config' === $sub ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Settings', 'localform' ); ?>
			</a>
			<a href="<?php echo esc_url( $base_url . '&sub=log' ); ?>"
			   class="localform-settings-sub-nav-item<?php echo 'log' === $sub ? ' is-active' : ''; ?>">
				<?php esc_html_e( 'Blocked attempts', 'localform' ); ?>
			</a>
		</nav>
		<?php
		if ( 'log' === $sub ) {
			self::render_settings_section_spam_log();
			return;
		}

		$settings  = Settings::get_settings();
		$providers = Captcha::providers();
		?>
		<form method="post" action="options.php">
			<?php settings_fields( 'localform_settings' ); ?>
			<input type="hidden" name="localform_settings[_section]" value="security">

			<div class="localform-settings-card" id="localform-section-honeypot">
				<h3><?php esc_html_e( 'Spam Protection', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_enable_honeypot">
							<input type="checkbox" class="localform-switch-input" id="localform_enable_honeypot" name="localform_settings[enable_honeypot]" value="1" <?php checked( ! empty( $settings['enable_honeypot'] ) ); ?>>
							<?php esc_html_e( 'Enable honeypot field', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Adds an invisible field to block most automated spam without affecting real users.', 'localform' ); ?></span>
					</p>
					<p>
						<label class="localform-toggle" for="localform_enable_bot_token">
							<input type="checkbox" class="localform-switch-input" id="localform_enable_bot_token" name="localform_settings[enable_bot_token]" value="1" <?php checked( ! empty( $settings['enable_bot_token'] ) ); ?>>
							<?php esc_html_e( 'Require a browser check', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Rejects submissions that never loaded the form in a browser, or that arrive within a few seconds of it loading. Invisible to visitors - there is no puzzle to solve.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_min_fill_seconds"><?php esc_html_e( 'Minimum fill time', 'localform' ); ?></label>
						<input type="number" id="localform_min_fill_seconds" name="localform_settings[min_fill_seconds]" value="<?php echo esc_attr( (string) (int) ( $settings['min_fill_seconds'] ?? 3 ) ); ?>" min="0" max="600" step="1" class="small-text">
						<?php esc_html_e( 'seconds', 'localform' ); ?>
						<span class="description"><?php esc_html_e( 'How quickly after the form loads a submission is treated as automated. Raise it for a long form; set it to 0 to accept any speed. Only applies with the browser check on.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-content-filter">
				<h3><?php esc_html_e( 'Content Filter', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p class="description">
						<?php esc_html_e( 'The checks above ask where a submission came from. These ask what is in it - which is what catches spam sent through a real browser.', 'localform' ); ?>
					</p>
					<p>
						<label class="localform-toggle" for="localform_content_filter_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_content_filter_enabled" name="localform_settings[content_filter_enabled]" value="1" <?php checked( ! empty( $settings['content_filter_enabled'] ) ); ?>>
							<?php esc_html_e( 'Check what was submitted', 'localform' ); ?>
						</label>
					</p>
					<p>
						<label for="localform_max_links"><?php esc_html_e( 'Maximum links', 'localform' ); ?></label>
						<input type="number" id="localform_max_links" name="localform_settings[max_links]" value="<?php echo esc_attr( (string) (int) ( $settings['max_links'] ?? 5 ) ); ?>" min="0" step="1" class="small-text">
						<span class="description"><?php esc_html_e( 'Submissions containing more links than this are rejected. 0 switches the link check off and leaves the lists below working.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_blocked_words"><?php esc_html_e( 'Blocked words', 'localform' ); ?></label>
						<textarea id="localform_blocked_words" name="localform_settings[blocked_words]" rows="4" class="widefat" placeholder="<?php esc_attr_e( 'One word or phrase per line', 'localform' ); ?>"><?php echo esc_textarea( (string) ( $settings['blocked_words'] ?? '' ) ); ?></textarea>
						<span class="description"><?php esc_html_e( 'One per line. A single word is matched whole, so blocking "cash" does not also block "cashier"; anything with a space or punctuation in it is matched as written.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_blocked_email_domains"><?php esc_html_e( 'Blocked email domains', 'localform' ); ?></label>
						<textarea id="localform_blocked_email_domains" name="localform_settings[blocked_email_domains]" rows="3" class="widefat" placeholder="example.com"><?php echo esc_textarea( (string) ( $settings['blocked_email_domains'] ?? '' ) ); ?></textarea>
						<span class="description"><?php esc_html_e( 'One per line. Subdomains are covered too, so example.com also blocks mail.example.com. Use it for the throwaway-address providers your spam arrives from.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_blocked_ips"><?php esc_html_e( 'Blocked IP addresses', 'localform' ); ?></label>
						<textarea id="localform_blocked_ips" name="localform_settings[blocked_ips]" rows="3" class="widefat" placeholder="203.0.113.4&#10;203.0.113.*"><?php echo esc_textarea( (string) ( $settings['blocked_ips'] ?? '' ) ); ?></textarea>
						<span class="description"><?php esc_html_e( 'One per line. A trailing * blocks a range. Applies to every form on the site, whatever its own settings say.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-captcha">
				<h3><?php esc_html_e( 'Challenge', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p class="description">
						<?php esc_html_e( 'A last resort for a site under sustained attack. Nothing is loaded from the provider, and nobody is challenged, until you enter keys and choose when to ask.', 'localform' ); ?>
					</p>
					<p>
						<label for="localform_captcha_provider"><?php esc_html_e( 'Provider', 'localform' ); ?></label>
						<select id="localform_captcha_provider" name="localform_settings[captcha_provider]">
							<option value=""><?php esc_html_e( 'None', 'localform' ); ?></option>
							<?php foreach ( $providers as $slug => $provider ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $settings['captcha_provider'] ?? '', $slug ); ?>><?php echo esc_html( $provider['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="description"><?php esc_html_e( 'Both are third-party services. Choosing one and entering its keys means submissions are checked with that provider - see the plugin readme for what is sent.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_captcha_site_key"><?php esc_html_e( 'Site key', 'localform' ); ?></label>
						<input type="text" id="localform_captcha_site_key" name="localform_settings[captcha_site_key]" value="<?php echo esc_attr( (string) ( $settings['captcha_site_key'] ?? '' ) ); ?>" class="widefat" autocomplete="off">
					</p>
					<p>
						<label for="localform_captcha_secret_key"><?php esc_html_e( 'Secret key', 'localform' ); ?></label>
						<input type="password" id="localform_captcha_secret_key" name="localform_settings[captcha_secret_key]" value="<?php echo esc_attr( Security::mask_secret( (string) ( $settings['captcha_secret_key'] ?? '' ) ) ); ?>" class="widefat" autocomplete="new-password">
					</p>
					<p>
						<label for="localform_captcha_mode"><?php esc_html_e( 'Ask a visitor to solve a challenge', 'localform' ); ?></label>
						<select id="localform_captcha_mode" name="localform_settings[captcha_mode]">
							<option value="off" <?php selected( $settings['captcha_mode'] ?? 'off', 'off' ); ?>><?php esc_html_e( 'Never', 'localform' ); ?></option>
							<option value="escalate" <?php selected( $settings['captcha_mode'] ?? 'off', 'escalate' ); ?>><?php esc_html_e( 'Only after repeated spam signals (recommended)', 'localform' ); ?></option>
							<option value="always" <?php selected( $settings['captcha_mode'] ?? 'off', 'always' ); ?>><?php esc_html_e( 'On every submission', 'localform' ); ?></option>
						</select>
						<span class="description"><?php esc_html_e( 'On the recommended setting nobody sees a challenge until their own device has already tripped the automated checks, so an ordinary visitor never meets one.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_captcha_escalate_after"><?php esc_html_e( 'Spam signals before challenging', 'localform' ); ?></label>
						<input type="number" id="localform_captcha_escalate_after" name="localform_settings[captcha_escalate_after]" value="<?php echo esc_attr( (string) (int) ( $settings['captcha_escalate_after'] ?? 2 ) ); ?>" min="1" step="1" class="small-text">
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-rate-limit">
				<h3><?php esc_html_e( 'Rate Limiting', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_rate_limit_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_rate_limit_enabled" name="localform_settings[rate_limit_enabled]" value="1" <?php checked( ! empty( $settings['rate_limit_enabled'] ) ); ?>>
							<?php esc_html_e( 'Limit submissions per IP address', 'localform' ); ?>
						</label>
					</p>
					<p>
						<label for="localform_rate_limit_max_attempts"><?php esc_html_e( 'Max submissions', 'localform' ); ?></label>
						<input type="number" id="localform_rate_limit_max_attempts" name="localform_settings[rate_limit_max_attempts]" value="<?php echo esc_attr( (string) (int) ( $settings['rate_limit_max_attempts'] ?? 10 ) ); ?>" min="1" step="1" class="small-text">
						<?php esc_html_e( 'per', 'localform' ); ?>
						<input type="number" id="localform_rate_limit_window" name="localform_settings[rate_limit_window]" value="<?php echo esc_attr( (string) (int) ( $settings['rate_limit_window'] ?? 3600 ) ); ?>" min="60" step="60" class="small-text">
						<?php esc_html_e( 'seconds', 'localform' ); ?>
						<span class="description"><?php esc_html_e( 'Counted per address. Everyone in one office shares one address, so a form your colleagues fill in wants its own setting - see Spam protection in the form builder.', 'localform' ); ?></span>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-duplicate">
				<h3><?php esc_html_e( 'Duplicate Submissions', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_duplicate_check_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_duplicate_check_enabled" name="localform_settings[duplicate_check_enabled]" value="1" <?php checked( ! empty( $settings['duplicate_check_enabled'] ) ); ?>>
							<?php esc_html_e( 'Block repeated identical submissions', 'localform' ); ?>
						</label>
					</p>
					<p>
						<label for="localform_duplicate_check_window"><?php esc_html_e( 'Remember submissions for', 'localform' ); ?></label>
						<input type="number" id="localform_duplicate_check_window" name="localform_settings[duplicate_check_window]" value="<?php echo esc_attr( (string) (int) ( $settings['duplicate_check_window'] ?? 300 ) ); ?>" min="30" step="30" class="small-text">
						<?php esc_html_e( 'seconds', 'localform' ); ?>
					</p>
				</div>
			</div>

			<div class="localform-settings-card" id="localform-section-spam-log">
				<h3><?php esc_html_e( 'Blocked Attempts Log', 'localform' ); ?></h3>
				<div class="localform-form-settings">
					<p>
						<label class="localform-toggle" for="localform_spam_log_enabled">
							<input type="checkbox" class="localform-switch-input" id="localform_spam_log_enabled" name="localform_settings[spam_log_enabled]" value="1" <?php checked( ! empty( $settings['spam_log_enabled'] ) ); ?>>
							<?php esc_html_e( 'Record submissions that were turned away', 'localform' ); ?>
						</label>
						<span class="description"><?php esc_html_e( 'Records the form, the reason and the time. The address is stored as a one-way hash, so repeat attempts group together without keeping anyone\'s IP address.', 'localform' ); ?></span>
					</p>
					<p>
						<label for="localform_spam_log_retention_days"><?php esc_html_e( 'Keep entries for', 'localform' ); ?></label>
						<input type="number" id="localform_spam_log_retention_days" name="localform_settings[spam_log_retention_days]" value="<?php echo esc_attr( (string) (int) ( $settings['spam_log_retention_days'] ?? 30 ) ); ?>" min="1" step="1" class="small-text">
						<?php esc_html_e( 'days', 'localform' ); ?>
					</p>
				</div>
			</div>

			<?php submit_button(); ?>
		</form>
		<?php
	}

	/**
	 * Renders the blocked-attempts log on the Settings page.
	 *
	 * The point of the screen is tuning, not forensics: the summary along the
	 * top is what tells an owner whether the protection is doing anything, and
	 * whether the reason it is doing it is one a real visitor could trip.
	 */
	public static function render_settings_section_spam_log(): void {
		$base_url = admin_url( 'admin.php?page=localform-settings&section=security&sub=log' );
		$form_id  = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$reason   = isset( $_GET['reason'] ) ? sanitize_key( wp_unslash( $_GET['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 25;
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$args = [
			'limit'   => $per_page,
			'offset'  => ( $paged - 1 ) * $per_page,
			'form_id' => $form_id,
			'reason'  => $reason,
		];

		$entries     = Spam_Log::get_entries( $args );
		$total       = Spam_Log::count_entries( [ 'form_id' => $form_id, 'reason' => $reason ] );
		$total_pages = (int) ceil( $total / $per_page );
		$summary     = Spam_Log::summary( 7, $form_id );
		$labels      = Spam_Log::reason_labels();

		$forms     = Form::all();
		$forms_map = [];
		foreach ( $forms as $f ) {
			$forms_map[ (int) $f->id ] = $f;
		}
		?>
		<div class="localform-settings-card">
			<?php if ( ! Spam_Log::is_enabled() ) : ?>
				<p class="description">
					<?php esc_html_e( 'Logging is switched off, so nothing new is being recorded.', 'localform' ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-settings&section=security' ) ); ?>"><?php esc_html_e( 'Turn it back on under Settings.', 'localform' ); ?></a>
				</p>
			<?php endif; ?>

			<p class="localform-spam-summary">
				<?php if ( $summary ) : ?>
					<strong>
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of blocked attempts */
								_n( '%s attempt blocked in the last 7 days', '%s attempts blocked in the last 7 days', array_sum( $summary ), 'localform' ),
								number_format_i18n( array_sum( $summary ) )
							)
						);
						?>
					</strong>
					<?php foreach ( $summary as $summary_reason => $count ) : ?>
						<span class="localform-spam-summary-item">
							<?php echo esc_html( ( $labels[ $summary_reason ] ?? $summary_reason ) . ': ' . number_format_i18n( $count ) ); ?>
						</span>
					<?php endforeach; ?>
				<?php else : ?>
					<?php esc_html_e( 'Nothing has been blocked in the last 7 days.', 'localform' ); ?>
				<?php endif; ?>
			</p>

			<form method="get" class="localform-log-filter">
				<input type="hidden" name="page" value="localform-settings">
				<input type="hidden" name="section" value="security">
				<input type="hidden" name="sub" value="log">
				<select name="form_id" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All forms', 'localform' ); ?></option>
					<?php foreach ( $forms as $f ) : ?>
						<option value="<?php echo esc_attr( $f->id ); ?>" <?php selected( $form_id, $f->id ); ?>><?php echo esc_html( $f->title ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="reason" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All reasons', 'localform' ); ?></option>
					<?php foreach ( $labels as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $reason, $slug ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'When', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Form', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Reason', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Details', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Client', 'localform' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! $entries ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No blocked attempts recorded yet.', 'localform' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $entries as $entry ) : ?>
						<tr>
							<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry->created_at ) ); ?></td>
							<td>
								<?php
								$entry_form = $forms_map[ (int) $entry->form_id ] ?? null;
								echo esc_html( $entry_form ? $entry_form->title : __( 'Unknown form', 'localform' ) );
								?>
							</td>
							<td><?php echo esc_html( Spam_Log::reason_label( (string) $entry->reason ) ); ?></td>
							<td><?php echo esc_html( (string) $entry->detail ); ?></td>
							<td>
								<?php // Enough of the hash to spot the same client twice, and far too little to reverse. ?>
								<code><?php echo esc_html( substr( (string) $entry->ip_hash, 0, 8 ) ?: '-' ); ?></code>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							[
								'base'      => add_query_arg( 'paged', '%#%', $base_url . ( $form_id ? '&form_id=' . $form_id : '' ) . ( $reason ? '&reason=' . rawurlencode( $reason ) : '' ) ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $total_pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
							]
						)
					);
					?>
				</div></div>
			<?php endif; ?>

			<?php if ( $total > 0 ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="localform-spam-log-clear">
					<?php wp_nonce_field( 'localform_clear_spam_log' ); ?>
					<input type="hidden" name="action" value="localform_clear_spam_log">
					<?php submit_button( __( 'Clear the log', 'localform' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the Webhook Logs section on the Settings page.
	 */
	public static function render_settings_section_webhook_logs(): void {
		$base_url  = admin_url( 'admin.php?page=localform-settings&section=webhooks&sub=logs' );
		$form_id   = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status    = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page  = 25;
		$paged     = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$offset    = ( $paged - 1 ) * $per_page;

		$forms     = Form::all();
		$forms_map = [];
		foreach ( $forms as $f ) {
			$forms_map[ (int) $f->id ] = $f;
		}

		$args = [ 'limit' => $per_page, 'offset' => $offset ];
		if ( $form_id ) {
			$args['form_id'] = $form_id;
		}
		if ( $status ) {
			$args['status'] = $status;
		}

		$logs        = Webhook::get_logs( $args );
		$total       = Webhook::count_logs( $args );
		$total_pages = (int) ceil( $total / $per_page );
		?>
		<div class="localform-settings-card">
			<form method="get" class="localform-log-filter">
				<input type="hidden" name="page" value="localform-settings">
				<input type="hidden" name="section" value="webhooks">
				<input type="hidden" name="sub" value="logs">
				<select name="form_id" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All forms', 'localform' ); ?></option>
					<?php foreach ( $forms as $f ) : ?>
						<option value="<?php echo esc_attr( $f->id ); ?>" <?php selected( $form_id, $f->id ); ?>><?php echo esc_html( $f->title ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="status" onchange="this.form.submit()">
					<option value=""><?php esc_html_e( 'All statuses', 'localform' ); ?></option>
					<option value="pending" <?php selected( $status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'localform' ); ?></option>
					<option value="completed" <?php selected( $status, 'completed' ); ?>><?php esc_html_e( 'Completed', 'localform' ); ?></option>
					<option value="failed" <?php selected( $status, 'failed' ); ?>><?php esc_html_e( 'Failed', 'localform' ); ?></option>
				</select>
			</form>

			<table class="localform-settings-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Form', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Submission', 'localform' ); ?></th>
						<th><?php esc_html_e( 'URL', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Status', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Attempts', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Response', 'localform' ); ?></th>
						<th><?php esc_html_e( 'Date', 'localform' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $logs ) ) : ?>
						<tr>
							<td colspan="8" class="localform-table-empty"><?php esc_html_e( 'No webhook logs found.', 'localform' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $logs as $log ) : ?>
						<?php
						$log_form     = $log->form_id ? ( $forms_map[ (int) $log->form_id ] ?? null ) : null;
						$status_class = 'localform-status--' . sanitize_html_class( $log->status );
						?>
						<tr>
							<td><?php echo esc_html( $log->id ); ?></td>
							<td><?php echo $log_form ? esc_html( $log_form->title ) : esc_html__( 'Unknown', 'localform' ); ?></td>
							<td><?php echo $log->submission_id ? esc_html( $log->submission_id ) : esc_html__( '-', 'localform' ); ?></td>
							<td><code><?php echo esc_html( $log->url ); ?></code></td>
							<td><span class="localform-status <?php echo esc_attr( $status_class ); ?>"><?php
							$status_labels = [
								'pending'   => __( 'Pending', 'localform' ),
								'completed' => __( 'Completed', 'localform' ),
								'failed'    => __( 'Failed', 'localform' ),
							];
							echo esc_html( $status_labels[ $log->status ] ?? ucfirst( $log->status ) );
						?></span></td>
							<td><?php echo esc_html( $log->attempts ); ?></td>
							<td><?php echo $log->response_code ? esc_html( $log->response_code ) : esc_html__( '-', 'localform' ); ?></td>
							<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $log->created_at ) ); ?></td>
						</tr>
						<tr class="localform-table-detail-row">
							<td colspan="8">
								<details>
									<summary><?php esc_html_e( 'Payload &amp; response', 'localform' ); ?></summary>
									<pre class="localform-log-payload"><?php echo esc_html( wp_json_encode( $log->payload, JSON_PRETTY_PRINT ) ); ?></pre>
									<?php if ( $log->response_body ) : ?>
										<pre class="localform-log-response"><?php echo esc_html( $log->response_body ); ?></pre>
									<?php endif; ?>
								</details>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="localform-table-pagination">
					<?php
					echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() output is already escaped by core.
						[
							'base'      => add_query_arg( 'paged', '%#%', $base_url ),
							'format'    => '',
							'prev_text' => __( '&laquo;', 'localform' ),
							'next_text' => __( '&raquo;', 'localform' ),
							'total'     => $total_pages,
							'current'   => $paged,
						]
					);
					?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function save_form(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_save_form', 'localform_save_form_nonce' );

		// Sanitize the whole request up front, before any of it is shaped,
		// stored, or handed to a filter an add-on may have hooked. Every value
		// below therefore starts from sanitized input; Form::save() applies the
		// stricter per-column rules (sanitize_key, esc_url_raw, absint, ...) on
		// top of that.
		$post = Security::sanitize_request( wp_unslash( $_POST ), '', Form::RICH_TEXT_KEYS ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.

		$form_id = isset( $post['form_id'] ) ? (int) $post['form_id'] : 0;

		/**
		 * Filters the form data assembled from the builder request, before it
		 * is handed to Form::save().
		 *
		 * Lets an add-on add, change or remove entries in `$data['fields']`
		 * (e.g. a question whose options it keeps in sync with its own
		 * settings). Form::sanitize_fields() still applies the per-type rules
		 * afterwards, so anything returned here is sanitized before storage.
		 *
		 * This runs on a save and only on a save, so a callback may refuse one
		 * outright. A callback that instead *shapes* the form should answer
		 * `localform_preview_form_data` with the same changes, or the builder's
		 * preview will show a form without them.
		 *
		 * @since 1.5.0
		 *
		 * @param array $data    Form data destined for Form::save().
		 * @param array $post    Sanitized POST payload of the builder request.
		 * @param int   $form_id Form being saved, or 0 when creating a new one.
		 */
		$data = (array) apply_filters( 'localform_form_data', self::form_data_from_request( $post, $form_id ), $post, $form_id );

		try {
			$form_id    = Form::save( $data, $form_id ?: null );
			$saved_form = Form::get( $form_id );
			// Use the persisted (and possibly de-duplicated) slug rather than the
			// raw POST value, since Form::save() may have altered it for uniqueness.
			$saved_slug = $saved_form ? $saved_form->slug : sanitize_title( $data['slug'] );
			Page::create_or_update( $form_id, $saved_slug );

			/**
			 * Fires after a form was saved from the builder.
			 *
			 * The place for an add-on to persist its own per-form settings from
			 * the same request - `$form_id` is the real ID, also for a form that
			 * was just created.
			 *
			 * @since 1.5.0
			 *
			 * @param int   $form_id Saved form ID.
			 * @param array $post    Sanitized POST payload of the builder request.
			 */
			do_action( 'localform_form_saved', $form_id, $post );
		} catch ( \Exception $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=localform-edit&form_id=' . $form_id . '&saved=1' ) );
		exit;
	}

	/**
	 * Shape one builder request into the form data Form::save() takes.
	 *
	 * The builder posts a screen, not a form record: parallel arrays for the
	 * custom fields, checkboxes that say nothing when they are off, per-field
	 * arrays keyed by the card's id. Turning that into form data is the same
	 * job whether the request is going to be saved or only previewed, so both
	 * ends call this and the preview cannot end up shaping the payload
	 * differently from the save it is standing in for.
	 *
	 * @param array $post    Already-sanitized POST payload of a builder request.
	 * @param int   $form_id Form being edited, 0 when creating.
	 * @return array Form data, filtered through `localform_form_data`.
	 */
	private static function form_data_from_request( array $post, int $form_id ): array {
		// Shape the sanitized POST arrays into the fields array Form::save()
		// expects. Form::sanitize_fields() still applies the per-type rules.
		$fields = [];
		if ( isset( $post['fields'] ) && is_array( $post['fields'] ) ) {
			foreach ( $post['fields'] as $raw_field ) {
				$raw_field = (array) $raw_field;
				$shaped    = [
					'id'          => $raw_field['id'] ?? uniqid( 'field_' ),
					'label'       => $raw_field['label'] ?? '',
					'name'        => $raw_field['name'] ?? '',
					'type'        => $raw_field['type'] ?? 'text',
					'required'    => ! empty( $raw_field['required'] ),
					'placeholder' => $raw_field['placeholder'] ?? '',
					'options'     => isset( $raw_field['options'] ) ? (array) $raw_field['options'] : [],
					'content'     => $raw_field['content'] ?? '',
					'images'      => isset( $raw_field['images'] ) ? (array) $raw_field['images'] : [],
				];
				// Preserve unknown keys (e.g. an add-on's per-field config such
				// as a condition) so the `localform_sanitize_field` filter sees
				// them; the add-on is responsible for validating what it keeps.
				$fields[] = array_merge( $raw_field, $shaped );
			}
		}

		// Shape the parallel key/value POST arrays into custom field pairs.
		$custom_fields = [];
		if ( isset( $post['custom_fields'] ) && is_array( $post['custom_fields'] ) ) {
			$keys   = (array) ( $post['custom_fields']['key'] ?? [] );
			$values = (array) ( $post['custom_fields']['value'] ?? [] );
			foreach ( $keys as $i => $key ) {
				if ( $key === '' ) {
					continue;
				}
				$custom_fields[ $key ] = $values[ $i ] ?? '';
			}
		}

		// With email sending switched off site-wide the builder renders no
		// Email Notifications panel, so the request carries no notifications at
		// all - keep what the form already has instead of wiping it.
		$notifications = isset( $post['notifications'] ) && is_array( $post['notifications'] ) ? $post['notifications'] : [];
		if ( ! $notifications && $form_id && ! Settings::emails_enabled() ) {
			$stored        = Form::get( $form_id );
			$notifications = $stored ? (array) ( $stored->notifications ?? [] ) : [];
		}

		// Checkboxes post only what is ticked, so clearing every role looks
		// exactly like a request that never rendered them. The paired marker
		// tells the two apart - without it, unticking the last role would
		// silently restore the previous list instead of emptying it.
		$access_roles = isset( $post['access_roles'] ) ? (array) $post['access_roles'] : [];
		if ( empty( $post['access_roles_submitted'] ) && $form_id ) {
			$stored       = Form::get( $form_id );
			$access_roles = $stored ? Form::access_roles( $stored ) : [];
		}

		// The opt-out switch is only rendered on a site that has a default
		// webhook URL to opt out of, so a request that does not carry it is not
		// a request to start delivering there again - keep the form's own
		// choice, for the day the default comes back.
		$disable_default_webhook = ! empty( $post['disable_default_webhook'] );
		if ( ! $disable_default_webhook && $form_id && '' === Settings::get_default_webhook_url() ) {
			$stored                  = Form::get( $form_id );
			$disable_default_webhook = $stored ? ! Form::uses_default_webhook( $stored ) : false;
		}

		$data = [
			'title'             => $post['title'] ?? '',
			'description'       => $post['description'] ?? '',
			'slug'              => $post['slug'] ?? '',
			'fields'            => $fields,
			'success_message'   => $post['success_message'] ?? '',
			'submit_label'      => $post['submit_label'] ?? '',
			'webhook_url'       => $post['webhook_url'] ?? '',
			'disable_default_webhook' => $disable_default_webhook,
			'save_submissions'  => ! empty( $post['save_submissions'] ),
			'use_theme_style'   => ! empty( $post['use_theme_style'] ),
			'style_settings'    => isset( $post['style_settings'] ) ? self::sanitize_style_settings( (array) $post['style_settings'] ) : [],
			'custom_fields'     => $custom_fields,
			'tags'              => isset( $post['tags'] ) ? (array) $post['tags'] : [],
			'show_event_card'   => ! empty( $post['show_event_card'] ),
			'max_submissions'   => $post['max_submissions'] ?? '',
			'show_places_left'  => $post['show_places_left'] ?? '',
			'registration_opens'  => $post['registration_opens'] ?? '',
			'registration_closes' => $post['registration_closes'] ?? '',
			// The builder always posts this, paired with a hidden "0". A request
			// that carries it not at all is not asking to close the form.
			'accepting_responses' => ! isset( $post['accepting_responses'] ) || ! empty( $post['accepting_responses'] ),
			'access'            => $post['access'] ?? 'public',
			'access_roles'      => $access_roles,
			'access_message'    => $post['access_message'] ?? '',
			'closed_message'    => $post['closed_message'] ?? '',
			'notifications'     => $notifications,
			'quiz'              => isset( $post['quiz'] ) ? (array) $post['quiz'] : [],
			// Absent means "follow the site", which is what a request from
			// anywhere but this builder screen is asking for.
			'security'          => isset( $post['security'] ) ? (array) $post['security'] : [],
			'light_mode'        => ! empty( $post['light_mode'] ) ? 1 : 0,
			'status'            => $post['status'] ?? 'publish',
			'event_date'        => $post['event_date'] ?? '',
			'event_time'        => $post['event_time'] ?? '',
			'event_location'    => $post['event_location'] ?? '',
			'event_end_date'    => $post['event_end_date'] ?? '',
			'event_end_time'    => $post['event_end_time'] ?? '',
			'event_url'         => $post['event_url'] ?? '',
			'event_organizer'   => $post['event_organizer'] ?? '',
			'payment_price'     => $post['payment_price'] ?? '',
		];

		return $data;
	}

	/**
	 * Whether to point this user at the Design tab from the button the Design
	 * popover used to hang off.
	 *
	 * Only on a form that already exists. Somebody building their first form
	 * has no old location to be told about, and a pointer to a tab they can
	 * see would be one more thing to read past on the busiest screen in the
	 * plugin. Once dismissed it is gone for that user for good.
	 *
	 * @param bool $has_saved_form Whether the builder is editing a saved form.
	 */
	private static function show_design_moved_hint( bool $has_saved_form ): bool {
		if ( ! $has_saved_form ) {
			return false;
		}

		return ! get_user_meta( get_current_user_id(), self::DESIGN_HINT_META, true );
	}

	/**
	 * Remembers that this user has met the Design tab.
	 *
	 * Over AJAX rather than a link, because the pointer is shown on the
	 * builder: a round trip through admin-post.php would throw away whatever
	 * the person had typed into the form behind it.
	 */
	public static function dismiss_design_hint(): void {
		if ( ! Capabilities::can_manage() ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'localform' ) ], 403 );
		}

		check_ajax_referer( 'localform_dismiss_design_hint', 'nonce' );

		update_user_meta( get_current_user_id(), self::DESIGN_HINT_META, 1 );

		wp_send_json_success();
	}

	/**
	 * Render the form the builder currently holds, exactly as a visitor gets it.
	 *
	 * The builder posts its whole state here and gets back a standalone HTML
	 * document for the preview iframe. Unsaved: nothing is written, and a form
	 * that has never been saved previews as happily as one that has.
	 *
	 * Rendering goes through Frontend::render_form(), the same call every real
	 * render makes, so the preview inherits every field type, every add-on's
	 * `localform_form_html` filter and every future change to the renderer
	 * without this screen learning anything about them. The iframe is what
	 * makes that possible: wp-admin's own form styling would repaint the
	 * inputs, and the preview's inputs would otherwise be posted along with the
	 * builder's on the next save.
	 */
	public static function preview_form(): void {
		if ( ! Capabilities::can_manage() ) {
			wp_send_json_error( [ 'message' => __( 'Unauthorized.', 'localform' ) ], 403 );
		}

		check_ajax_referer( 'localform_preview_form', 'nonce' );

		$post = Security::sanitize_request( wp_unslash( $_POST ), '', Form::RICH_TEXT_KEYS ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() above.

		$form_id = isset( $post['form_id'] ) ? (int) $post['form_id'] : 0;

		/**
		 * Filters the form data the builder's preview is about to render.
		 *
		 * The preview's counterpart to `localform_form_data`, and deliberately
		 * not that filter: this form is not being saved, so a callback that
		 * refuses a save - a naming rule, a required question - would be
		 * refusing to *show* somebody the form they are still building. An
		 * add-on that shapes the form rather than policing the save should hook
		 * both, so the preview shows what a save would have produced.
		 *
		 * @since 2.7.0
		 *
		 * @param array $data    Form data about to be rendered, never stored.
		 * @param array $post    Sanitized POST payload of the builder request.
		 * @param int   $form_id Form being edited, or 0 when creating a new one.
		 */
		$data = (array) apply_filters( 'localform_preview_form_data', self::form_data_from_request( $post, $form_id ), $post, $form_id );

		$form = Form::from_data( $data, $form_id );

		wp_send_json_success(
			[
				'html'    => self::preview_document( $form ),
				'notices' => self::preview_notices( $form ),
			]
		);
	}

	/**
	 * What the preview cannot show, said in the admin's own chrome rather than
	 * faked inside the frame.
	 *
	 * Three things the frame is honestly wrong about, and each is a question
	 * somebody opens the preview to answer. A closed form renders its closed
	 * message to a visitor and its questions here - so the message it is
	 * hiding behind is worth quoting. A draft has no published page at all. And
	 * a form set to follow the theme is drawn here without the theme, because
	 * the theme is not loaded in wp-admin.
	 *
	 * @return string[] Lines to show above the frame, in the order they matter.
	 */
	private static function preview_notices( object $form ): array {
		$notices = [];

		$accepting = Form::is_accepting( $form );
		if ( empty( $accepting['open'] ) ) {
			$notices[] = sprintf(
				/* translators: %s: the message visitors see instead of the form. */
				__( 'This form is not taking answers right now. Visitors see "%s" instead of the questions below.', 'localform' ),
				wp_strip_all_tags( Form::closed_message( $form, $accepting['reason'] ?? null ) )
			);
		}

		if ( 'draft' === ( $form->status ?? 'publish' ) ) {
			$notices[] = __( 'This form is a draft, so its page is not published yet.', 'localform' );
		}

		if ( ! empty( $form->use_theme_style ) ) {
			$notices[] = __( 'This form uses your theme\'s styling. The preview cannot load your theme, so the real page will not look exactly like this.', 'localform' );
		}

		return $notices;
	}

	/**
	 * The standalone document the preview iframe is handed.
	 *
	 * Built the way the fullscreen page template builds the real one - same
	 * body classes, same enqueued styles and scripts - so multi-step
	 * navigation, conditional questions and every other behaviour the public
	 * script provides work in the preview too. Only submitting is taken away,
	 * by the guard below.
	 *
	 * The accepting-responses checks are lifted for the render: a preview that
	 * showed the closed message instead of the questions would be useless
	 * precisely when someone is building a form ahead of its opening date.
	 * preview_notices() says so in the admin's chrome instead.
	 */
	private static function preview_document( object $form ): string {
		$force_open = static function () {
			return [ 'open' => true, 'reason' => null ];
		};

		add_filter( 'localform_is_accepting', $force_open, PHP_INT_MAX );
		$body = Frontend::render_form( $form );
		remove_filter( 'localform_is_accepting', $force_open, PHP_INT_MAX );

		$body_class = 'localform-page localform-preview-page';
		if ( empty( $form->use_theme_style ) ) {
			$body_class .= ' localform-fullscreen';
		}

		ob_start();
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
		<?php
		// Whatever render_form() enqueued on its way through - the public
		// stylesheet, the form's own colour variables, its webfont - and only
		// that. Naming the handles is what keeps the `wp_print_styles` action
		// from firing: this frame wants the form's assets, not everything core
		// and every other plugin would put in a page's head.
		wp_print_styles( wp_styles()->queue );
		?>
<style>
html, body { margin: 0; padding: 0; }
/*
 * Something for the form's font to inherit from.
 *
 * "System default" is not a webfont: it resolves to `inherit`, and on a real
 * page that lands on the body font the theme sets. No theme is loaded in
 * wp-admin, so without a stack here the frame inherits nothing and the browser
 * falls back to its default serif - every form that has not picked a font
 * previewing in Times. A form that did pick one is unaffected: the wrapper's
 * own class selector outranks this.
 */
body {
	font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
}
</style>
<script>
/*
 * Nothing leaves the preview. The listener is on the document in the capture
 * phase, so it runs before the public script's own submit handler on the form
 * and stops it with stopImmediatePropagation() - the alternative, leaving the
 * script out, would have cost the preview its step navigation as well.
 */
(function () {
	document.addEventListener('submit', function (event) {
		event.preventDefault();
		event.stopImmediatePropagation();

		var form = event.target.closest && event.target.closest('.localform-form');
		var messages = form && form.querySelector('.localform-messages');
		if (!messages) {
			return;
		}

		messages.className = 'localform-messages localform-error';
		messages.textContent = <?php echo wp_json_encode( __( 'This is a preview - nothing is sent and nothing is saved.', 'localform' ) ); ?>;
		messages.focus();
	}, true);
}());
</script>
</head>
<body class="<?php echo esc_attr( $body_class ); ?>">
<main class="localform-main">
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_form() escapes each piece of its own output. ?>
</main>
		<?php
		// The public script and its localized data, by handle for the same
		// reason as the styles above.
		wp_print_scripts( wp_scripts()->queue );
		?>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	private static function sanitize_style_settings( array $settings ): array {
		// The two switches post nothing when they are off, so absence here
		// means "unticked" - not the "no choice recorded" that Form's
		// sanitizer leaves to the renderers. Answer both explicitly, then let
		// the storage-side sanitizer own the rest of the vocabulary so the
		// builder and every other writer agree on what a style setting may be.
		$settings['show_logo']   = ! empty( $settings['show_logo'] );
		$settings['show_footer'] = ! empty( $settings['show_footer'] );

		return Form::sanitize_style_settings( $settings );
	}

	/**
	 * Flip one form's accepting-responses switch from the Forms list.
	 */
	public static function toggle_accepting(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;

		check_admin_referer( 'localform_toggle_accepting_' . $form_id );

		$accepting = isset( $_GET['accepting'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['accepting'] ) );

		Form::set_accepting( $form_id, $accepting );

		wp_safe_redirect( admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * Send a test email and come back to the Email settings with the result.
	 */
	public static function send_test_email(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_send_test_email' );

		$to = isset( $_POST['test_email'] ) ? sanitize_email( wp_unslash( $_POST['test_email'] ) ) : '';
		if ( ! $to || ! is_email( $to ) ) {
			$to = (string) wp_get_current_user()->user_email;
		}

		$sent = Email::send_test( $to );

		wp_safe_redirect(
			add_query_arg(
				[
					'page'                 => 'localform-settings',
					'section'              => 'email',
					'localform_test_email' => $sent ? 'sent' : 'failed',
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Record that this user has seen the email failures logged so far.
	 */
	public static function dismiss_email_failure(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_dismiss_email_failure' );

		Email_Log::dismiss_failures( get_current_user_id() );

		$referer = wp_get_referer();

		wp_safe_redirect( $referer ?: admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * Empty the blocked-attempts log.
	 */
	public static function clear_spam_log(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_clear_spam_log' );

		Spam_Log::clear();

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=localform-settings&section=security&sub=log' ) );
		exit;
	}

	/**
	 * Tell the site when its notification emails are not going out.
	 *
	 * The webhook log has always been able to answer this; email could not,
	 * and an admin whose host silently drops mail had no way to tell that
	 * apart from nobody registering. Shown only on LocalForm's own screens -
	 * never site-wide, never on a screen belonging to WordPress or to another
	 * plugin - and only until this user says they have seen it. A failure
	 * logged after that is news again and says so.
	 */
	public static function render_email_failure_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'localform' ) ) {
			return;
		}

		$failure = Email_Log::unseen_failure( get_current_user_id() );
		if ( ! $failure ) {
			return;
		}

		$log_url = admin_url( 'admin.php?page=localform-settings&section=email&sub=log&status=failed' );
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php esc_html_e( 'LocalForm could not send an email.', 'localform' ); ?></strong>
				<?php
				printf(
					/* translators: 1: recipient address, 2: date and time of the failure */
					esc_html__( 'The last attempt, to %1$s on %2$s, was refused by this site\'s mailer. Registrants are not receiving their confirmations.', 'localform' ),
					'<code>' . esc_html( $failure->recipient ) . '</code>',
					esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $failure->created_at ) )
				);
				?>
			</p>
			<?php if ( ! empty( $failure->error ) ) : ?>
				<p><code><?php echo esc_html( $failure->error ); ?></code></p>
			<?php endif; ?>
			<p>
				<a href="<?php echo esc_url( $log_url ); ?>" class="button button-secondary"><?php esc_html_e( 'See the email log', 'localform' ); ?></a>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=localform_dismiss_email_failure' ), 'localform_dismiss_email_failure' ) ); ?>" class="button button-link"><?php esc_html_e( 'Dismiss', 'localform' ); ?></a>
			</p>
		</div>
		<?php
	}

	public static function copy_form(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;

		check_admin_referer( 'localform_copy_form_' . $form_id );

		try {
			$new_id = Form::duplicate( $form_id );
		} catch ( \Exception $e ) {
			wp_die( esc_html( $e->getMessage() ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=localform-edit&form_id=' . $new_id . '&saved=1' ) );
		exit;
	}

	public static function delete_form(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;

		check_admin_referer( 'localform_delete_form_' . $form_id );

		Form::delete( $form_id );

		wp_safe_redirect( admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	public static function delete_submission(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$submission_id = isset( $_GET['submission_id'] ) ? (int) $_GET['submission_id'] : 0;
		$form_id       = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;

		check_admin_referer( 'localform_delete_submission_' . $submission_id );

		Submission::delete( $submission_id );

		wp_safe_redirect( admin_url( 'admin.php?page=localform-submissions&form_id=' . $form_id . '&view=individual' ) );
		exit;
	}

	/**
	 * Streams a form's responses in the format the admin chose, honouring the
	 * filters the Responses screen was showing when they hit Export.
	 */
	public static function export_submissions(): void {
		if ( ! current_user_can( Capabilities::VIEW_RESPONSES ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$form_id = isset( $_GET['form_id'] ) ? (int) $_GET['form_id'] : 0;

		check_admin_referer( 'localform_export_submissions_' . $form_id );

		$form = Form::get( $form_id );
		if ( ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'localform' ) );
		}

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : 'xlsx';
		if ( ! Export::is_valid_format( $format, $form ) ) {
			$format = 'xlsx';
		}

		// Noted here rather than in `Export::download()`, which also runs for
		// the scheduled exports Pro sends: those are the job being done for
		// you, and counting them would have the notice offering somebody
		// something they already bought.
		Promotion::record_export();

		// An export can outlast the default limits on a form with a long
		// history; nothing below this point produces further output.
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.system_calls_set_time_limit, PluginCheck.CodeAnalysis.DiscouragedFunctions.set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged -- disabled on some hosts, hence the @, and a slow export is better than one that dies half-written.
			@set_time_limit( 0 );
		}

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		nocache_headers();

		Export::download( $form, $format, self::submission_filters_from_request() );
	}

	/**
	 * Streams a full JSON backup of forms, submissions and settings.
	 */
	public static function export_backup(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_export_backup' );

		Backup::download();
	}

	/**
	 * Restores an uploaded JSON backup.
	 */
	public static function import_backup(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_import_backup', 'localform_import_backup_nonce' );

		$redirect = admin_url( 'admin.php?page=localform-settings&section=data' );

		try {
			$json   = self::read_uploaded_backup();
			$result = Backup::import(
				Backup::decode( $json ),
				[
					// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
					'mode'        => isset( $_POST['import_mode'] ) && 'replace' === $_POST['import_mode'] ? 'replace' : 'skip',
					'submissions' => ! empty( $_POST['import_submissions'] ),
					'settings'    => ! empty( $_POST['import_settings'] ),
					// phpcs:enable WordPress.Security.NonceVerification.Missing
				]
			);
		} catch ( \Exception $e ) {
			wp_safe_redirect( add_query_arg( 'localform_import_error', rawurlencode( $e->getMessage() ), $redirect ) );
			exit;
		}

		$args = [ 'localform_imported' => 1 ];
		foreach ( $result as $key => $count ) {
			$args[ 'localform_' . $key ] = absint( $count );
		}

		wp_safe_redirect( add_query_arg( $args, $redirect ) );
		exit;
	}

	/**
	 * Reads the uploaded backup file into memory.
	 *
	 * The file is read straight from PHP's temporary upload path and never
	 * lands in the uploads directory, so a backup - which contains every
	 * submission ever made - is never left behind under a guessable URL.
	 *
	 * @return string Raw file contents.
	 * @throws \Exception If nothing usable was uploaded.
	 */
	private static function read_uploaded_backup(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller.
		$file = isset( $_FILES['backup_file'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_FILES['backup_file'] ) ) : [];

		if ( empty( $file['tmp_name'] ) || ! isset( $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			throw new \Exception( esc_html__( 'No backup file was uploaded, or it exceeded the server upload limit.', 'localform' ) );
		}

		// sanitize_text_field() above ran over the path too; use the untouched
		// value for the upload check so a path with unusual characters still
		// matches what PHP recorded.
		$tmp_name = $_FILES['backup_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing -- the index is proven set by the empty() guard above; validated by is_uploaded_file() below, never used as output.

		if ( ! is_uploaded_file( $tmp_name ) ) {
			throw new \Exception( esc_html__( 'The uploaded file could not be read.', 'localform' ) );
		}

		// Read directly rather than through WP_Filesystem: the path is PHP's own
		// upload temp file, which the FTP and SSH transports cannot reach, so on
		// a host not using the direct transport WP_Filesystem would fail here
		// even though the file is plainly readable by this process.
		$contents = file_get_contents( $tmp_name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $contents || '' === $contents ) {
			throw new \Exception( esc_html__( 'The uploaded file is empty or could not be read.', 'localform' ) );
		}

		return $contents;
	}
}

/**
 * Helper: label for a field type in the admin builder.
 *
 * @param string $type Field type.
 * @return string Label.
 */
function localform_admin_field_label( string $type ): string {
	$labels = [
		'text'        => __( 'Text', 'localform' ),
		'email'       => __( 'Email', 'localform' ),
		'phone'       => __( 'Phone', 'localform' ),
		'dropdown'    => __( 'Dropdown', 'localform' ),
		'radio'       => __( 'Single Choice', 'localform' ),
		'number'      => __( 'Number', 'localform' ),
		'checkbox'    => __( 'Checkbox', 'localform' ),
		'consent'     => __( 'Consent', 'localform' ),
		'date'        => __( 'Date', 'localform' ),
		'date_range'  => __( 'Date Range', 'localform' ),
		'rating'      => __( 'Rating', 'localform' ),
		'likert'      => __( 'Likert Scale', 'localform' ),
		'grid'        => __( 'Choice Grid', 'localform' ),
		'checkbox_grid' => __( 'Checkbox Grid', 'localform' ),
		'ranking'     => __( 'Ranking', 'localform' ),
		'allocation'  => __( 'Points Allocation', 'localform' ),
		'slider'      => __( 'Slider', 'localform' ),
		'textarea'    => __( 'Textarea', 'localform' ),
		'text_block'  => __( 'Text Block', 'localform' ),
		'image_block' => __( 'Image Block', 'localform' ),
		'section'     => __( 'Section', 'localform' ),
	];

	/**
	 * Filters the field type labels shown in the admin form builder.
	 *
	 * An add-on registering extra types via `localform_field_types` adds their
	 * labels here (keyed by type slug). Feeds both the PHP-rendered palette
	 * and the JS builder via wp_localize_script.
	 *
	 * @since 0.6.0
	 *
	 * @param array<string,string> $labels Labels keyed by field type slug.
	 */
	$labels = apply_filters( 'localform_field_type_labels', $labels );

	return $labels[ $type ] ?? ucfirst( $type );
}
