<?php
namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ready-made looks the Design tab can start a form from.
 *
 * A preset is a **starting point, not a setting**. Picking one writes its
 * values into the controls that are already there and stores nothing of its
 * own - the same arrangement the "start from a template" row on the Forms list
 * uses for questions. That is deliberate:
 *
 * - There is no precedence to reason about. A form's colors are whatever its
 *   colors say, whether a preset put them there or a person did.
 * - Nothing new goes into the database, so no form needs migrating and no
 *   renderer needs to learn a second place to look.
 * - A preset can be changed, renamed or removed in a later version without
 *   silently repainting forms that were built with it.
 *
 * The cost is that a form does not remember which preset it came from. That is
 * the right trade: what a form looks like is a fact about its stored values,
 * and a remembered label that no longer describes them would be worse than no
 * label at all.
 *
 * Every palette here has been checked for contrast: body text on the card, and
 * white on the primary where a submit button puts it. Anything added should
 * clear 4.5:1 on both.
 */
class Themes {

	/**
	 * The presets, in the order the Design tab shows them.
	 *
	 * `values` are style settings exactly as a form stores them, so the slugs
	 * come from Fonts and Styles rather than being spelled out again here.
	 *
	 * @return array<string, array{label: string, description: string, values: array<string, string>}>
	 */
	public static function all(): array {
		return [
			'classic' => [
				'label'       => __( 'Classic', 'localform' ),
				'description' => __( 'The colors LocalForm ships with.', 'localform' ),
				'values'      => [
					'primary_color'    => '#6264a7',
					'background_color' => '#f3f2f1',
					'card_color'       => '#ffffff',
					'text_color'       => '#242424',
					'font_family'      => 'system',
					'corner_style'     => 'rounded',
					'shadow'           => 'soft',
				],
			],
			'minimal' => [
				'label'       => __( 'Minimal', 'localform' ),
				'description' => __( 'Square, flat and black on white.', 'localform' ),
				'values'      => [
					'primary_color'    => '#242424',
					'background_color' => '#ffffff',
					'card_color'       => '#ffffff',
					'text_color'       => '#242424',
					'font_family'      => 'system',
					'corner_style'     => 'square',
					'shadow'           => 'none',
				],
			],
			'bold'    => [
				'label'       => __( 'Bold', 'localform' ),
				'description' => __( 'Soft corners, a lifted card, a strong blue.', 'localform' ),
				'values'      => [
					'primary_color'    => '#1f6feb',
					'background_color' => '#f5f7fa',
					'card_color'       => '#ffffff',
					'text_color'       => '#1c2024',
					'font_family'      => 'montserrat',
					'corner_style'     => 'soft',
					'shadow'           => 'strong',
				],
			],
			'dark'    => [
				'label'       => __( 'Dark', 'localform' ),
				'description' => __( 'Light text on a dark card.', 'localform' ),
				'values'      => [
					'primary_color'    => '#5b5bd6',
					'background_color' => '#14141a',
					'card_color'       => '#1e1e24',
					'text_color'       => '#f2f2f2',
					'font_family'      => 'inter',
					// No shadow: a black shadow on a dark page is a blur
					// nobody can see, which is worse than none at all.
					'corner_style'     => 'soft',
					'shadow'           => 'none',
				],
			],
		];
	}

	/**
	 * One preset's style settings, put through the same sanitizer a save uses.
	 *
	 * So a typo in the table above cannot reach a stylesheet any more than a
	 * hand-typed value could, and a preset naming a font or a corner style
	 * that has since been removed simply loses that key.
	 *
	 * @param string $slug Preset slug.
	 * @return array<string, string> Empty for a slug that does not exist.
	 */
	public static function values( string $slug ): array {
		$all = self::all();

		return isset( $all[ $slug ] )
			? Form::sanitize_style_settings( $all[ $slug ]['values'] )
			: [];
	}
}
