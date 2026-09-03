<?php
namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The arithmetic behind a form's palette.
 *
 * A form picks four colors - primary, background, card and text. The
 * stylesheet needs more than four: a border, two quieter shades of the text,
 * and a darker primary for a button under the cursor. Those used to be fixed
 * values in `:root`, tuned by hand for the default palette and wrong for every
 * other one - borders that vanish on a dark card, helper text that cannot be
 * read on it, and a button that hovers to purple whatever color it started as.
 *
 * So they are worked out from the four, here. Nothing in this class is stored:
 * it runs when a form's CSS is written, from values that have already been
 * through `sanitize_hex_color()`.
 */
class Colors {

	/**
	 * Blend two colors.
	 *
	 * @param string $color  Hex color to blend in.
	 * @param string $into   Hex color to blend it into.
	 * @param float  $amount How much of `$color` to use, 0-1.
	 * @return string Six-digit hex color, or `$color` if either is unreadable.
	 */
	public static function mix( string $color, string $into, float $amount ): string {
		$a = self::to_rgb( $color );
		$b = self::to_rgb( $into );

		if ( null === $a || null === $b ) {
			return $color;
		}

		$amount = max( 0.0, min( 1.0, $amount ) );

		return self::to_hex(
			[
				(int) round( $a[0] * $amount + $b[0] * ( 1 - $amount ) ),
				(int) round( $a[1] * $amount + $b[1] * ( 1 - $amount ) ),
				(int) round( $a[2] * $amount + $b[2] * ( 1 - $amount ) ),
			]
		);
	}

	/**
	 * The pressed-and-hovered version of a color.
	 *
	 * Darker, which is what a hover state is nearly always after - but a color
	 * that is already close to black has nowhere darker to go, and a button
	 * that appears not to react is worse than one that reacts the other way.
	 * Below the threshold it lightens instead.
	 *
	 * @param string $color  Hex color.
	 * @param float  $amount How far to move it, 0-1.
	 * @return string Six-digit hex color, or `$color` if it is unreadable.
	 */
	public static function shade( string $color, float $amount = 0.18 ): string {
		return self::mix( self::brightness( $color ) < 0.25 ? '#ffffff' : '#000000', $color, $amount );
	}

	/**
	 * How light a color looks, 0 (black) to 1 (white).
	 *
	 * Weighted for perception rather than averaged: at equal values green
	 * reads as much brighter than blue, and an average would call a saturated
	 * blue light enough to put black text on.
	 *
	 * @param string $color Hex color.
	 * @return float 0-1, and 0 for a color that cannot be read.
	 */
	public static function brightness( string $color ): float {
		$rgb = self::to_rgb( $color );

		if ( null === $rgb ) {
			return 0.0;
		}

		return ( $rgb[0] * 0.299 + $rgb[1] * 0.587 + $rgb[2] * 0.114 ) / 255;
	}

	/**
	 * A color as a CSS `rgba()` value.
	 *
	 * For the places that need the color *and* a transparency - a focus ring
	 * over whatever it lands on, a shadow. Written out rather than left to
	 * `color-mix()` so it works in every browser the plugin supports.
	 *
	 * @param string $color Hex color.
	 * @param float  $alpha Opacity, 0-1.
	 * @return string An `rgba(...)` value, or `$color` if it is unreadable.
	 */
	public static function rgba( string $color, float $alpha ): string {
		$rgb = self::to_rgb( $color );

		if ( null === $rgb ) {
			return $color;
		}

		return sprintf(
			'rgba(%d, %d, %d, %s)',
			$rgb[0],
			$rgb[1],
			$rgb[2],
			// Trimmed rather than printed to a fixed width, so 0.2 reaches the
			// stylesheet as "0.2" and not "0.200000".
			rtrim( rtrim( number_format( max( 0.0, min( 1.0, $alpha ) ), 3, '.', '' ), '0' ), '.' )
		);
	}

	/**
	 * One spelling of a color, so two of them can be compared.
	 *
	 * `sanitize_hex_color()` passes both `#FFF` and `#ffffff`, and a form may
	 * hold either - through the builder, a restored backup or the save-form
	 * ability. They are the same color and have to compare as one.
	 *
	 * @param string $color Hex color.
	 * @return string Lower-case six-digit hex, or `$color` if it is unreadable.
	 */
	public static function normalize( string $color ): string {
		$rgb = self::to_rgb( $color );

		return null === $rgb ? $color : self::to_hex( $rgb );
	}

	/**
	 * Split a hex color into its channels.
	 *
	 * Accepts both lengths `sanitize_hex_color()` lets through - #abc and
	 * #aabbcc - because a form's stored color may be either.
	 *
	 * @param string $color Hex color, with or without the leading #.
	 * @return array{0: int, 1: int, 2: int}|null Channels, or null if unreadable.
	 */
	private static function to_rgb( string $color ) {
		$hex = ltrim( trim( $color ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}

		return [
			(int) hexdec( substr( $hex, 0, 2 ) ),
			(int) hexdec( substr( $hex, 2, 2 ) ),
			(int) hexdec( substr( $hex, 4, 2 ) ),
		];
	}

	/**
	 * @param array{0: int, 1: int, 2: int} $rgb Channels.
	 */
	private static function to_hex( array $rgb ): string {
		return sprintf(
			'#%02x%02x%02x',
			max( 0, min( 255, $rgb[0] ) ),
			max( 0, min( 255, $rgb[1] ) ),
			max( 0, min( 255, $rgb[2] ) )
		);
	}
}
