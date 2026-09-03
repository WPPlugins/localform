<?php
namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The shape of a form: its corners, its shadow, how wide it gets and whether
 * it sits on a card at all.
 *
 * Each of these is a short list of named choices rather than a free value, for
 * the same reason the color settings are hex-only: what a form stores here
 * reaches a stylesheet rule, and it arrives from the builder, a restored
 * backup, the `localform/save-form` ability and any add-on calling save().
 * A slug from a list this file owns cannot carry a second declaration in with
 * it; a length typed by hand could.
 *
 * The registries are also the vocabulary the presets in `Themes` speak, so a
 * choice added here becomes available to a preset without it knowing anything
 * new.
 */
class Styles {

	/**
	 * What a form is set to before anyone chooses.
	 *
	 * These are the values already written into `:root` in public.css, so a
	 * form sitting on all four of them needs no rule of its own - which is why
	 * Frontend::form_css() skips a property whose choice is the default. Keep
	 * the two in step.
	 */
	public const DEFAULTS = [
		'corner_style' => 'rounded',
		'shadow'       => 'soft',
		'width'        => 'normal',
		'layout'       => 'card',
	];

	/**
	 * Corner radius, as a pair: the card's own and the smaller one used by
	 * everything inside it.
	 *
	 * Two values rather than one because they do not scale together - a card
	 * at 16px reads as soft, a 40px-high input at 16px reads as a pill.
	 *
	 * @return array<string, array{label: string, card: string, control: string}>
	 */
	public static function corner_styles(): array {
		return [
			'square'  => [
				'label'   => __( 'Square', 'localform' ),
				'card'    => '0',
				'control' => '0',
			],
			'rounded' => [
				'label'   => __( 'Rounded', 'localform' ),
				'card'    => '8px',
				'control' => '4px',
			],
			'soft'    => [
				'label'   => __( 'Soft', 'localform' ),
				'card'    => '16px',
				'control' => '10px',
			],
		];
	}

	/**
	 * How far the form card lifts off the page.
	 *
	 * "None" is not only a taste: a form on a dark page casts a black shadow
	 * nobody can see, and turning it off is the honest answer there rather
	 * than a heavier one.
	 *
	 * @return array<string, array{label: string, value: string}>
	 */
	public static function shadows(): array {
		return [
			'none'   => [
				'label' => __( 'None', 'localform' ),
				'value' => 'none',
			],
			'soft'   => [
				'label' => __( 'Soft', 'localform' ),
				'value' => '0 2px 8px rgba(0, 0, 0, 0.08)',
			],
			'strong' => [
				'label' => __( 'Strong', 'localform' ),
				'value' => '0 6px 24px rgba(0, 0, 0, 0.16)',
			],
		];
	}

	/**
	 * How wide the form is allowed to get.
	 *
	 * @return array<string, array{label: string, value: string}>
	 */
	public static function widths(): array {
		return [
			'narrow' => [
				'label' => __( 'Narrow', 'localform' ),
				'value' => '520px',
			],
			'normal' => [
				'label' => __( 'Normal', 'localform' ),
				'value' => '640px',
			],
			'wide'   => [
				'label' => __( 'Wide', 'localform' ),
				'value' => '820px',
			],
		];
	}

	/**
	 * Whether the form brings its own card.
	 *
	 * Card is the form as its own object on the page. Plain drops the
	 * background, the shadow and the rounded corner, which is what an embedded
	 * form usually wants: the page it is on already has a card of its own, and
	 * two of them nested reads as a mistake.
	 *
	 * @return array<string, array{label: string, description: string}>
	 */
	public static function layouts(): array {
		return [
			'card'  => [
				'label'       => __( 'Card', 'localform' ),
				'description' => __( 'The form sits on its own panel.', 'localform' ),
			],
			'plain' => [
				'label'       => __( 'Plain', 'localform' ),
				'description' => __( 'No panel, for a form embedded in a page that has one.', 'localform' ),
			],
		];
	}

	/**
	 * Every setting this class owns, as slug => registry, in the order the
	 * Design tab shows them.
	 *
	 * @return array<string, array<string, array>>
	 */
	public static function registries(): array {
		return [
			'corner_style' => self::corner_styles(),
			'shadow'       => self::shadows(),
			'width'        => self::widths(),
			'layout'       => self::layouts(),
		];
	}

	/**
	 * The slugs one of these settings accepts.
	 *
	 * @param string $setting One of the keys in registries().
	 * @return string[] Empty for a setting this class does not own.
	 */
	public static function allowed( string $setting ): array {
		$registries = self::registries();

		return isset( $registries[ $setting ] ) ? array_keys( $registries[ $setting ] ) : [];
	}

	/**
	 * A form's choice for one of these settings.
	 *
	 * Three layers, outermost first: what the form chose, what the site set as
	 * its default under Settings > Appearance, and what the plugin ships with.
	 * A choice this version does not recognise counts as no choice - a form
	 * saved by a newer version, or by an add-on since removed, still renders.
	 *
	 * @param array  $style_settings A form's stored style settings.
	 * @param string $setting        One of the keys in registries().
	 */
	public static function value( array $style_settings, string $setting ): string {
		$choice = $style_settings[ $setting ] ?? '';

		if ( in_array( $choice, self::allowed( $setting ), true ) ) {
			return (string) $choice;
		}

		return self::site_default( $setting );
	}

	/**
	 * What a form gets for one of these settings when it has not chosen.
	 *
	 * Separate from value() because the two are asked different questions.
	 * Frontend::shape_properties() needs to know whether the *shipped* value
	 * applies - that is the one already written into `:root`, and the one it
	 * skips emitting - while the builder needs to show a new form the site's
	 * own default. See DEFAULTS for the shipped half.
	 *
	 * @param string $setting One of the keys in registries().
	 */
	public static function site_default( string $setting ): string {
		$shipped = (string) ( self::DEFAULTS[ $setting ] ?? '' );
		$site    = Settings::get_default_style()[ $setting ] ?? '';

		return in_array( $site, self::allowed( $setting ), true ) ? (string) $site : $shipped;
	}
}
