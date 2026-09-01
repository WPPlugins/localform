<?php
/**
 * WordPress privacy tools integration.
 *
 * Puts stored responses inside Tools -> Export Personal Data and Tools ->
 * Erase Personal Data, so a subject access or erasure request is answered
 * from the screen a site owner is already expected to use, rather than by
 * hunting through every form by hand.
 *
 * @package LocalForm
 */

namespace LocalForm;

class Privacy {

	/**
	 * Submissions examined per exporter/eraser pass. WordPress calls the
	 * callbacks repeatedly until they report they are done, so this only
	 * bounds one request's work, not the size of the answer.
	 */
	private const PER_PAGE = 20;

	public static function init(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'register_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'register_eraser' ] );
		add_action( 'admin_init', [ self::class, 'add_privacy_policy_content' ] );
	}

	/**
	 * @param array $exporters Registered exporters, keyed by slug.
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['localform'] = [
			'exporter_friendly_name' => __( 'LocalForm responses', 'localform' ),
			'callback'               => [ self::class, 'export' ],
		];

		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers, keyed by slug.
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['localform'] = [
			'eraser_friendly_name' => __( 'LocalForm responses', 'localform' ),
			'callback'             => [ self::class, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * Collects every stored answer belonging to an email address.
	 *
	 * @param string $email Address the data request names.
	 * @param int    $page  1-based page WordPress is asking for.
	 * @return array{data:array,done:bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$page   = max( 1, $page );
		$offset = ( $page - 1 ) * self::PER_PAGE;

		$user_id    = self::user_id_for( $email );
		$candidates = Submission::search_all_forms( $email, self::PER_PAGE, $offset, $user_id );

		$data  = [];
		$forms = [];

		foreach ( $candidates as $submission ) {
			$form_id = (int) $submission->form_id;
			$form    = $forms[ $form_id ] ?? ( $forms[ $form_id ] = Form::get( $form_id ) );

			if ( ! $form || ! self::submission_belongs_to( $submission, $form, $email, $user_id ) ) {
				continue;
			}

			$items = [
				[
					'name'  => __( 'Form', 'localform' ),
					'value' => $form->title,
				],
				[
					'name'  => __( 'Submitted', 'localform' ),
					'value' => mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $submission->created_at ),
				],
			];

			foreach ( Export::data_fields( $form ) as $field ) {
				$value = $submission->data[ $field['name'] ] ?? '';

				if ( '' === $value || [] === $value ) {
					continue;
				}

				$items[] = [
					'name'  => $field['label'],
					'value' => Export::format_field_value( $value, $field, $submission ),
				];
			}

			$data[] = [
				'group_id'    => 'localform-submissions',
				'group_label' => __( 'Form responses', 'localform' ),
				'item_id'     => 'localform-submission-' . (int) $submission->id,
				'data'        => $items,
			];
		}

		return [
			'data' => $data,
			// Measured against what was read, not what matched: a page of
			// near-misses still has to be walked past to reach the next one.
			'done' => count( $candidates ) < self::PER_PAGE,
		];
	}

	/**
	 * Deletes every stored response belonging to an email address.
	 *
	 * Always reads from the start rather than paging: each pass removes the
	 * rows it just found, so an advancing offset would step over the rows
	 * that moved up to take their place.
	 *
	 * @param string $email Address the erasure request names.
	 * @param int    $page  1-based page WordPress is asking for. Unused.
	 * @return array{items_removed:bool,items_retained:bool,messages:array,done:bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		$user_id    = self::user_id_for( $email );
		$candidates = Submission::search_all_forms( $email, self::PER_PAGE, 0, $user_id );

		$removed = false;
		$forms   = [];

		foreach ( $candidates as $submission ) {
			$form_id = (int) $submission->form_id;
			$form    = $forms[ $form_id ] ?? ( $forms[ $form_id ] = Form::get( $form_id ) );

			if ( ! $form || ! self::submission_belongs_to( $submission, $form, $email, $user_id ) ) {
				continue;
			}

			if ( Submission::delete( (int) $submission->id ) ) {
				$removed = true;
			}
		}

		return [
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => [],
			// A full page may hold more matches behind it; anything shorter
			// means the LIKE has nothing left to offer.
			'done'           => count( $candidates ) < self::PER_PAGE,
		];
	}

	/**
	 * The account a data request's address belongs to, or 0 for an address
	 * with no account behind it - which is most of them, since a form is
	 * usually answered by people who have never registered on the site.
	 *
	 * @param string $email Address the request names.
	 */
	private static function user_id_for( string $email ): int {
		$email = trim( $email );

		if ( '' === $email || ! is_email( $email ) ) {
			return 0;
		}

		$user = get_user_by( 'email', $email );

		return $user ? (int) $user->ID : 0;
	}

	/**
	 * Whether a submission is really this person's.
	 *
	 * The lookup that found it is a substring match against the stored JSON,
	 * which also hits a response that merely mentions the address - someone
	 * naming a colleague in a free-text answer. Only a field whose entire
	 * value is the address counts, so a third party writing it down does not
	 * get someone else's submission exported, or erased.
	 *
	 * A response left while signed in is the exception: it belongs to that
	 * account whatever the answers say, which is the only way to reach a
	 * response to a form behind a login gate that never asked for an address.
	 *
	 * @param object $submission The submission record (data already decoded).
	 * @param object $form       Its form.
	 * @param string $email      Address the request names.
	 * @param int    $user_id    The account that address belongs to, or 0 when
	 *                           it belongs to no account on this site.
	 */
	private static function submission_belongs_to( object $submission, object $form, string $email, int $user_id = 0 ): bool {
		$email = strtolower( trim( $email ) );

		if ( '' === $email ) {
			return false;
		}

		if ( $user_id > 0 && (int) ( $submission->user_id ?? 0 ) === $user_id ) {
			return true;
		}

		foreach ( Export::data_fields( $form ) as $field ) {
			$value = $submission->data[ $field['name'] ] ?? '';

			foreach ( is_array( $value ) ? $value : [ $value ] as $single ) {
				if ( is_scalar( $single ) && strtolower( trim( (string) $single ) ) === $email ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Adds a starting point to the privacy policy draft, so what the plugin
	 * stores is declared rather than left for the site owner to reconstruct.
	 */
	public static function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content =
			'<p class="privacy-policy-tutorial">' .
			esc_html__( 'Suggested text for sites collecting form responses with LocalForm. Edit it to match the forms you actually run.', 'localform' ) .
			'</p><p>' .
			esc_html__( 'When you submit a form on this site, the answers you give are stored in this site\'s own database. Depending on the form, this may include your name, email address, phone number, and anything else the form asks for.', 'localform' ) .
			'</p><p>' .
			esc_html__( 'If you are signed in to an account on this site when you submit a form, the response also records which account left it, so it can be shown alongside your answers.', 'localform' ) .
			'</p><p>' .
			esc_html__( 'Stored responses are visible to site administrators. You can request a copy of the responses linked to your email address, or ask for them to be deleted, using the contact details in this policy.', 'localform' ) .
			'</p>';

		$content .= self::third_party_disclosures();

		wp_add_privacy_policy_content( 'LocalForm', $content );
	}

	/**
	 * The paragraph naming everywhere a response can travel to, built from
	 * what this site actually has switched on.
	 *
	 * This used to be one flat sentence - "they are not sent to a third-party
	 * form service" - printed on every install regardless. That is true of a
	 * site running nothing but the free plugin with no webhook, and it is
	 * plainly false of one delivering every response to Mailchimp and taking
	 * payment through Stripe. Handing that site's owner a suggested privacy
	 * policy which under-declares their own processors is worse than handing
	 * them nothing: it reads like a checked box.
	 *
	 * So each disclosure appears only when the thing it describes is on, and
	 * the reassuring sentence appears only when it is still true.
	 */
	private static function third_party_disclosures(): string {
		$settings = Settings::get_settings();
		$notes    = [];

		if ( ! empty( $settings['captcha_provider'] ) ) {
			$providers = Captcha::providers();
			$label     = (string) ( $providers[ $settings['captcha_provider'] ]['label'] ?? $settings['captcha_provider'] );

			$notes[] = sprintf(
				/* translators: %s: the name of the spam-challenge provider, e.g. Cloudflare Turnstile. */
				esc_html__( 'Forms on this site are protected by %s, a spam-prevention service. Your browser contacts that service directly when a form loads, which tells it your IP address and some technical details about your browser.', 'localform' ),
				esc_html( $label )
			);
		}

		if ( ! empty( $settings['default_webhook_url'] ) || self::any_form_has_webhook() ) {
			$notes[] = esc_html__( 'Responses to some forms are forwarded automatically to another system used by this site. Where that system is run by someone else, your answers are shared with them.', 'localform' );
		}

		/**
		 * Filters the third-party disclosures in the suggested privacy policy.
		 *
		 * Each entry is one escaped sentence, rendered as its own paragraph.
		 * The place for an add-on to declare somewhere responses travel that
		 * the free plugin cannot know about - a mailing list service, a
		 * payment provider, a file store.
		 *
		 * @since 2.8.0
		 *
		 * @param string[] $notes Disclosure sentences, already escaped.
		 */
		$notes = (array) apply_filters( 'localform_privacy_disclosures', $notes );

		if ( empty( $notes ) ) {
			return '<p>' . esc_html__( 'Your answers are not sent to a third-party form service.', 'localform' ) . '</p>';
		}

		return '<p>' . implode( '</p><p>', array_map( 'strval', $notes ) ) . '</p>';
	}

	/**
	 * Whether any form delivers its responses to a webhook of its own.
	 *
	 * Asked of the forms rather than only of the site-wide setting because a
	 * single form carrying its own URL is enough to make the disclosure
	 * necessary. One EXISTS query rather than a walk over Form::all(): this
	 * runs on admin_init, so it is on the path of every admin page load.
	 */
	private static function any_form_has_webhook(): bool {
		global $wpdb;
		$table = Form::table();

		return (bool) $wpdb->get_var( "SELECT 1 FROM {$table} WHERE webhook_url IS NOT NULL AND webhook_url != '' LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name only, no user input in the query.
	}
}
