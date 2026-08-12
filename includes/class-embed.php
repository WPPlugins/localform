<?php
namespace LocalForm;

/**
 * Embeds a form outside its auto-generated page: the [localform] shortcode
 * and the localform/form block. Both render the same markup as the form's
 * own page and enqueue the public assets on demand.
 */
class Embed {

	public static function init(): void {
		add_shortcode( 'localform', [ self::class, 'shortcode' ] );
		add_action( 'init', [ self::class, 'register_block' ] );
		add_action( 'enqueue_block_editor_assets', [ self::class, 'localize_block_editor' ] );
	}

	/**
	 * [localform id="123"] or [localform slug="my-event"].
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'   => 0,
				'slug' => '',
			],
			$atts,
			'localform'
		);

		$form = null;
		if ( (int) $atts['id'] ) {
			$form = Form::get( (int) $atts['id'] );
		} elseif ( '' !== $atts['slug'] ) {
			$form = Form::get_by_slug( sanitize_title( $atts['slug'] ) );
		}

		return self::render( $form );
	}

	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		wp_register_script(
			'localform-block',
			LOCALFORM_PLUGIN_URL . 'assets/admin/block.js',
			[ 'wp-blocks', 'wp-element', 'wp-components', 'wp-i18n' ],
			LOCALFORM_VERSION,
			true
		);

		register_block_type(
			'localform/form',
			[
				'api_version'     => '2',
				'editor_script'   => 'localform-block',
				'render_callback' => [ self::class, 'render_block' ],
				'attributes'      => [
					'formId' => [
						'type'    => 'number',
						'default' => 0,
					],
				],
			]
		);
	}

	public static function localize_block_editor(): void {
		wp_localize_script(
			'localform-block',
			'localform_block',
			[
				'forms' => array_map(
					fn( $form ) => [
						'id'    => (int) $form->id,
						'title' => $form->title,
					],
					Form::all( [ 'limit' => 500 ] )
				),
			]
		);
	}

	public static function render_block( array $attributes ): string {
		$form_id = (int) ( $attributes['formId'] ?? 0 );
		return self::render( $form_id ? Form::get( $form_id ) : null );
	}

	private static function render( ?object $form ): string {
		if ( ! $form ) {
			return '';
		}

		// Draft forms stay hidden from visitors but render for admins so
		// they can preview the embed before publishing.
		if ( 'publish' !== $form->status ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return '';
			}

			return '<p class="localform-draft-notice">'
				. esc_html__( 'This form is a draft - only administrators can see this preview.', 'localform' )
				. '</p>'
				. self::render_form( $form );
		}

		return self::render_form( $form );
	}

	private static function render_form( object $form ): string {
		Frontend::enqueue_form_assets( $form );
		return Frontend::render_form( $form );
	}
}
