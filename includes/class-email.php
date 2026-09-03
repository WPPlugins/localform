<?php
namespace LocalForm;

class Email {

	public static function init(): void {
		add_action( 'localform_submission_created', [ self::class, 'send_notifications' ], 10, 3 );
	}

	/**
	 * Send the admin notification and registrant confirmation for an
	 * accepted submission, according to the form's notification settings and
	 * the global email switch.
	 *
	 * @param int|null $submission_id Saved submission ID, or null in webhook-only mode.
	 * @param object   $form          The form record.
	 * @param array    $data          Validated submission data keyed by field name.
	 */
	public static function send_notifications( ?int $submission_id, object $form, array $data ): void {
		// The global switch wins over every per-form setting: with it off no
		// LocalForm email leaves the site, and the saved per-form settings are
		// kept untouched so they resume as they were when it is switched back on.
		if ( ! Settings::emails_enabled() ) {
			return;
		}

		$settings = (array) ( $form->notifications ?? [] );

		if ( ! empty( $settings['admin_enabled'] ) ) {
			self::send_admin_notification( $submission_id, $form, $data, $settings );
		}

		if ( ! empty( $settings['confirmation_enabled'] ) ) {
			self::send_confirmation( $form, $data, $settings );
		}
	}

	private static function send_admin_notification( ?int $submission_id, object $form, array $data, array $settings ): void {
		$to = self::admin_recipients( $settings );

		/**
		 * Filters the recipient(s) of the new-submission admin notification.
		 *
		 * @since 0.6.0
		 *
		 * @param string|string[] $to   Recipient email address(es). A string
		 *                              when the form notifies one address,
		 *                              which is still the usual case; an
		 *                              array once it notifies several.
		 * @param object          $form The form record.
		 * @param array           $data Validated submission data.
		 */
		$to = apply_filters( 'localform_admin_notification_recipients', $to, $form, $data );
		if ( empty( $to ) ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: form title */
			__( '[%1$s] New registration: %2$s', 'localform' ),
			wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ),
			$form->title
		);

		$body = __( 'A new registration has been received.', 'localform' ) . "\n\n"
			. sprintf( /* translators: %s: form title */ __( 'Form: %s', 'localform' ), $form->title ) . "\n";

		if ( $submission_id ) {
			$body .= sprintf( /* translators: %s: submission ID */ __( 'Submission ID: %s', 'localform' ), $submission_id ) . "\n";
		}
		$body .= self::event_summary( $form, false );

		$body .= "\n" . self::format_submission( $form, $data );

		if ( $submission_id ) {
			$body .= "\n" . sprintf(
				/* translators: %s: admin URL of the submissions screen */
				__( 'View submissions: %s', 'localform' ),
				admin_url( 'admin.php?page=localform-submissions&form_id=' . (int) $form->id )
			) . "\n";
		}

		Email_Log::send(
			'admin',
			$to,
			$subject,
			$body,
			self::get_mail_headers(),
			[],
			isset( $form->id ) ? (int) $form->id : null,
			$submission_id
		);
	}

	/**
	 * The addresses a form's admin notification goes to.
	 *
	 * The setting holds a comma-separated list (see
	 * `Form::sanitize_email_list()`), but one recipient is handed on as a
	 * plain string the way it always was, and only a genuine list becomes an
	 * array. `wp_mail()` takes either, and so does the delivery log - what
	 * this protects is the `localform_admin_notification_recipients`
	 * callbacks already written against a single address on the sites where
	 * nothing has changed.
	 *
	 * Falls back to the site admin address when the form names nobody usable,
	 * which is the behaviour an empty box has always had.
	 *
	 * @param array $settings The form's notification settings.
	 * @return string|string[] One address, or several.
	 */
	private static function admin_recipients( array $settings ) {
		$list = preg_split( '/\s*,\s*/', trim( (string) ( $settings['admin_email'] ?? '' ) ) ) ?: [];
		$list = array_values( array_filter( $list, 'is_email' ) );

		if ( ! $list ) {
			return (string) get_option( 'admin_email' );
		}

		return 1 === count( $list ) ? $list[0] : $list;
	}

	private static function send_confirmation( object $form, array $data, array $settings ): void {
		$to = self::confirmation_recipient( $form, $data, $settings );
		if ( ! $to ) {
			return;
		}

		$subject = $settings['confirmation_subject'] ?? '';
		if ( '' === trim( $subject ) ) {
			$subject = sprintf(
				/* translators: %s: form title */
				__( 'Your registration for %s', 'localform' ),
				$form->title
			);
		}

		$message = $settings['confirmation_message'] ?? '';
		if ( '' === trim( $message ) ) {
			$message = __( 'Thank you for your registration. Here is a copy of what you submitted:', 'localform' );
		}

		$subject = self::replace_tokens( $subject, $form, $data );
		$message = self::replace_tokens( $message, $form, $data );

		$body = $message . "\n\n" . self::format_submission( $form, $data );

		$event = self::event_summary( $form, true );

		if ( '' !== $event ) {
			$body .= "\n" . $event;
		}

		// Written before the filter runs so an add-on can drop the attachment
		// again, and cleaned up in the finally below however this ends.
		$ics_path = null;
		if ( ! empty( $settings['confirmation_ics'] ) ) {
			$ics_path = Calendar::write_temp_file( $form );
		}

		$attachments = $ics_path ? [ $ics_path ] : [];

		try {
			/**
			 * Filters the registrant confirmation email before it is sent.
			 *
			 * Return an empty array (or unset 'to') to suppress the email.
			 *
			 * @since 0.6.0
			 * @since 2.5.0 The 'attachments' key was added.
			 *
			 * @param array  $mail ['to' => string, 'subject' => string, 'body' => string, 'attachments' => string[]].
			 * @param object $form The form record.
			 * @param array  $data Validated submission data.
			 */
			$mail = (array) apply_filters(
				'localform_confirmation_email',
				[
					'to'          => $to,
					'subject'     => $subject,
					'body'        => $body,
					'attachments' => $attachments,
				],
				$form,
				$data
			);

			if ( empty( $mail['to'] ) ) {
				return;
			}

			Email_Log::send(
				'confirmation',
				$mail['to'],
				(string) ( $mail['subject'] ?? $subject ),
				(string) ( $mail['body'] ?? $body ),
				self::get_mail_headers(),
				array_values( (array) ( $mail['attachments'] ?? $attachments ) ),
				isset( $form->id ) ? (int) $form->id : null
			);
		} finally {
			if ( $ics_path ) {
				Calendar::discard( $ics_path );
			}
		}
	}

	/**
	 * Send a test message, from the same address and through the same log as
	 * every notification.
	 *
	 * Deliberately not gated on the global "Send notification emails" switch:
	 * checking that mail leaves the site at all is exactly what someone does
	 * before turning notifications on.
	 *
	 * @param string $to Recipient address.
	 * @return bool Whether the mailer accepted the message.
	 */
	public static function send_test( string $to ): bool {
		$site = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );

		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] LocalForm test email', 'localform' ),
			$site
		);

		$body = __( 'This is a test message from LocalForm.', 'localform' ) . "\n\n"
			. __( 'If you are reading it, the site can send the notifications and confirmations your forms are configured for.', 'localform' ) . "\n";

		return Email_Log::send( 'test', $to, $subject, $body, self::get_mail_headers() );
	}

	/**
	 * Build the common mail headers (From, Reply-To) from global settings.
	 *
	 * Public so an add-on sending mail on LocalForm's behalf - Pro's scheduled
	 * export - goes out under the same From address as everything else the
	 * plugin sends, rather than defining a second one beside it.
	 */
	public static function get_mail_headers(): array {
		$from_name  = Settings::get_email_from_name();
		$from_email = Settings::get_email_from_address();
		$reply_to   = Settings::get_email_reply_to();

		if ( '' === $from_name ) {
			$from_name = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		}
		if ( '' === $from_email || ! is_email( $from_email ) ) {
			$from_email = (string) get_option( 'admin_email' );
		}

		$headers = [
			sprintf( 'From: %s <%s>', self::header_display_name( $from_name ), $from_email ),
		];

		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		return $headers;
	}

	/**
	 * Make a display name safe to drop into a mail header.
	 *
	 * The settings screen already runs the name through sanitize_text_field(),
	 * which strips the newlines a header injection needs - but that is the
	 * only writer, and this is the only reader, so the guarantee is better
	 * kept here. Anything a header treats as structure (line breaks and the
	 * address/comment/quoting punctuation) is dropped, and the result is
	 * quoted so a name with a comma in it stays one recipient rather than
	 * becoming two.
	 *
	 * @param string $name Raw display name.
	 * @return string Quoted, header-safe display name.
	 */
	private static function header_display_name( string $name ): string {
		$name = str_replace( [ "\r", "\n", "\t", "\0", '"', "'", '<', '>', ',', ';', ':', '(', ')', '\\' ], ' ', $name );
		$name = trim( preg_replace( '/\s+/', ' ', $name ) ?? '' );

		return '"' . $name . '"';
	}

	/**
	 * Where a confirmation about this response would go.
	 *
	 * Public because the confirmation is not the only thing a site ever sends
	 * a registrant, and anything else it sends has to reach the same person.
	 * An add-on writing its own message would otherwise have to guess at this
	 * again, and the two would drift the first time either changed - the
	 * failure being a message that goes to a different address than the
	 * confirmation for the same response did.
	 *
	 * @since 2.7.0
	 *
	 * @param object $form The form record.
	 * @param array  $data The response's answers, keyed by field name.
	 * @return string|null The address, or null when the response carries none.
	 */
	public static function registrant_address( object $form, array $data ): ?string {
		return self::confirmation_recipient( $form, $data, (array) ( $form->notifications ?? [] ) );
	}

	/**
	 * Resolve the registrant's email address: the configured field name if
	 * set, otherwise the first email-type field with a valid value.
	 */
	private static function confirmation_recipient( object $form, array $data, array $settings ): ?string {
		$field_name = $settings['confirmation_field'] ?? '';

		if ( $field_name ) {
			$value = $data[ $field_name ] ?? '';
			return is_string( $value ) && is_email( $value ) ? $value : null;
		}

		foreach ( $form->fields as $field ) {
			if ( 'email' === ( $field['type'] ?? '' ) ) {
				$value = $data[ $field['name'] ] ?? '';
				if ( is_string( $value ) && is_email( $value ) ) {
					return $value;
				}
			}
		}

		return null;
	}

	/**
	 * The event's own facts, as the lines an email prints under the answers.
	 *
	 * One place for both messages: the admin notification and the registrant's
	 * confirmation printed the same four lines from two copies of the same
	 * code, which is how the second one comes to be missing whatever the first
	 * one gains.
	 *
	 * @param bool $include_link Whether to print the joining link. Only the
	 *                           registrant's confirmation does - the link is
	 *                           deliberately kept off the public form page, so
	 *                           it goes to the people who signed up and no
	 *                           further.
	 */
	private static function event_summary( object $form, bool $include_link ): string {
		$lines = '';

		if ( ! empty( $form->event_date ) ) {
			$lines .= sprintf( /* translators: %s: event date */ __( 'Event date: %s', 'localform' ), mysql2date( get_option( 'date_format' ), $form->event_date ) ) . "\n";
		}
		if ( ! empty( $form->event_time ) ) {
			$lines .= sprintf( /* translators: %s: event time */ __( 'Event time: %s', 'localform' ), Form::format_time( (string) $form->event_time ) ) . "\n";
		}

		$ends = trim(
			( ! empty( $form->event_end_date ) ? mysql2date( get_option( 'date_format' ), $form->event_end_date ) : '' )
			. ' '
			. ( ! empty( $form->event_end_time ) ? Form::format_time( (string) $form->event_end_time ) : '' )
		);

		if ( '' !== $ends ) {
			$lines .= sprintf( /* translators: %s: when the event ends - a date, a time, or both */ __( 'Ends: %s', 'localform' ), $ends ) . "\n";
		}

		if ( ! empty( $form->event_location ) ) {
			$lines .= sprintf( /* translators: %s: event location */ __( 'Location: %s', 'localform' ), $form->event_location ) . "\n";
		}
		if ( $include_link && ! empty( $form->event_url ) ) {
			$lines .= sprintf( /* translators: %s: link an online event is joined at */ __( 'Join online: %s', 'localform' ), $form->event_url ) . "\n";
		}
		if ( ! empty( $form->event_organizer ) ) {
			$lines .= sprintf( /* translators: %s: event organizer */ __( 'Organizer: %s', 'localform' ), $form->event_organizer ) . "\n";
		}

		return $lines;
	}

	/**
	 * Replace {form_title}, {event_date}, {event_time}, {event_location},
	 * {event_url} and {field_name} tokens (one per submitted field, keyed by
	 * its database field name) in an email template.
	 */
	private static function replace_tokens( string $text, object $form, array $data ): string {
		$tokens = [
			'{form_title}'     => $form->title,
			'{event_date}'     => ! empty( $form->event_date ) ? mysql2date( get_option( 'date_format' ), $form->event_date ) : '',
			// The whole of when it runs, end included - which is what somebody
			// writing "see you on {event_when}" actually means.
			'{event_when}'     => Form::format_event_when( $form ),
			'{event_time}'     => ! empty( $form->event_time ) ? Form::format_time( (string) $form->event_time ) : '',
			'{event_location}' => (string) ( $form->event_location ?? '' ),
			'{event_url}'      => (string) ( $form->event_url ?? '' ),
		];

		foreach ( $data as $name => $value ) {
			$tokens[ '{' . $name . '}' ] = self::display_value( $name, $value, $form );
		}

		return strtr( $text, $tokens );
	}

	/**
	 * One submitted value as it should read in an email.
	 *
	 * A field type whose stored value is an internal handle rather than
	 * something a person wrote - Pro's file upload stores an opaque token -
	 * has to be given the chance to say what it wants shown, or the email
	 * prints the handle. That matters beyond tidiness: an upload token is
	 * the only thing standing between the stored file and anyone holding a
	 * copy of the email, on a server that does not honour the storage
	 * directory's .htaccess.
	 *
	 * @param string $name  Field name.
	 * @param mixed  $value Stored value.
	 * @param object $form  The form record.
	 * @return string Display value, flattened to a single line.
	 */
	private static function display_value( string $name, $value, object $form ): string {
		$field = null;

		foreach ( $form->fields as $candidate ) {
			if ( ( $candidate['name'] ?? '' ) === $name ) {
				$field = $candidate;
				break;
			}
		}

		/**
		 * Filters how a single submitted value reads in a notification email.
		 *
		 * Return a string to replace the stored value. `$field` is null for a
		 * value with no matching field left on the form.
		 *
		 * @since 2.4.0
		 *
		 * @param string|null $display Replacement text, or null for the stored value.
		 * @param mixed       $value   Stored value.
		 * @param array|null  $field   Sanitized field definition, or null.
		 * @param object      $form    The form record.
		 */
		$display = apply_filters( 'localform_email_field_value', null, $value, $field, $form );

		if ( is_string( $display ) ) {
			return $display;
		}

		// A grid names its statements, or the email prints a row of numbers
		// with nothing saying what each of them was an answer to.
		if ( is_array( $field ) && Matrix::is_matrix( (string) ( $field['type'] ?? '' ) ) ) {
			return Matrix::format_value( $value, $field );
		}

		return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
	}

	/**
	 * Plain-text "Label: value" summary of a submission, in form field order.
	 */
	private static function format_submission( object $form, array $data ): string {
		$lines = [];

		foreach ( $form->fields as $field ) {
			if ( in_array( $field['type'], Form::static_field_types(), true ) ) {
				continue;
			}

			$value = self::display_value( $field['name'], $data[ $field['name'] ] ?? '', $form );

			$lines[] = ( $field['label'] ?: $field['name'] ) . ': ' . $value;
		}

		return implode( "\n", $lines ) . "\n";
	}
}
