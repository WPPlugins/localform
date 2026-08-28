<?php
namespace LocalForm;

class Page {

	private static ?object $cached_form = null;
	private static bool $form_resolved = false;

	public static function init(): void {
		// Priority 999: page builders (e.g. Elementor Pro's Theme Builder)
		// hook template_include around priority 11 and unconditionally
		// override it with their own header/footer templates, discarding
		// whatever ran before them. Running after them lets LocalForm's
		// fullscreen form template win instead of being silently dropped.
		add_filter( 'template_include', [ self::class, 'template_include' ], 999 );
		add_filter( 'body_class', [ self::class, 'body_class' ] );
	}

	public static function register_rewrite_rules(): void {
		add_rewrite_endpoint( 'localform', EP_ROOT );
	}

	public static function create_or_update( int $form_id, string $slug ): int {
		$form = Form::get( $form_id );
		if ( ! $form ) {
			return 0;
		}

		$leaf_slug = sanitize_title( $slug );
		if ( '' === $leaf_slug ) {
			return 0;
		}

		$page_data = [
			'post_title'   => sanitize_text_field( $form->title ),
			'post_name'    => $leaf_slug,
			'post_status'  => $form->status === 'publish' ? 'publish' : 'draft',
			'post_type'    => 'page',
			'post_content' => '',
			'post_author'  => get_current_user_id() ?: 1,
		];

		$existing_page = $form->page_id ? get_post( $form->page_id ) : null;

		if ( $existing_page ) {
			// Preserve the page's current parent so re-saving an already
			// published form never silently relocates its live URL.
			$page_data['ID']          = $existing_page->ID;
			$page_data['post_parent'] = $existing_page->post_parent;
		} else {
			// New forms are grouped under a default parent (e.g. /forms/)
			// so they don't collide with unrelated top-level site pages.
			$page_data['post_parent'] = self::get_or_create_forms_parent();
		}

		$page_id = wp_insert_post( $page_data, true );

		if ( is_wp_error( $page_id ) ) {
			return 0;
		}

		update_post_meta( $page_id, '_localform_form_id', $form_id );
		Form::update_page_id( $form_id, $page_id );

		return $page_id;
	}

	/**
	 * The page slug new forms are nested under by default (e.g. "forms" for
	 * /forms/my-form/), so form pages don't collide with unrelated top-level
	 * site pages. Return '' via the filter to create forms at the site root.
	 */
	public static function forms_base_slug(): string {
		return sanitize_title( (string) apply_filters( 'localform_forms_base_slug', 'forms' ) );
	}

	private static function get_or_create_forms_parent(): int {
		$base = self::forms_base_slug();
		if ( '' === $base ) {
			return 0;
		}

		$existing = get_page_by_path( $base, OBJECT, 'page' );
		if ( $existing ) {
			return $existing->ID;
		}

		$parent_id = wp_insert_post(
			[
				'post_title'   => ucwords( str_replace( '-', ' ', $base ) ),
				'post_name'    => $base,
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_content' => '',
				'post_author'  => get_current_user_id() ?: 1,
			],
			true
		);

		return is_wp_error( $parent_id ) ? 0 : (int) $parent_id;
	}

	/**
	 * The public URL of a form's own page, or '' when it has none yet.
	 */
	public static function form_url( object $form ): string {
		if ( empty( $form->page_id ) ) {
			return '';
		}

		$url = get_permalink( (int) $form->page_id );

		return is_string( $url ) ? $url : '';
	}

	public static function get_form_by_query(): ?object {
		if ( self::$form_resolved ) {
			return self::$cached_form;
		}

		// Other plugins (e.g. Elementor's admin-bar module) probe filters
		// like `show_admin_bar` as early as the `init` action, before the
		// main query has run - is_page()/get_queried_object_id() aren't
		// reliable yet. Don't cache a premature null, or the real answer
		// later in the same request (template_include, the_content) would
		// be permanently masked.
		if ( ! did_action( 'wp' ) ) {
			return null;
		}

		if ( ! is_singular( 'page' ) && ! is_page() ) {
			self::$form_resolved = true;
			return null;
		}

		$page_id = get_queried_object_id();
		if ( ! $page_id ) {
			self::$form_resolved = true;
			return null;
		}

		$form_id = (int) get_post_meta( $page_id, '_localform_form_id', true );
		if ( ! $form_id ) {
			self::$form_resolved = true;
			return null;
		}

		self::$cached_form = Form::get( $form_id );
		self::$form_resolved = true;
		return self::$cached_form;
	}

	public static function template_include( string $template ): string {
		$form = self::get_form_by_query();
		if ( ! $form ) {
			return $template;
		}

		if ( ! empty( $form->use_theme_style ) ) {
			return $template;
		}

		$custom_template = LOCALFORM_PLUGIN_DIR . 'templates/form-page-template.php';
		if ( file_exists( $custom_template ) ) {
			return $custom_template;
		}

		return $template;
	}

	public static function body_class( array $classes ): array {
		$form = self::get_form_by_query();
		if ( $form ) {
			$classes[] = 'localform-page';
			if ( empty( $form->use_theme_style ) ) {
				$classes[] = 'localform-fullscreen';
			}
		}
		return $classes;
	}
}
