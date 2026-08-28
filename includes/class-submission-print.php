<?php
/**
 * Printable single response.
 *
 * Renders one submission as a standalone page, outside the admin chrome, so a
 * browser's Print / Save as PDF produces a clean record: a registration to
 * file, an intake form to hand on, a confirmation to keep. Deliberately not a
 * PDF library - every browser already writes a better PDF than a bundled
 * renderer would, and a dependency this size is not worth carrying.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Submission_Print {

	public static function init(): void {
		add_action( 'admin_post_localform_print_submission', [ self::class, 'render' ] );
	}

	/**
	 * The URL that prints one submission.
	 *
	 * @param int $submission_id The submission to print.
	 */
	public static function url( int $submission_id ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=localform_print_submission&submission_id=' . $submission_id ),
			'localform_print_submission_' . $submission_id
		);
	}

	/**
	 * Streams the printable page and exits.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_RESPONSES ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$submission_id = isset( $_GET['submission_id'] ) ? (int) $_GET['submission_id'] : 0;

		check_admin_referer( 'localform_print_submission_' . $submission_id );

		$submission = Submission::get( $submission_id );
		if ( ! $submission ) {
			wp_die( esc_html__( 'Response not found.', 'localform' ) );
		}

		$form = Form::get( (int) $submission->form_id );
		if ( ! $form ) {
			wp_die( esc_html__( 'Form not found.', 'localform' ) );
		}

		header( 'Content-Type: text/html; charset=utf-8' );
		nocache_headers();

		self::render_page( $form, $submission );
		exit;
	}

	/**
	 * @param object $form       The form record.
	 * @param object $submission The submission record (data already decoded).
	 */
	private static function render_page( object $form, object $submission ): void {
		$title = sprintf(
			/* translators: 1: form title, 2: submission ID. */
			__( '%1$s - response #%2$d', 'localform' ),
			$form->title,
			(int) $submission->id
		);
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( $title ); ?></title>
	<style><?php echo self::styles(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed stylesheet, no user data. ?></style>
</head>
<body>
	<div class="lf-print-actions">
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print or save as PDF', 'localform' ); ?></button>
	</div>

	<article class="lf-print">
		<header class="lf-print-header">
			<p class="lf-print-site"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
			<h1><?php echo esc_html( $form->title ); ?></h1>
			<dl class="lf-print-meta">
				<div>
					<dt><?php esc_html_e( 'Response', 'localform' ); ?></dt>
					<dd>#<?php echo esc_html( (string) (int) $submission->id ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Submitted', 'localform' ); ?></dt>
					<dd><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $submission->created_at ) ); ?></dd>
				</div>
				<?php
				// What turns a printed quiz result into a training record with
				// somebody's name on it, rather than an anonymous score.
				$_submitter = Submission::submitter_name( $submission );
				if ( $_submitter ) :
					?>
					<div>
						<dt><?php esc_html_e( 'Submitted by', 'localform' ); ?></dt>
						<dd><?php echo esc_html( $_submitter ); ?></dd>
					</div>
				<?php endif; ?>
			</dl>
		</header>

		<?php self::render_answers( $form, $submission ); ?>

		<?php
		/**
		 * Fires at the bottom of a printable response, before the footer, for
		 * an add-on with a record of its own to show alongside the answers -
		 * Pro prints the payment here.
		 *
		 * Anything echoed here is printed as-is, so escape it.
		 *
		 * @since 2.5.0
		 *
		 * @param object $submission The submission record (data already decoded).
		 * @param object $form       The form record.
		 */
		do_action( 'localform_print_submission_after', $submission, $form );
		?>

		<footer class="lf-print-footer">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: site name, 2: date the page was printed. */
					__( '%1$s - printed %2$s', 'localform' ),
					get_bloginfo( 'name' ),
					date_i18n( get_option( 'date_format' ) )
				)
			);
			?>
		</footer>
	</article>
</body>
</html>
		<?php
	}

	/**
	 * The answers, with the form's own section titles and text blocks kept in
	 * place so the printout reads like the form rather than a data dump.
	 *
	 * @param object $form       The form record.
	 * @param object $submission The submission record.
	 */
	private static function render_answers( object $form, object $submission ): void {
		$static = Form::static_field_types();

		foreach ( (array) $form->fields as $field ) {
			$type = (string) ( $field['type'] ?? '' );

			if ( in_array( $type, $static, true ) ) {
				self::render_static_block( $field, $type );
				continue;
			}

			$value    = $submission->data[ $field['name'] ] ?? '';
			$answered = '' !== $value && [] !== $value;
			?>
			<div class="lf-print-answer">
				<p class="lf-print-question"><?php echo esc_html( (string) ( $field['label'] ?? $field['name'] ) ); ?></p>
				<div class="lf-print-value<?php echo $answered ? '' : ' is-empty'; ?>">
					<?php
					if ( $answered ) {
						echo wp_kses_post( Export::format_field_value( $value, $field, $submission ) );
					} else {
						esc_html_e( 'Not answered', 'localform' );
					}
					?>
				</div>
			</div>
			<?php
		}
	}

	/**
	 * @param array  $field A static field definition.
	 * @param string $type  Its type slug.
	 */
	private static function render_static_block( array $field, string $type ): void {
		// An image block is decoration around the questions; on paper it costs
		// a page and adds nothing to the record, so it is left out.
		if ( 'image_block' === $type ) {
			return;
		}

		$label   = (string) ( $field['label'] ?? '' );
		$content = (string) ( $field['content'] ?? '' );

		if ( '' === $label && '' === $content ) {
			return;
		}

		if ( 'section' === $type ) {
			?>
			<div class="lf-print-section">
				<?php if ( '' !== $label ) : ?>
					<h2><?php echo esc_html( $label ); ?></h2>
				<?php endif; ?>
				<?php if ( '' !== $content ) : ?>
					<div class="lf-print-note"><?php echo wp_kses_post( wpautop( $content ) ); ?></div>
				<?php endif; ?>
			</div>
			<?php
			return;
		}
		?>
		<div class="lf-print-note"><?php echo wp_kses_post( wpautop( $content ) ); ?></div>
		<?php
	}

	/**
	 * The page's stylesheet.
	 *
	 * Inline and self-contained: the page is opened straight from
	 * admin-post.php with none of the admin's own styles loaded, and a print
	 * that depends on a stylesheet the browser may not have fetched yet is a
	 * blank first page.
	 */
	private static function styles(): string {
		return '
		:root { color-scheme: light; }
		* { box-sizing: border-box; }
		body {
			margin: 0;
			padding: 32px 16px 64px;
			background: #f1f1f1;
			color: #1d2327;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
			font-size: 15px;
			line-height: 1.6;
		}
		.lf-print-actions { max-width: 720px; margin: 0 auto 16px; text-align: right; }
		.lf-print-actions button {
			padding: 8px 16px;
			border: 1px solid #2271b1;
			border-radius: 4px;
			background: #2271b1;
			color: #fff;
			font: inherit;
			font-size: 14px;
			cursor: pointer;
		}
		.lf-print {
			max-width: 720px;
			margin: 0 auto;
			padding: 48px;
			background: #fff;
			box-shadow: 0 1px 3px rgba(0,0,0,.13);
		}
		.lf-print-header { margin-bottom: 32px; padding-bottom: 24px; border-bottom: 2px solid #1d2327; }
		.lf-print-site { margin: 0 0 4px; color: #646970; font-size: 13px; text-transform: uppercase; letter-spacing: .06em; }
		.lf-print h1 { margin: 0 0 16px; font-size: 26px; line-height: 1.25; }
		.lf-print-meta { display: flex; flex-wrap: wrap; gap: 32px; margin: 0; }
		.lf-print-meta div { margin: 0; }
		.lf-print-meta dt { color: #646970; font-size: 12px; text-transform: uppercase; letter-spacing: .06em; }
		.lf-print-meta dd { margin: 2px 0 0; font-weight: 600; }
		.lf-print-section { margin: 32px 0 16px; }
		.lf-print-section h2 { margin: 0 0 4px; padding-bottom: 6px; border-bottom: 1px solid #dcdcde; font-size: 18px; }
		.lf-print-note { color: #50575e; }
		.lf-print-answer { margin: 0 0 20px; page-break-inside: avoid; break-inside: avoid; }
		.lf-print-question { margin: 0 0 2px; color: #646970; font-size: 13px; font-weight: 600; }
		.lf-print-value { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
		.lf-print-value.is-empty { color: #8c8f94; font-style: italic; }
		/* The score of a quiz, printed under the answers - ruled off, because
		   on a training record it is the line anybody filing this looks for. */
		.lf-print-quiz { margin: 20px 0 0; padding-top: 12px; border-top: 1px solid #dcdcde; page-break-inside: avoid; break-inside: avoid; }
		.lf-print-quiz .lf-print-value { font-size: 16px; font-weight: 700; }
		.lf-print-footer { margin-top: 40px; padding-top: 16px; border-top: 1px solid #dcdcde; color: #646970; font-size: 12px; }

		@media print {
			body { padding: 0; background: #fff; font-size: 12pt; }
			.lf-print-actions { display: none; }
			.lf-print { max-width: none; padding: 0; box-shadow: none; }
			a { color: inherit; text-decoration: none; }
		}
		@page { margin: 18mm; }
		';
	}
}
