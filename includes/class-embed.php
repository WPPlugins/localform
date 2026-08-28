<?php
namespace LocalForm;

/**
 * Embeds a form outside its auto-generated page: the [localform] shortcode
 * and, through LocalForm\Blocks, the localform/form block. Both render the
 * same markup as the form's own page and enqueue the public assets on demand.
 */
class Embed {

	public static function init(): void {
		add_shortcode( 'localform', [ self::class, 'shortcode' ] );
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

	/**
	 * Render the form with this id, or '' when there is nothing to show.
	 *
	 * The block render callbacks come through here so an embedded form is
	 * never rendered by a second, drifting code path.
	 */
	public static function render_by_id( int $form_id ): string {
		return self::render( $form_id ? Form::get( $form_id ) : null );
	}

	private static function render( ?object $form ): string {
		if ( ! $form ) {
			return '';
		}

		// Draft forms stay hidden from visitors but render for anyone who
		// could have built them, so the embed can be previewed before publishing.
		if ( 'publish' !== $form->status ) {
			if ( ! current_user_can( Capabilities::MANAGE ) ) {
				return '';
			}

			return '<p class="localform-draft-notice">'
				. esc_html__( 'This form is a draft - only people who can manage forms see this preview.', 'localform' )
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
