<?php
namespace LocalForm;

/**
 * Site-wide switches for the features the form builder offers.
 *
 * A site that only ever collects sign-ups has no use for the Quiz card, the
 * spam override or the custom fields, and every card it does not need is one
 * more thing the person building the form has to read past. An administrator
 * ticks the features their colleagues actually need under Settings > General >
 * Form Builder, and the rest leave the builder for everyone on the site.
 *
 * Three rules hold this together:
 *
 * - **Display only.** Switching a feature off hides its card; it never clears
 *   what a form already stores. The inputs stay in the DOM and keep posting,
 *   exactly as light mode's do, so a form that was set up while a feature was
 *   on keeps working - and keeps its settings - after it is switched off. This
 *   is also what makes the switch safe to flip back and forth.
 * - **Everything on by default.** A site that never opens the setting sees the
 *   builder it has always seen, and a feature added in a later version (or by
 *   an add-on) appears without anyone re-saving the settings page.
 * - **Site-wide, not per form.** This is the plugin-level question of which
 *   features exist here at all. Whether one form hides its delivery details is
 *   light mode's separate, per-form question - see `Form::is_light_mode()`.
 *   A card is shown when its feature is enabled *and* light mode is not
 *   hiding it.
 */
class Builder_Features {

	/**
	 * Every feature that can be switched off, in the order the builder shows
	 * them.
	 *
	 * `default` is what a site gets before anyone touches the setting, and what
	 * a feature falls back to when the stored map has never heard of it.
	 *
	 * @return array<string, array{label: string, description: string, default: bool}>
	 */
	public static function registry(): array {
		$features = [
			'tags'          => [
				'label'       => __( 'Tags', 'localform' ),
				'description' => __( 'Label forms so they can be grouped and filtered on the Forms list.', 'localform' ),
				'default'     => true,
			],
			'event'         => [
				'label'       => __( 'Event details', 'localform' ),
				'description' => __( 'Date, time, location, organizer and price, shown on the form page.', 'localform' ),
				'default'     => true,
			],
			'access'        => [
				'label'       => __( 'Access', 'localform' ),
				'description' => __( 'Restrict who may fill in a form, by sign-in state or role.', 'localform' ),
				'default'     => true,
			],
			'limits'        => [
				'label'       => __( 'Registration limits', 'localform' ),
				'description' => __( 'Close a form, cap the number of registrations, or open and close it on a schedule.', 'localform' ),
				'default'     => true,
			],
			'spam'          => [
				'label'       => __( 'Spam protection', 'localform' ),
				'description' => __( 'Let a single form override the site-wide spam settings. The site-wide protection keeps running either way.', 'localform' ),
				'default'     => true,
			],
			'quiz'          => [
				'label'       => __( 'Quiz', 'localform' ),
				'description' => __( 'Mark answers against a key, with points and a pass mark.', 'localform' ),
				'default'     => true,
			],
			'notifications' => [
				'label'       => __( 'Email notifications', 'localform' ),
				'description' => __( 'Per-form control over the admin notification and the confirmation sent to whoever registered.', 'localform' ),
				'default'     => true,
			],
			'custom_fields' => [
				'label'       => __( 'Custom fields', 'localform' ),
				'description' => __( 'Key-value pairs sent to the webhook but never shown on the form.', 'localform' ),
				'default'     => true,
			],
		];

		/**
		 * Filters the features an administrator can switch off in the builder.
		 *
		 * An add-on registers its own card here to get a switch of its own, and
		 * then marks that card with
		 * `LocalForm\Builder_Features::print_card_attributes()` so the switch
		 * reaches it. Every entry needs a `label`, a `description` and a
		 * `default`; default to `true` unless the feature is genuinely niche,
		 * so that installing an add-on never silently hides something.
		 *
		 * Removing a core entry here leaves that card permanently visible
		 * rather than permanently hidden: a feature nobody can find a switch
		 * for is treated as one that was never switchable.
		 *
		 * @since 1.6.0
		 *
		 * @param array<string, array{label: string, description: string, default: bool}> $features Features keyed by slug.
		 */
		return apply_filters( 'localform_builder_features', $features );
	}

	/**
	 * Whether a feature is on for this site.
	 *
	 * An unknown slug is on: a card whose feature was filtered out of the
	 * registry has no switch, and hiding something an administrator cannot
	 * bring back would be the worse failure.
	 */
	public static function is_enabled( string $slug ): bool {
		$registry = self::registry();

		if ( ! isset( $registry[ $slug ] ) ) {
			return true;
		}

		$settings = Settings::get_settings();
		$stored   = isset( $settings['builder_features'] ) && is_array( $settings['builder_features'] )
			? $settings['builder_features']
			: [];

		// Only a slug the administrator has actually saved overrides the
		// registered default, which is what lets a feature added later show up
		// on its own.
		if ( array_key_exists( $slug, $stored ) ) {
			return ! empty( $stored[ $slug ] );
		}

		return ! empty( $registry[ $slug ]['default'] );
	}

	/**
	 * The slugs of every feature currently on, in registry order.
	 *
	 * @return string[]
	 */
	public static function enabled(): array {
		return array_values( array_filter( array_keys( self::registry() ), [ self::class, 'is_enabled' ] ) );
	}

	/**
	 * Prints the `class` and `data-localform-feature` attributes for a builder
	 * card.
	 *
	 * Prints rather than returns so that the escaping happens here, next to the
	 * values, and a call site stays one readable tag:
	 *
	 *     <div <?php Builder_Features::print_card_attributes( 'quiz' ); ?> id="...">
	 *
	 * A card that is switched on and off as a whole names the checkbox that
	 * does it in `$master`. The builder then hoists that switch into the card's
	 * header and folds the body away while it is off, so a feature this form
	 * does not use costs one row instead of a screenful - see
	 * `buildSettingsCards()` in assets/admin/admin.js. Leave it empty for a
	 * card every form needs (General, Event Details): there is nothing to
	 * collapse a card for when it cannot be turned off.
	 *
	 * @param string $slug          Feature slug from the registry.
	 * @param string $extra_classes Further classes for the element, space separated.
	 * @param string $master        Element ID of the card's master checkbox, if it has one.
	 */
	public static function print_card_attributes( string $slug, string $extra_classes = '', string $master = '' ): void {
		self::print_attributes( $slug, 'localform-settings-card ' . $extra_classes, $master );
	}

	/**
	 * The same attributes for something smaller than a card - a single `<p>`
	 * inside one, such as the Tags row in General.
	 *
	 * @param string $slug          Feature slug from the registry.
	 * @param string $extra_classes Further classes for the element, space separated.
	 */
	public static function print_row_attributes( string $slug, string $extra_classes = '' ): void {
		self::print_attributes( $slug, $extra_classes );
	}

	/**
	 * The shared body of the two above: the given classes, plus the off marker
	 * when the feature is switched off, plus the slug the switch looks for.
	 *
	 * @param string $slug    Feature slug from the registry.
	 * @param string $classes Classes for the element, space separated.
	 * @param string $master  Element ID of the card's master checkbox, if it has one.
	 */
	private static function print_attributes( string $slug, string $classes, string $master = '' ): void {
		$list = array_filter( preg_split( '/\s+/', trim( $classes ) ) ?: [] );

		if ( ! self::is_enabled( $slug ) ) {
			$list[] = 'localform-feature-off';
		}

		printf(
			'class="%s" data-localform-feature="%s"',
			esc_attr( implode( ' ', $list ) ),
			esc_attr( $slug )
		);

		if ( '' !== $master ) {
			printf( ' data-localform-master="%s"', esc_attr( $master ) );
		}
	}

	/**
	 * Reduces a submitted checkbox list to a slug => 0|1 map.
	 *
	 * Every registered slug is written, so an unticked box is stored as the
	 * choice it is rather than read back as "never configured". Anything not in
	 * the registry is dropped.
	 *
	 * @param mixed $input Raw `builder_features` input.
	 * @return array<string, int>
	 */
	public static function sanitize( $input ): array {
		$input  = is_array( $input ) ? $input : [];
		$stored = [];

		foreach ( array_keys( self::registry() ) as $slug ) {
			$stored[ $slug ] = ! empty( $input[ $slug ] ) ? 1 : 0;
		}

		return $stored;
	}
}
