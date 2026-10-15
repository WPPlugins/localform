<?php
namespace LocalForm;

class Submission_Handler {

	public static function init(): void {
		add_action( 'wp_ajax_localform_submit', [ self::class, 'handle_submit' ] );
		add_action( 'wp_ajax_nopriv_localform_submit', [ self::class, 'handle_submit' ] );
		add_action( 'wp_ajax_localform_submission_status', [ self::class, 'handle_status' ] );
		add_action( 'wp_ajax_nopriv_localform_submission_status', [ self::class, 'handle_status' ] );
		add_action( 'wp_ajax_localform_token', [ self::class, 'handle_token' ] );
		add_action( 'wp_ajax_nopriv_localform_token', [ self::class, 'handle_token' ] );
	}

	/**
	 * Hand a freshly signed submission token to a form's JavaScript.
	 *
	 * Called once when the form starts up, and again if a token lapses while
	 * the page sits open. Deliberately does no database work: the token is a
	 * stateless HMAC, so a heavily-visited form page adds no storage.
	 */
	public static function handle_token(): void {
		check_ajax_referer( 'localform_submit', 'nonce' );

		// Refused here as well as on submit: a token handed to a page on
		// somebody else's site is the first half of the same request.
		if ( ! Security::origin_is_allowed() ) {
			wp_send_json_error( [ 'message' => __( 'Form not found.', 'localform' ) ], 403 );
		}

		$form_id = isset( $_POST['form_id'] ) ? (int) $_POST['form_id'] : 0;
		if ( $form_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Form not found.', 'localform' ) ], 400 );
		}

		wp_send_json_success(
			[
				'token' => Security::issue_token( $form_id ),
				'field' => Security::TOKEN_FIELD,
			]
		);
	}

	public static function handle_submit(): void {
		check_ajax_referer( 'localform_submit', 'nonce' );

		$form_id = isset( $_POST['form_id'] ) ? (int) $_POST['form_id'] : 0;

		// The nonce above is a real per-person secret for somebody signed in
		// and the same string for every signed-out visitor, so on a public
		// form it is this that establishes the request came from a page here.
		// See Security::origin_is_allowed().
		//
		// Logged, but deliberately not counted as a spam signal. The one way
		// this misfires on a real visitor is a site answering on a hostname it
		// does not consider its own - www against a bare domain that never
		// redirects, say - and blocking that visitor afterwards would turn a
		// configuration problem into a person who cannot use the site at all.
		// The log entry is what makes it findable, under Settings > Security.
		if ( ! Security::origin_is_allowed() ) {
			Spam_Log::record( $form_id, 'origin', (string) get_http_origin() );
			wp_send_json_error( [ 'message' => __( 'Submission rejected.', 'localform' ) ], 403 );
		}

		$form    = Form::get( $form_id );

		if ( ! $form || $form->status !== 'publish' ) {
			wp_send_json_error( [ 'message' => __( 'Form not found.', 'localform' ) ], 404 );
		}

		$accepting = Form::is_accepting( $form );
		if ( empty( $accepting['open'] ) ) {
			wp_send_json_error( [ 'message' => Form::closed_message( $form, $accepting['reason'] ) ], 403 );
		}

		$save_submissions = (bool) ( $form->save_submissions ?? 1 );
		$webhook_url      = ! empty( $form->webhook_url ) ? $form->webhook_url : Settings::get_default_webhook_url();

		if ( ! $save_submissions && ! $webhook_url ) {
			wp_send_json_error( [ 'message' => __( 'This form is not configured to save submissions or send a webhook.', 'localform' ) ], 500 );
		}

		// An address on the site's own blocklist never gets as far as being
		// counted, throttled or parsed: somebody put it there by hand, and
		// that is the end of the conversation.
		if ( Spam_Filter::is_blocked_ip() ) {
			Spam_Log::record( $form_id, 'ip_blocked' );
			wp_send_json_error( [ 'message' => __( 'Submission rejected.', 'localform' ) ], 403 );
		}

		// Clients that have already tripped the spam checks repeatedly are
		// turned away before their input is looked at, so a bot cannot keep
		// retrying for free - the configurable rate limit below only counts
		// submissions that were accepted.
		if ( Security::is_blocked( $form_id ) ) {
			Spam_Log::record( $form_id, 'blocked' );
			wp_send_json_error( [ 'message' => __( 'Too many submissions. Please try again later.', 'localform' ) ], 429 );
		}

		if ( ! Security::verify_honeypot( $form_id ) ) {
			Security::record_spam_signal( $form_id );
			Spam_Log::record( $form_id, 'honeypot' );
			wp_send_json_error( [ 'message' => __( 'Submission rejected.', 'localform' ) ], 403 );
		}

		$token_error = Security::verify_token(
			$form_id,
			isset( $_POST[ Security::TOKEN_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ Security::TOKEN_FIELD ] ) ) : ''
		);

		if ( 'expired' === $token_error ) {
			// A page left open past the token lifetime is a real visitor, not a
			// bot: no spam signal, and a code the frontend uses to fetch a
			// fresh token and resubmit once without troubling anyone.
			wp_send_json_error(
				[
					'message' => __( 'Your session expired. Please try again.', 'localform' ),
					'code'    => 'token_expired',
				],
				403
			);
		}

		if ( '' !== $token_error ) {
			Security::record_spam_signal( $form_id );
			// 'too_fast' is worth telling apart in the log: it is the one
			// token failure a real person can produce, on a one-question form
			// they were already looking at.
			Spam_Log::record( $form_id, 'too_fast' === $token_error ? 'too_fast' : 'token', 'too_fast' === $token_error ? '' : $token_error );
			wp_send_json_error( [ 'message' => __( 'Submission rejected.', 'localform' ) ], 403 );
		}

		if ( Security::is_rate_limited( $form_id ) ) {
			Spam_Log::record( $form_id, 'rate_limited' );
			wp_send_json_error( [ 'message' => __( 'Too many submissions. Please try again later.', 'localform' ) ], 429 );
		}

		// Measured before anything walks the payload: sanitize_request() below
		// recurses over whatever arrived, so the cheap check has to decide
		// whether the expensive one runs at all.
		if ( isset( $_POST['localform'] ) && ! Security::request_within_limits( wp_unslash( $_POST['localform'] ) ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- measured only; nothing here is read as a value.
			Security::record_spam_signal( $form_id );
			Spam_Log::record( $form_id, 'too_large' );
			wp_send_json_error( [ 'message' => __( 'Your submission is too large to accept.', 'localform' ) ], 413 );
		}

		// Sanitized before it is validated, stored, or passed to the filter
		// below, so an add-on hooked there never sees untrusted input.
		// sanitize_textarea_field() keeps newlines, so textarea answers survive.
		$raw_data = isset( $_POST['localform'] ) && is_array( $_POST['localform'] )
			? (array) Security::sanitize_request( wp_unslash( $_POST['localform'] ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Security::sanitize_request() sanitizes every value in the array.
			: [];

		/**
		 * Filters the submitted field data before validation.
		 *
		 * validate()'s required/empty check only ever inspects this array -
		 * an add-on field type whose value doesn't travel through $_POST
		 * (e.g. an `<input type="file">`, which PHP puts in $_FILES instead)
		 * must mark its field non-empty here, or a submitted value will
		 * always look blank before `localform_validate_field` ever runs.
		 *
		 * @since 0.7.0
		 *
		 * @param array  $raw_data Submitted data, unslashed and sanitized to plain
		 *                        text, keyed by field name.
		 * @param object $form     The form record.
		 */
		$raw_data = (array) apply_filters( 'localform_raw_submission_data', $raw_data, $form );

		$validation = self::validate( $form, $raw_data );
		if ( ! empty( $validation['errors'] ) ) {
			wp_send_json_error(
				[
					'errors'  => $validation['errors'],
					'message' => __( 'Please correct the errors below.', 'localform' ),
				],
				422
			);
		}

		// What arrived, rather than where it came from: the checks above all
		// pass for a headless browser that opened the form for real.
		$spam = Spam_Filter::check( $validation['data'], $form_id );
		if ( $spam ) {
			Security::record_spam_signal( $form_id );
			Spam_Log::record( $form_id, $spam['reason'], $spam['detail'] );
			wp_send_json_error(
				[
					'message' => 'links' === $spam['reason']
						? __( 'Your submission could not be accepted. Please remove some of the links and try again.', 'localform' )
						: __( 'Your submission could not be accepted.', 'localform' ),
				],
				403
			);
		}

		// The challenge, when there is one, comes last of the checks: by here
		// the submission is otherwise complete and valid, so nobody is asked
		// to solve a puzzle only to be sent back to a field they mistyped.
		if ( Captcha::is_required( $form_id ) ) {
			$captcha_token = Captcha::token_from_request( $form_id );

			if ( '' === $captcha_token || ! Captcha::verify( $captcha_token, $form_id ) ) {
				if ( '' !== $captcha_token ) {
					// A challenge that was answered wrongly is a signal; being
					// asked for one in the first place is not.
					Security::record_spam_signal( $form_id );
					Spam_Log::record( $form_id, 'captcha' );
				}

				wp_send_json_error(
					[
						'message' => __( 'Please confirm you are human to continue.', 'localform' ),
						'code'    => 'captcha_required',
						'captcha' => Captcha::client_config( $form_id ),
					],
					403
				);
			}
		}

		if ( Security::is_duplicate( $form_id, $validation['data'] ) ) {
			Spam_Log::record( $form_id, 'duplicate' );
			wp_send_json_error( [ 'message' => __( 'This submission has already been received.', 'localform' ) ], 409 );
		}

		// Recorded whenever somebody is signed in, not only on forms that
		// require it: on a form gated by an add-on through
		// `localform_is_accepting` the submitter is just as worth knowing, and
		// the responses screen only grows a column once there is one to show.
		$submission_id = $save_submissions
			? Submission::save( $form_id, $validation['data'], null, get_current_user_id() )
			: null;

		if ( $save_submissions && ! $submission_id ) {
			wp_send_json_error( [ 'message' => __( 'Unable to save your submission. Please contact the site administrator.', 'localform' ) ], 500 );
		}

		Security::record_rate_limit( $form_id );
		Security::record_duplicate( $form_id, $validation['data'] );

		$client_token = null;

		if ( $webhook_url ) {
			$client_token = bin2hex( random_bytes( 16 ) );

			$payload = [
				'form_id'       => $form_id,
				'form_title'    => (string) ( $form->title ?? '' ),
				'submission_id' => $submission_id,
				// The WordPress account that submitted, or null for an
				// anonymous visitor. An ID only: turning it into a name or an
				// address is what `localform_webhook_payload` is for, and is a
				// choice about what leaves the site.
				'user_id'       => get_current_user_id() ?: null,
				'timestamp'     => gmdate( 'c' ),
			'event_date'      => $form->event_date ?: null,
			'event_time'      => $form->event_time ?: null,
			'event_location'  => $form->event_location ?: null,
			'places_left'     => Form::places_left( $form ),
			'event_end_date'  => $form->event_end_date ?: null,
			'event_end_time'  => $form->event_end_time ?: null,
			'event_url'       => $form->event_url ?: null,
			'event_organizer' => $form->event_organizer ?: null,
			'payment_price'   => isset( $form->payment_price ) && $form->payment_price !== '' ? (float) $form->payment_price : null,
				'fields'        => $validation['data'],
			];

			$custom_fields = (array) ( $form->custom_fields ?? [] );
			if ( ! empty( $custom_fields ) ) {
				$payload['custom_fields'] = $custom_fields;
			}

			/**
			 * Filters the webhook payload before it is queued for delivery.
			 *
			 * @since 0.6.0
			 *
			 * @param array  $payload       Payload to be JSON-encoded and POSTed.
			 * @param object $form          The form record.
			 * @param int|null $submission_id Saved submission ID, or null in webhook-only mode.
			 */
			$payload = (array) apply_filters( 'localform_webhook_payload', $payload, $form, $submission_id );

			$log_id = Webhook::queue( $submission_id, $webhook_url, $payload, $form_id, $client_token );
			if ( ! $log_id ) {
				$client_token = null;
			}
		}

		/**
		 * Fires after a submission passed validation and was accepted
		 * (saved and/or queued for webhook delivery).
		 *
		 * @since 0.6.0
		 *
		 * @param int|null $submission_id Saved submission ID, or null in webhook-only mode.
		 * @param object   $form          The form record.
		 * @param array    $data          Sanitized, validated submission data keyed by field name.
		 */
		do_action( 'localform_submission_created', $submission_id, $form, $validation['data'] );

		$response_data = [
			'message'       => $form->success_message ?: Settings::get_default_success_message(),
			'submission_id' => $submission_id,
		];

		// A static per-form redirect URL takes priority and triggers an immediate redirect.
		if ( ! empty( $form->redirect_url ) ) {
			$response_data['redirect_url'] = esc_url_raw( $form->redirect_url );
		} elseif ( $client_token ) {
			$response_data['client_token'] = $client_token;
		}

		/**
		 * Filters what the browser is told about an accepted submission.
		 *
		 * The submission has already been saved and queued at this point, so
		 * this is about what happens next rather than about whether it was
		 * accepted - the hook for sending the visitor somewhere else before
		 * they see the success message. Setting 'redirect_url' redirects the
		 * browser immediately, and wins over the form's own redirect URL;
		 * 'message' is the success message, and may contain the same HTML the
		 * form's own success message may.
		 *
		 * @since 2.4.0
		 *
		 * @param array    $response_data ['message' => string, 'submission_id' => int|null]
		 *                                plus 'redirect_url' or 'client_token' when set.
		 * @param object   $form          The form record.
		 * @param int|null $submission_id Saved submission ID, or null in webhook-only mode.
		 * @param array    $data          Sanitized, validated submission data keyed by field name.
		 */
		$response_data = (array) apply_filters( 'localform_submission_response', $response_data, $form, $submission_id, $validation['data'] );

		wp_send_json_success( $response_data );
	}

	public static function handle_status(): void {
		check_ajax_referer( 'localform_status', 'nonce' );

		$client_token = isset( $_POST['client_token'] ) ? sanitize_text_field( wp_unslash( $_POST['client_token'] ) ) : '';

		if ( ! $client_token ) {
			wp_send_json_error( [ 'message' => __( 'Invalid submission.', 'localform' ) ], 400 );
		}

		$logs = Webhook::get_by_client_token( $client_token );

		if ( empty( $logs ) ) {
			wp_send_json_success(
				[
					'status'       => 'pending',
					'redirect_url' => null,
				]
			);
		}

		$redirect_url = null;
		$has_pending  = false;
		$has_failed   = false;

		foreach ( $logs as $log ) {
			if ( $log->status === 'completed' ) {
				if ( ! $redirect_url && ! empty( $log->redirect_url ) ) {
					$redirect_url = $log->redirect_url;
				}
			} elseif ( $log->status === 'failed' ) {
				$has_failed = true;
			} else {
				$has_pending = true;
			}
		}

		if ( $redirect_url ) {
			wp_send_json_success(
				[
					'status'       => 'completed',
					'redirect_url' => $redirect_url,
				]
			);
		}

		if ( $has_pending ) {
			wp_send_json_success(
				[
					'status'       => 'pending',
					'redirect_url' => null,
				]
			);
		}

		wp_send_json_success(
			[
				'status'       => 'failed',
				'redirect_url' => null,
			]
		);
	}

	public static function validate( object $form, array $raw_data ): array {
		$errors = [];
		$data   = [];

		foreach ( $form->fields as $field ) {
			if ( in_array( $field['type'], Form::static_field_types(), true ) ) {
				continue;
			}

			$name  = $field['name'];
			$value = $raw_data[ $name ] ?? '';

			/**
			 * Filters whether a field applies to this submission at all.
			 *
			 * Return false to skip the field entirely - it is not validated
			 * (even when required) and is stored as empty. Used by add-ons
			 * for conditional fields that are hidden for this submission.
			 *
			 * @since 0.7.0
			 *
			 * @param bool   $applicable Whether the field applies. Default true.
			 * @param array  $field      Sanitized field definition.
			 * @param array  $raw_data   Raw submitted data (unslashed, unsanitized).
			 * @param object $form       The form record.
			 */
			if ( ! apply_filters( 'localform_field_is_applicable', true, $field, $raw_data, $form ) ) {
				$data[ $name ] = in_array( $field['type'], [ 'checkbox', 'likert', 'grid', 'checkbox_grid', 'ranking', 'allocation' ], true ) ? [] : '';
				continue;
			}

			$is_empty = is_array( $value ) ? empty( $value ) : trim( (string) $value ) === '';

			if ( $field['required'] && $is_empty ) {
				if ( 'consent' === $field['type'] ) {
					// An unticked box submits nothing, so a required consent
					// field lands here - "is required" reads wrong for it.
					$errors[ $name ] = '' !== trim( (string) $field['label'] )
						? sprintf(
							/* translators: %s: field label */
							__( 'Please accept "%s" to continue.', 'localform' ),
							$field['label']
						)
						: __( 'Please accept this to continue.', 'localform' );
				} else {
					$errors[ $name ] = sprintf(
						/* translators: %s: field label */
						__( '%s is required.', 'localform' ),
						$field['label']
					);
				}
				continue;
			}

			if ( $is_empty ) {
				$data[ $name ] = in_array( $field['type'], [ 'checkbox', 'likert', 'grid', 'checkbox_grid', 'ranking', 'allocation' ], true ) ? [] : '';
				continue;
			}

			/**
			 * Short-circuits validation of a single submitted field value.
			 *
			 * Return an array shaped ['value' => mixed, 'error' => string|null]
			 * to take over sanitization/validation for this field - used by
			 * add-ons for their own field types. The callback MUST sanitize
			 * 'value' itself. Return null (default) for core handling;
			 * unknown types are sanitized as plain text.
			 *
			 * @since 0.6.0
			 *
			 * @param array|null $result   ['value' => mixed, 'error' => string|null], or null.
			 * @param mixed      $value    Raw submitted value (unslashed, unsanitized).
			 * @param array      $field    Sanitized field definition.
			 * @param object     $form     The form record.
			 */
			$custom = apply_filters( 'localform_validate_field', null, $value, $field, $form );
			if ( is_array( $custom ) && array_key_exists( 'value', $custom ) ) {
				if ( ! empty( $custom['error'] ) ) {
					$errors[ $name ] = (string) $custom['error'];
				} else {
					$data[ $name ] = $custom['value'];
				}
				continue;
			}

			switch ( $field['type'] ) {
				case 'email':
					$value = sanitize_email( $value );
					if ( ! is_email( $value ) ) {
						$errors[ $name ] = __( 'Please enter a valid email address.', 'localform' );
					}
					break;

				case 'slider':
					// The same rules as a number, against the track's own ends
					// rather than an optional pair - a slider always has both.
					$value = is_numeric( $value ) ? (float) $value : $value;
					if ( ! is_numeric( $value ) ) {
						$errors[ $name ] = __( 'Please choose a value.', 'localform' );
					} elseif ( $value < (float) ( $field['min_value'] ?? 0 ) || $value > (float) ( $field['max_value'] ?? 100 ) ) {
						$errors[ $name ] = __( 'Please choose a value on the slider.', 'localform' );
					}
					break;

				case 'number':
					$value = is_numeric( $value ) ? (float) $value : $value;
					if ( ! is_numeric( $value ) ) {
						$errors[ $name ] = __( 'Please enter a valid number.', 'localform' );
					} elseif ( isset( $field['min_value'] ) && $value < (float) $field['min_value'] ) {
						/* translators: %s: minimum allowed value */
						$errors[ $name ] = sprintf( __( 'Please enter a value of %s or more.', 'localform' ), $field['min_value'] );
					} elseif ( isset( $field['max_value'] ) && $value > (float) $field['max_value'] ) {
						/* translators: %s: maximum allowed value */
						$errors[ $name ] = sprintf( __( 'Please enter a value of %s or less.', 'localform' ), $field['max_value'] );
					} elseif ( ! empty( $field['number_step'] ) && ! self::is_on_step( $value, (float) $field['number_step'], (float) ( $field['min_value'] ?? 0 ) ) ) {
						$errors[ $name ] = 0.0 === (float) ( $field['min_value'] ?? 0 )
							/* translators: %s: the step, e.g. 500 */
							? sprintf( __( 'Please enter a multiple of %s.', 'localform' ), $field['number_step'] )
							/* translators: 1: the step, e.g. 500, 2: the lowest allowed value it counts up from */
							: sprintf( __( 'Please enter a value in steps of %1$s, starting from %2$s.', 'localform' ), $field['number_step'], $field['min_value'] );
					}
					break;

				case 'phone':
					$value = sanitize_text_field( $value );
					if ( ! self::is_valid_phone( $value ) ) {
						$errors[ $name ] = __( 'Please enter a valid phone number.', 'localform' );
					}
					break;

				case 'checkbox':
					$value = array_map( 'sanitize_text_field', (array) $value );
					if ( ! empty( $field['options'] ) ) {
						$value = array_values( array_intersect( $value, $field['options'] ) );
					}
					break;

				case 'consent':
					// Stored as the literal 'yes' whatever the browser sent;
					// an unticked box never reaches here (handled as empty).
					$value = 'yes';
					break;

				case 'textarea':
					$value = sanitize_textarea_field( $value );
					break;

				case 'dropdown':
				case 'radio':
					$value = sanitize_text_field( $value );
					if ( ! empty( $field['options'] ) && ! in_array( $value, $field['options'], true ) ) {
						$errors[ $name ] = __( 'Please select a valid option.', 'localform' );
					}
					break;

				case 'date':
					$value = sanitize_text_field( $value );
					if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
						$errors[ $name ] = __( 'Please enter a valid date.', 'localform' );
					}
					break;

				case 'rating':
					$rating_min = isset( $field['rating_min'] ) ? (float) $field['rating_min'] : 1;
					$rating_max = isset( $field['rating_max'] ) ? (float) $field['rating_max'] : 5;
					$value      = is_numeric( $value ) ? (float) $value : $value;
					if ( ! is_numeric( $value ) ) {
						$errors[ $name ] = __( 'Please select a rating.', 'localform' );
					} elseif ( $value < $rating_min || $value > $rating_max ) {
						$errors[ $name ] = __( 'Please select a valid rating.', 'localform' );
					}
					break;

				case 'likert':
				case 'grid':
				case 'checkbox_grid':
				case 'ranking':
				case 'allocation':
					$matrix = Matrix::validate_value( $value, $field );
					if ( null !== $matrix['error'] ) {
						$errors[ $name ] = $matrix['error'];
						break;
					}
					$value = $matrix['value'];
					break;

				case 'date_range':
					$start         = is_array( $value ) && isset( $value['start'] ) ? sanitize_text_field( (string) $value['start'] ) : '';
					$end           = is_array( $value ) && isset( $value['end'] ) ? sanitize_text_field( (string) $value['end'] ) : '';
					$both_required = ! isset( $field['date_range_both_required'] ) || ! empty( $field['date_range_both_required'] );
					$is_valid_date = static fn( string $date ) => '' === $date || ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) );

					if ( $field['required'] && $both_required && ( '' === $start || '' === $end ) ) {
						$errors[ $name ] = __( 'Both a start and end date are required.', 'localform' );
						break;
					}
					if ( $field['required'] && ! $both_required && '' === $start && '' === $end ) {
						/* translators: %s: field label */
						$errors[ $name ] = sprintf( __( '%s is required.', 'localform' ), $field['label'] );
						break;
					}
					if ( ! $is_valid_date( $start ) || ! $is_valid_date( $end ) ) {
						$errors[ $name ] = __( 'Please enter valid dates.', 'localform' );
						break;
					}
					if ( '' !== $start && '' !== $end && $start > $end ) {
						$errors[ $name ] = __( 'The end date must be on or after the start date.', 'localform' );
						break;
					}
					$value = [ 'start' => $start, 'end' => $end ];
					break;

				default:
					$value = sanitize_text_field( $value );
					break;
			}

			// One cap over every text answer, whatever the type-specific rules
			// above did with it. Without this a single request can put
			// megabytes into a submission row, and every notification email
			// and webhook delivery then carries it again.
			if ( ! isset( $errors[ $name ] ) && is_string( $value ) ) {
				$max_length = Security::field_max_length( $field );

				if ( $max_length > 0 && mb_strlen( $value ) > $max_length ) {
					$errors[ $name ] = sprintf(
						/* translators: 1: field label, 2: maximum number of characters */
						__( '%1$s must be %2$d characters or fewer.', 'localform' ),
						$field['label'],
						$max_length
					);
				}
			}

			if ( ! isset( $errors[ $name ] ) ) {
				$data[ $name ] = $value;
			}
		}

		return [
			'errors' => $errors,
			'data'   => $data,
		];
	}

	/**
	 * Whether a number lands on a question's step.
	 *
	 * Counts from the lowest allowed value, the way a browser's own step
	 * attribute does, so the two never disagree. Compared with a tolerance
	 * because 0.1-style steps do not divide exactly in floating point.
	 *
	 * @param float $value The submitted number.
	 * @param float $step  The step, greater than zero.
	 * @param float $base  The value the steps count up from.
	 */
	private static function is_on_step( float $value, float $step, float $base ): bool {
		$steps = ( $value - $base ) / $step;

		return abs( $steps - round( $steps ) ) < 1e-9;
	}

	/**
	 * Validate a phone number.
	 *
	 * Allows an optional leading +, country codes, spaces, dashes, dots and parentheses.
	 *
	 * @param string $value Raw phone number.
	 * @return bool True if the value looks like a phone number.
	 */
	private static function is_valid_phone( string $value ): bool {
		$value = trim( $value );
		if ( strlen( $value ) < 7 || strlen( $value ) > 25 ) {
			return false;
		}
		return (bool) preg_match( '/^\+?[0-9\s\-\.\(\)]+$/', $value );
	}
}
