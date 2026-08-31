<?php
/**
 * The Import screen.
 *
 * One screen holding every source there is: the forms another plugin left in
 * the database, and a box for a Google Forms link.
 *
 * A source that found nothing is still given its card, saying so. Hiding it
 * reads as the feature not existing - somebody who came here to move their
 * Contact Form 7 forms across and sees only Google Forms concludes the wrong
 * thing, and has no way to find out otherwise. A card that says "no Contact
 * Form 7 forms were found on this site" answers the question they actually
 * arrived with.
 *
 * Everything imported lands as a draft, and the screen says so before the
 * button is pressed rather than afterwards. The report that follows is the
 * other half of that promise: a question the parser could not bring across is
 * named here, so the reader knows what to add by hand instead of discovering
 * it missing when someone fills the form in.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Import_Page {

	/** The screen's menu slug. */
	public const SLUG = 'localform-import';

	/** How long a report survives the redirect that carries it. */
	private const REPORT_TTL = 300;

	public static function init(): void {
		add_action( 'admin_post_localform_import_forms', [ self::class, 'handle' ] );
	}

	/**
	 * Registers the screen.
	 *
	 * Called from `Admin::register_menus()` rather than hooked separately, so
	 * it lands where it belongs in the menu - beside Add New, which is the
	 * other way of starting a form - instead of after whatever registered last.
	 */
	public static function register_menu(): void {
		add_submenu_page(
			'localform',
			__( 'Import Forms', 'localform' ),
			__( 'Import', 'localform' ),
			Capabilities::MANAGE,
			self::SLUG,
			[ self::class, 'render' ]
		);
	}

	/** This screen's address. */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public static function render(): void {
		if ( ! Capabilities::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		$sources = Importer::sources();
		?>
		<div class="wrap localform-admin-page localform-import-page">
			<?php Admin::render_brand_strip(); ?>
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Import forms', 'localform' ); ?></h1>
			<hr class="wp-header-end">

			<?php self::render_report(); ?>

			<p class="description localform-import-intro">
				<?php esc_html_e( 'Brings the questions across, not the responses. Every imported form arrives as a draft with a page of its own, so nothing is live until you have read it through and published it.', 'localform' ); ?>
			</p>

			<?php foreach ( $sources as $source ) : ?>
				<?php self::render_source( $source ); ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * One source's card.
	 */
	private static function render_source( Importer_Source $source ): void {
		?>
		<div class="localform-settings-card localform-import-card">
			<h3><?php echo esc_html( $source->label() ); ?></h3>
			<p class="description"><?php echo esc_html( $source->description() ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="localform-form-settings">
				<?php wp_nonce_field( 'localform_import_forms', 'localform_import_nonce' ); ?>
				<input type="hidden" name="action" value="localform_import_forms">
				<input type="hidden" name="source" value="<?php echo esc_attr( $source->slug() ); ?>">

				<?php if ( ! $source->is_available() ) : ?>
					<p class="localform-import-empty">
						<?php
						printf(
							/* translators: %s: the name of the plugin being imported from. */
							esc_html__( 'No %s forms were found on this site. If they are on another site, import them there, or move them across first.', 'localform' ),
							esc_html( $source->label() )
						);
						?>
					</p>
				<?php elseif ( 'paste' === $source->mode() ) : ?>
					<?php $field_id = 'localform-import-' . $source->slug(); ?>
					<p>
						<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $source->paste_label() ); ?></label>
						<textarea id="<?php echo esc_attr( $field_id ); ?>" name="reference" rows="3" class="large-text code" required placeholder="https://docs.google.com/forms/d/e/.../viewform"></textarea>
					</p>
					<?php submit_button( __( 'Import this form', 'localform' ), 'primary', 'submit', false ); ?>
				<?php else : ?>
					<fieldset class="localform-import-list">
						<legend class="screen-reader-text"><?php esc_html_e( 'Forms to import', 'localform' ); ?></legend>
						<?php foreach ( $source->available_forms() as $id => $title ) : ?>
							<?php $box_id = 'localform-import-' . $source->slug() . '-' . $id; ?>
							<label class="localform-import-choice" for="<?php echo esc_attr( $box_id ); ?>">
								<input type="checkbox" id="<?php echo esc_attr( $box_id ); ?>" name="reference[]" value="<?php echo esc_attr( (string) $id ); ?>">
								<?php echo esc_html( $title ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php submit_button( __( 'Import selected forms', 'localform' ), 'primary', 'submit', false ); ?>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/**
	 * What the last import did, if it was this user's and it was just now.
	 */
	private static function render_report(): void {
		$report = get_transient( self::report_key() );

		if ( ! is_array( $report ) || empty( $report ) ) {
			return;
		}

		delete_transient( self::report_key() );

		$imported = (array) ( $report['imported'] ?? [] );
		$errors   = (array) ( $report['errors'] ?? [] );
		$notes    = (array) ( $report['notes'] ?? [] );
		$kinds    = array_values( array_unique( (array) ( $report['kinds'] ?? [] ) ) );

		if ( $imported ) {
			?>
			<div class="notice notice-success">
				<p><strong><?php esc_html_e( 'Imported as drafts', 'localform' ); ?></strong></p>
				<ul class="localform-import-results">
					<?php foreach ( $imported as $form ) : ?>
						<li>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-edit&form_id=' . (int) $form['form_id'] ) ); ?>">
								<?php echo esc_html( (string) $form['title'] ); ?>
							</a>
							&mdash;
							<?php
							printf(
								/* translators: %s: number of questions imported. */
								esc_html( _n( '%s question', '%s questions', (int) $form['questions'], 'localform' ) ),
								esc_html( number_format_i18n( (int) $form['questions'] ) )
							);
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}

		if ( $notes ) {
			?>
			<div class="notice notice-warning">
				<p><strong><?php esc_html_e( 'What did not come across', 'localform' ); ?></strong></p>
				<ul class="localform-import-results">
					<?php foreach ( $notes as $note ) : ?>
						<li><?php echo esc_html( (string) $note ); ?></li>
					<?php endforeach; ?>
				</ul>
				<?php $pro_note = Promotion::import_note( $kinds ); ?>
				<?php if ( '' !== $pro_note ) : ?>
					<p class="localform-import-pro-note">
						<?php echo esc_html( $pro_note ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-pro' ) ); ?>"><?php esc_html_e( 'See what Pro adds', 'localform' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
			<?php
		}

		if ( $errors ) {
			?>
			<div class="notice notice-error">
				<ul class="localform-import-results">
					<?php foreach ( $errors as $error ) : ?>
						<li><?php echo esc_html( (string) $error ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<?php
		}
	}

	/**
	 * Runs the import and comes back to this screen with a report.
	 */
	public static function handle(): void {
		if ( ! Capabilities::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized.', 'localform' ) );
		}

		check_admin_referer( 'localform_import_forms', 'localform_import_nonce' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
		$slug = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '';

		// A list source posts a box of ids; a paste source posts one block of
		// text, which must survive with its line breaks and its URL intact.
		$raw = $_POST['reference'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- each value is unslashed and sanitized below.

		$references = is_array( $raw )
			? array_map( 'sanitize_text_field', array_map( 'wp_unslash', $raw ) )
			: [ sanitize_textarea_field( wp_unslash( (string) $raw ) ) ];
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$references = array_values( array_filter( array_map( 'trim', $references ), fn( $value ) => '' !== $value ) );

		$report = [
			'imported' => [],
			'notes'    => [],
			'kinds'    => [],
			'errors'   => [],
		];

		if ( empty( $references ) ) {
			$report['errors'][] = __( 'Nothing was selected to import.', 'localform' );
		}

		foreach ( $references as $reference ) {
			try {
				$result = Importer::import( $slug, $reference );

				$report['imported'][] = [
					'form_id'   => $result['form_id'],
					'title'     => $result['title'],
					'questions' => $result['questions'],
				];
				$report['notes']      = array_merge( $report['notes'], $result['notes'] );
				$report['kinds']      = array_merge( $report['kinds'], $result['skipped_kinds'] );
			} catch ( \Exception $e ) {
				$report['errors'][] = $e->getMessage();
			}
		}

		set_transient( self::report_key(), $report, self::REPORT_TTL );

		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Where this user's report is kept between the import and the screen that
	 * shows it. Per user, so two administrators importing at once never read
	 * each other's.
	 */
	private static function report_key(): string {
		return 'localform_import_report_' . get_current_user_id();
	}
}
