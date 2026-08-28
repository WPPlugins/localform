<?php
namespace LocalForm;

/**
 * Registration and rendering for LocalForm's own blocks.
 *
 * Each block is described by a block.json under `assets/admin/blocks/`, so the
 * inserter metadata (title, description, keywords, supports, preview) lives in
 * one declarative file per block instead of being spread between PHP and JS.
 * The editor scripts are registered here rather than through block.json's
 * `file:` syntax: the plugin ships no build step, so there is no generated
 * asset manifest to declare their dependencies.
 *
 * Every block renders server-side. An editor sees the real markup through
 * ServerSideRender, which is also why a saved post holds only the block
 * comment - a form that changes never leaves a stale copy behind in post
 * content.
 */
class Blocks {

	/**
	 * The blocks this plugin registers, as directory name => render callback.
	 */
	private const BLOCKS = [
		'form'    => 'render_form',
		'qr-code' => 'render_qr_code',
	];

	public static function init(): void {
		add_action( 'init', [ self::class, 'register' ] );
		add_filter( 'block_categories_all', [ self::class, 'register_category' ] );
		add_action( 'enqueue_block_editor_assets', [ self::class, 'localize' ] );
	}

	/**
	 * A category of LocalForm's own, so the blocks sit together in the
	 * inserter instead of being scattered through Widgets.
	 *
	 * @param array<int, array<string, mixed>> $categories
	 * @return array<int, array<string, mixed>>
	 */
	public static function register_category( array $categories ): array {
		foreach ( $categories as $category ) {
			if ( 'localform' === ( $category['slug'] ?? '' ) ) {
				return $categories;
			}
		}

		$categories[] = [
			'slug'  => 'localform',
			'title' => __( 'LocalForm', 'localform' ),
			'icon'  => null,
		];

		return $categories;
	}

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		self::register_scripts();

		wp_register_style(
			'localform-block-qr-code',
			LOCALFORM_PLUGIN_URL . 'assets/public/blocks-qr-code.css',
			[],
			LOCALFORM_VERSION
		);

		foreach ( self::BLOCKS as $directory => $callback ) {
			register_block_type(
				LOCALFORM_PLUGIN_DIR . 'assets/admin/blocks/' . $directory,
				[ 'render_callback' => [ self::class, $callback ] ]
			);
		}
	}

	/**
	 * The editor scripts, each depending on the shared one that carries the
	 * forms list.
	 */
	private static function register_scripts(): void {
		wp_register_script(
			'localform-blocks-shared',
			LOCALFORM_PLUGIN_URL . 'assets/admin/blocks/shared.js',
			[ 'wp-i18n' ],
			LOCALFORM_VERSION,
			true
		);

		$editor_deps = [
			'localform-blocks-shared',
			'wp-blocks',
			'wp-element',
			'wp-block-editor',
			'wp-components',
			'wp-i18n',
			'wp-server-side-render',
		];

		foreach ( array_keys( self::BLOCKS ) as $directory ) {
			wp_register_script(
				'localform-block-' . $directory,
				LOCALFORM_PLUGIN_URL . 'assets/admin/blocks/' . $directory . '/index.js',
				$editor_deps,
				LOCALFORM_VERSION,
				true
			);
		}

		// Without this the editor strings stay untranslated however well they
		// are wrapped in __(); block.json's own strings are handled by
		// register_block_type_from_metadata().
		foreach ( array_merge( [ 'localform-blocks-shared' ], self::script_handles() ) as $handle ) {
			wp_set_script_translations( $handle, 'localform', LOCALFORM_PLUGIN_DIR . 'languages' );
		}
	}

	/**
	 * @return string[]
	 */
	private static function script_handles(): array {
		return array_map(
			static function ( $directory ) {
				return 'localform-block-' . $directory;
			},
			array_keys( self::BLOCKS )
		);
	}

	/**
	 * The forms an editor can pick from. Attached to the shared handle, on the
	 * editor-only hook, so listing them never costs a frontend request a query.
	 */
	public static function localize(): void {
		wp_localize_script(
			'localform-blocks-shared',
			'localform_block',
			[
				'forms' => array_map(
					static function ( $form ) {
						return [
							'id'    => (int) $form->id,
							'title' => $form->title,
						];
					},
					Form::all( [ 'limit' => 500 ] )
				),
			]
		);
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public static function render_form( array $attributes ): string {
		$markup = Embed::render_by_id( (int) ( $attributes['formId'] ?? 0 ) );

		if ( '' === $markup ) {
			return '';
		}

		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes(), $markup );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public static function render_qr_code( array $attributes ): string {
		$form = Form::get( (int) ( $attributes['formId'] ?? 0 ) );

		// Same visibility rule as an embedded form: a draft is previewable by
		// an administrator and invisible to everyone else.
		if ( ! $form || ( 'publish' !== $form->status && ! current_user_can( Capabilities::MANAGE ) ) ) {
			return '';
		}

		$url = Page::form_url( $form );
		if ( '' === $url ) {
			return '';
		}

		/* translators: %s: form title. */
		$label = sprintf( __( 'QR code linking to the form "%s"', 'localform' ), $form->title );
		$svg   = QR_Code::svg( $url, $label );

		// A permalink long enough to overflow the encoder gets no code rather
		// than a broken one; see QR_Code.
		if ( '' === $svg ) {
			return '';
		}

		$size    = (int) ( $attributes['size'] ?? 180 );
		$size    = max( 96, min( 480, $size ) );
		$caption = '';

		if ( ! empty( $attributes['showTitle'] ) ) {
			$caption = '<figcaption class="localform-qr-code-title">' . esc_html( $form->title ) . '</figcaption>';
		}

		$wrapper = get_block_wrapper_attributes( [ 'style' => 'max-width:' . $size . 'px;' ] );

		return sprintf( '<figure %s>%s%s</figure>', $wrapper, $svg, $caption );
	}
}
