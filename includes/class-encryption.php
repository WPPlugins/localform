<?php
/**
 * Optional encryption at rest for stored responses.
 *
 * @package LocalForm
 */

namespace LocalForm;

/**
 * Encrypts the answers column so a copy of the database is not a copy of
 * everyone's answers.
 *
 * The threat this addresses is not somebody attacking the site: it is every
 * way a database ends up somewhere it was never meant to be - a backup on a
 * laptop, a staging clone nobody locked down, a support engineer with
 * phpMyAdmin open, another plugin on the same install running raw queries.
 * None of those are stopped by WordPress' own permission checks, because none
 * of them go through WordPress.
 *
 * Three deliberate choices shape everything below:
 *
 * - **The key never lives in the database.** It comes from a constant in
 *   `wp-config.php`, so a stolen dump has the ciphertext and nothing to open
 *   it with. That is the whole point; putting the key in `wp_options` would be
 *   an elaborate way of encrypting nothing.
 * - **Reading is unconditional, writing is a setting.** Anything carrying the
 *   envelope prefix is decrypted whether or not encryption is currently
 *   switched on, so turning the setting off does not strand the rows written
 *   while it was on.
 * - **Nothing is migrated behind anyone's back.** Switching this on encrypts
 *   new responses; the ones already stored are converted by an explicit
 *   WP-CLI run. Rewriting a whole table inside an admin request is how a site
 *   loses its responses on a PHP timeout.
 *
 * @since 2.8.0
 */
class Encryption {

	/**
	 * Name of the `wp-config.php` constant holding the key material.
	 *
	 * Any string will do - it is stretched to a real key by derive_key()
	 * rather than used directly - but it should be long, random, and stored
	 * nowhere near a database backup.
	 */
	public const KEY_CONSTANT = 'LOCALFORM_ENCRYPTION_KEY';

	/** Envelope prefix for values sealed with libsodium's secretbox. */
	private const PREFIX_SODIUM = 'lfe1:';

	/** Envelope prefix for values sealed with OpenSSL AES-256-GCM. */
	private const PREFIX_OPENSSL = 'lfe2:';

	/** Option recording that something failed to decrypt, for the admin notice. */
	public const FAILURE_OPTION = 'localform_encryption_failed';

	/**
	 * Option recording that the responses table holds at least one encrypted
	 * row.
	 *
	 * Searching is what needs to know. `data LIKE` cannot match ciphertext, so
	 * a table containing any has to be searched the slow way - and that is
	 * true long after the setting is switched off, for as long as one
	 * encrypted row remains. Set when a row is first sealed and cleared only
	 * when the CLI has converted every one of them back.
	 */
	public const CIPHERTEXT_OPTION = 'localform_encryption_rows';

	/**
	 * Derived key for this request, cached so a page listing 50 responses
	 * derives it once rather than fifty times.
	 */
	private static ?string $key = null;

	public static function init(): void {
		add_filter( 'localform_default_settings', [ self::class, 'default_settings' ] );
		add_action( 'admin_notices', [ self::class, 'render_failure_notice' ] );
	}

	/**
	 * Say so, loudly, when something could not be encrypted or decrypted.
	 *
	 * The decrypt case is the one that matters. It has essentially one cause -
	 * the key in wp-config.php is not the key these responses were written
	 * with - and its symptom is a responses screen full of blank rows. Without
	 * a notice, that reads as "the plugin lost my data", and the usual next
	 * step is to start deleting things.
	 */
	public static function render_failure_notice(): void {
		$failure = self::failure();

		if ( '' === $failure || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}

		$message = 'decrypt' === $failure
			? __( 'Some stored responses could not be decrypted. This almost always means the LOCALFORM_ENCRYPTION_KEY in your wp-config.php is not the key they were saved with. The responses are still in the database and are not damaged - restore the original key and they will read normally again.', 'localform' )
			: __( 'A response could not be encrypted and was stored unencrypted so it would not be lost. Check that LOCALFORM_ENCRYPTION_KEY is set correctly in your wp-config.php.', 'localform' );

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'LocalForm encryption problem.', 'localform' ),
			esc_html( $message )
		);
	}

	/**
	 * @param array $settings Existing defaults.
	 * @return array Updated defaults.
	 */
	public static function default_settings( array $settings ): array {
		return array_merge( $settings, [ 'encrypt_submissions' => 0 ] );
	}

	// -------------------------------------------------------------------------
	// Availability
	// -------------------------------------------------------------------------

	/**
	 * Whether this site *could* encrypt: a key is configured and there is a
	 * cipher to use it with.
	 */
	public static function is_available(): bool {
		return '' !== self::key_material() && '' !== self::cipher();
	}

	/**
	 * Whether new responses are being encrypted right now.
	 */
	public static function is_enabled(): bool {
		return self::is_available() && ! empty( Settings::get_settings()['encrypt_submissions'] );
	}

	/**
	 * Which cipher this server can offer, strongest first, or '' for neither.
	 *
	 * libsodium is preferred because its one sealed-box call has no options to
	 * get wrong; OpenSSL's AES-256-GCM is the fallback for a PHP built without
	 * sodium, and is authenticated in the same way.
	 */
	public static function cipher(): string {
		if ( function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
			return 'sodium';
		}

		if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', array_map( 'strtolower', (array) openssl_get_cipher_methods() ), true ) ) {
			return 'openssl';
		}

		return '';
	}

	/**
	 * The raw constant value, or '' when it is missing or obviously a
	 * placeholder.
	 *
	 * The length floor is not cryptographic - derive_key() would happily
	 * stretch four characters - it is there to catch somebody pasting
	 * `define( 'LOCALFORM_ENCRYPTION_KEY', 'changeme' );` and believing they
	 * are done.
	 */
	private static function key_material(): string {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return '';
		}

		$value = constant( self::KEY_CONSTANT );

		if ( ! is_string( $value ) || strlen( trim( $value ) ) < 32 ) {
			return '';
		}

		return trim( $value );
	}

	/**
	 * Whether a key is configured but too short to be accepted, which is worth
	 * telling somebody about - it is the difference between "not set up yet"
	 * and "set up wrong, and silently doing nothing".
	 */
	public static function key_is_too_short(): bool {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return false;
		}

		$value = constant( self::KEY_CONSTANT );

		return is_string( $value ) && '' !== trim( $value ) && strlen( trim( $value ) ) < 32;
	}

	/**
	 * A 32-byte key derived from the constant.
	 *
	 * Derived rather than used as-is so the constant can be any shape somebody
	 * finds convenient to paste - base64, hex, a passphrase - without the
	 * cipher caring. The site's own salt is mixed in as the HMAC key, which
	 * costs nothing and means the same pasted string on two sites does not
	 * produce the same encryption key.
	 */
	private static function derive_key(): string {
		if ( null !== self::$key ) {
			return self::$key;
		}

		$material = self::key_material();

		self::$key = '' === $material
			? ''
			: hash_hmac( 'sha256', $material, wp_salt( 'localform_encryption' ), true );

		return self::$key;
	}

	/**
	 * Forget the derived key. Tests flip the constant between cases.
	 */
	public static function flush(): void {
		self::$key = null;
	}

	// -------------------------------------------------------------------------
	// The column funnel
	// -------------------------------------------------------------------------

	/**
	 * Turn an answers array into the string that goes in the `data` column.
	 *
	 * @param array $data Answers.
	 */
	public static function encode( array $data ): string {
		$json = (string) wp_json_encode( $data );

		if ( ! self::is_enabled() ) {
			return $json;
		}

		$sealed = self::encrypt( $json );

		// A cipher that failed is not a reason to drop somebody's response on
		// the floor - storing it readable is worse than encrypted but far
		// better than losing it, and the admin notice says so out loud.
		if ( null === $sealed ) {
			update_option( self::FAILURE_OPTION, 'encrypt', false );
			return $json;
		}

		if ( ! get_option( self::CIPHERTEXT_OPTION ) ) {
			update_option( self::CIPHERTEXT_OPTION, 1, true );
		}

		return $sealed;
	}

	/**
	 * Whether the responses table can contain encrypted answers.
	 *
	 * Autoloaded, and read on every response search - so it is one array
	 * lookup rather than a query. The false answer is the common one and the
	 * one worth keeping cheap: a site that has never encrypted anything should
	 * pay nothing for the feature existing.
	 */
	public static function table_has_ciphertext(): bool {
		return (bool) get_option( self::CIPHERTEXT_OPTION, false );
	}

	/**
	 * Record that no encrypted rows remain. Only the CLI conversion knows
	 * this, and only after it has walked the whole table.
	 */
	public static function forget_ciphertext(): void {
		delete_option( self::CIPHERTEXT_OPTION );
	}

	/**
	 * Turn a `data` column value back into an answers array.
	 *
	 * Handles all three things that can be in the column: an envelope from
	 * either cipher, and plain JSON from before encryption was switched on.
	 *
	 * @param mixed $raw Stored column value.
	 * @return array Answers, or an empty array when unreadable.
	 */
	public static function decode( $raw ): array {
		$raw = (string) $raw;

		if ( self::is_envelope( $raw ) ) {
			$json = self::decrypt( $raw );

			if ( null === $json ) {
				// Almost always one thing: the key in wp-config.php is not the
				// key these rows were written with. Silence here would look
				// like the responses had simply vanished.
				update_option( self::FAILURE_OPTION, 'decrypt', false );
				return [];
			}

			$raw = $json;
		}

		$decoded = json_decode( $raw, true );

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Whether a stored value is one of ours rather than plain JSON.
	 *
	 * @param string $value Stored column value.
	 */
	public static function is_envelope( string $value ): bool {
		return str_starts_with( $value, self::PREFIX_SODIUM ) || str_starts_with( $value, self::PREFIX_OPENSSL );
	}

	// -------------------------------------------------------------------------
	// The ciphers
	// -------------------------------------------------------------------------

	/**
	 * @param string $plaintext Value to seal.
	 * @return string|null Envelope, or null when it could not be produced.
	 */
	public static function encrypt( string $plaintext ): ?string {
		$key = self::derive_key();

		if ( '' === $key ) {
			return null;
		}

		try {
			if ( 'sodium' === self::cipher() ) {
				$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

				return self::PREFIX_SODIUM . base64_encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, $key ) );
			}

			$iv  = random_bytes( 12 );
			$tag = '';

			$ciphertext = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );

			if ( false === $ciphertext ) {
				return null;
			}

			return self::PREFIX_OPENSSL . base64_encode( $iv . $tag . $ciphertext );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * @param string $envelope Sealed value.
	 * @return string|null Plaintext, or null when it could not be opened.
	 */
	public static function decrypt( string $envelope ): ?string {
		$key = self::derive_key();

		if ( '' === $key ) {
			return null;
		}

		try {
			if ( str_starts_with( $envelope, self::PREFIX_SODIUM ) ) {
				if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
					return null;
				}

				$binary = base64_decode( substr( $envelope, strlen( self::PREFIX_SODIUM ) ), true );
				$nonce_length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;

				if ( false === $binary || strlen( $binary ) <= $nonce_length ) {
					return null;
				}

				$plaintext = sodium_crypto_secretbox_open(
					substr( $binary, $nonce_length ),
					substr( $binary, 0, $nonce_length ),
					$key
				);

				return false === $plaintext ? null : $plaintext;
			}

			$binary = base64_decode( substr( $envelope, strlen( self::PREFIX_OPENSSL ) ), true );

			// 12-byte IV plus a 16-byte GCM tag before any ciphertext at all.
			if ( false === $binary || strlen( $binary ) <= 28 ) {
				return null;
			}

			$plaintext = openssl_decrypt(
				substr( $binary, 28 ),
				'aes-256-gcm',
				$key,
				OPENSSL_RAW_DATA,
				substr( $binary, 0, 12 ),
				substr( $binary, 12, 16 )
			);

			return false === $plaintext ? null : $plaintext;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	// -------------------------------------------------------------------------
	// Reporting
	// -------------------------------------------------------------------------

	/**
	 * Whether anything has failed to encrypt or decrypt since the last time
	 * somebody was told about it.
	 *
	 * @return string '' when all is well, otherwise 'encrypt' or 'decrypt'.
	 */
	public static function failure(): string {
		return (string) get_option( self::FAILURE_OPTION, '' );
	}

	public static function clear_failure(): void {
		delete_option( self::FAILURE_OPTION );
	}
}
