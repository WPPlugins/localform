<?php
/**
 * The one place in the free plugin that mentions the paid add-on.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every surface in the free plugin that mentions Pro, and nothing else.
 *
 * This class lives under tight, self-imposed rules, because the two
 * WordPress.org guidelines it sits closest to - 5 (no trialware) and 11
 * (don't hijack the dashboard) - are the ones a promotion is most likely to
 * break:
 *
 * - **It gates nothing.** No feature in the free plugin is limited, disabled,
 *   or dressed up to look limited by anything here. Nothing in this file is a
 *   control, so there are no locked placeholders and no "upgrade to unlock"
 *   buttons to run into while working.
 * - **It has surfaces of its own**: one submenu page under LocalForm, one
 *   notice on LocalForm's own Forms and Responses lists, one card at the foot
 *   of LocalForm's own Settings menu, one line in the footer of LocalForm's
 *   own screens, one link on the plugin's row in Plugins. Never a site-wide
 *   admin notice, never a dashboard widget, never a screen belonging to
 *   WordPress or to another plugin.
 * - **It speaks into another feature's screen exactly once**, and only to
 *   finish an answer that screen had already started: `import_note()` adds a
 *   sentence to the foot of an import report that has just told somebody
 *   their file upload question was dropped. It is a footnote to a report, not
 *   a control where the missing question would have gone, and it says nothing
 *   about the kinds Pro has no answer for either.
 * - **The one thing a visitor can see was asked for first.** `credit_html()`
 *   puts a "Powered by LocalForm" line under a form, and it is off until an
 *   administrator ticks the box in Settings. Guideline 11 draws its line at a
 *   plugin adding its own links to somebody's public pages uninvited, and an
 *   opt-in that defaults to off is the whole of the difference.
 * - **The notice waits until the plugin has actually been used**, and once
 *   dismissed is gone for that user permanently. It also stands aside for the
 *   review request, so the reader is never asked two things at once.
 * - **The quiet surfaces stay quiet.** The settings card and the footer line
 *   are page furniture, not notices: a sentence and a link, in a corner of a
 *   screen that already belongs to this plugin, on every visit rather than
 *   pushed in front of anyone. Neither is dismissible because neither
 *   interrupts anything - `localform_show_promotions` removes them along with
 *   the rest.
 * - **It disappears when Pro is installed**, and a site that wants none of it
 *   can switch the lot off with the `localform_show_promotions` filter.
 * - **It makes no outbound request.** The links are ordinary links to the
 *   author's site: nothing is fetched and no visit is reported.
 * - **The launch discount expires on its own.** A coupon code compiled into a
 *   plugin outlives the offer behind it: someone still running this version
 *   next year would otherwise be reading an advert for a code that stopped
 *   working months ago. `COUPON_ENDS` is the whole safeguard - past that date
 *   every surface below drops back to its evergreen copy by itself, with no
 *   update to ship and nothing to switch off. No price is quoted anywhere
 *   here, for the same reason: a number that can go stale does not belong in
 *   a file that ships to other people's sites.
 *
 * Checking whether Pro is present is not a revival of the `localform_is_pro()`
 * gate removed in 1.4.0. That one decided whether a *feature* ran; this one
 * decides whether an *advert* is shown, and the answer is only ever used to
 * hide it.
 */
class Promotion {

	/**
	 * Where the add-on is sold. The author's own site, not a checkout: the
	 * point of a link is that the reader gets to read before deciding.
	 */
	public const STORE_URL = 'https://localform.dev/#pricing';

	/** What Pro actually does, in the public documentation. */
	public const DOCS_URL = 'https://docs.localform.dev/pro/licensing';

	/** The plugin's own home, for the credit line a site can switch on. */
	public const SITE_URL = 'https://localform.dev/';

	/** The launch discount's code, as typed at checkout. */
	public const COUPON_CODE = 'earlyaccess70off';

	/**
	 * What it takes off the first year, as a whole percentage.
	 *
	 * First year only, and the copy says so. A discount that also came off
	 * every renewal would fix the launch cohort - the people most likely to
	 * stay - at a third of the price for the life of the subscription, which
	 * is a decision this plugin would be making once and living with forever.
	 * Whatever is set here has to match the coupon's own terms in the
	 * Freemius dashboard: this constant advertises the offer, it does not
	 * define it.
	 */
	public const COUPON_PERCENT = 70;

	/**
	 * The last day the discount runs, as `Y-m-d`, read as UTC.
	 *
	 * The offer is bounded by a date rather than by a number of buyers on
	 * purpose: this file cannot know how many codes have been redeemed, so
	 * "the first hundred" would be a claim it has no way to keep. A date it
	 * can keep.
	 */
	public const COUPON_ENDS = '2026-10-31';

	/** Per-user flag: this user has said no. */
	public const DISMISSED_META = 'localform_pro_notice_dismissed';

	/** How many saved forms count as "has actually used this plugin". */
	private const FORMS_BEFORE_NOTICE = 2;

	/**
	 * How many questions on one form make conditional fields worth having.
	 *
	 * Past roughly this length, the questions that do not apply to the person
	 * filling it in are the ones making the form feel long - which is the
	 * problem conditional fields solve.
	 */
	private const QUESTIONS_BEFORE_NOTICE = 8;

	/** How many of the most recent forms are read when looking for a signal. */
	private const FORMS_SCANNED_FOR_SIGNAL = 25;

	/**
	 * How full a form has to be before its maximum is the thing to talk about.
	 *
	 * Not "full": a form that has already hit its maximum has closed, and the
	 * places that were lost while it was shut are lost. The moment a waiting
	 * list is worth hearing about is the one just before that.
	 */
	private const WAITING_LIST_FILL = 0.8;

	/**
	 * The smallest maximum that reads as a capacity rather than a quirk.
	 *
	 * A form capped at one or two is somebody holding a single slot, and one
	 * response would otherwise put it four fifths of the way full.
	 */
	private const WAITING_LIST_MIN_MAX = 5;

	/** How many hand-run exports make a scheduled one worth mentioning. */
	private const EXPORTS_BEFORE_NOTICE = 3;

	/**
	 * Where the tally of hand-run exports is kept.
	 *
	 * Site-local and nothing else: a small integer in this site's own options
	 * table, holding no user, no form and no timestamp, never sent anywhere,
	 * and read only to decide which sentence a notice on this plugin's own
	 * screen leads with. It stops counting at the threshold, so it is written
	 * a handful of times in the life of an install and then never again.
	 */
	public const EXPORT_COUNT_OPTION = 'localform_export_count';

	/**
	 * The only screens the notice ever appears on.
	 *
	 * Both belong to this plugin and both are places somebody is looking at
	 * what their forms are doing rather than in the middle of a job - which
	 * is the moment a pointer is a pointer and not an interruption. The
	 * dismissal is one flag for both, so seeing it twice still only ever
	 * takes one "no".
	 */
	private const NOTICE_SCREENS = [
		'toplevel_page_localform',
		'localform_page_localform-submissions',
	];

	/** The plugin's own screen that never carries the footer line. */
	private const PRO_SCREEN = 'localform_page_localform-pro';

	public static function init(): void {
		// Registered unconditionally and decided inside each callback, so a
		// theme or add-on filtering `localform_show_promotions` after
		// plugins_loaded is still obeyed.
		add_action( 'admin_menu', [ self::class, 'register_menu' ], 20 );
		add_action( 'admin_notices', [ self::class, 'maybe_render_notice' ] );
		add_action( 'admin_post_localform_dismiss_pro_notice', [ self::class, 'dismiss_notice' ] );
		add_action( 'localform_settings_sidebar', [ self::class, 'render_settings_card' ] );
		add_filter( 'admin_footer_text', [ self::class, 'footer_text' ] );
		add_filter( 'plugin_action_links_' . plugin_basename( LOCALFORM_PLUGIN_FILE ), [ self::class, 'plugin_action_links' ] );
	}

	/**
	 * Whether the paid add-on is already installed and running.
	 *
	 * The constant is defined at the top of `localform-pro.php`, so it is set
	 * for any active copy of Pro - licensed or not. An unlicensed one is
	 * Freemius' conversation to have, not this plugin's.
	 */
	public static function is_pro_active(): bool {
		return defined( 'LOCALFORM_PRO_VERSION' );
	}

	/**
	 * Whether this install should be told about Pro at all.
	 *
	 * @return bool
	 */
	public static function should_promote(): bool {
		/**
		 * Filters whether the free plugin mentions the paid add-on anywhere.
		 *
		 * Defaults to true on a plain free install, and to false as soon as Pro
		 * is active - there is nothing left to sell that reader. Return false
		 * and the Pro page, the Forms-list notice and the link on the Plugins
		 * row all disappear: for an agency handing a site to a client, or
		 * anyone who would rather not see it. Nothing else changes - every
		 * feature of this plugin is available either way.
		 *
		 * @since 2.2.0
		 *
		 * @param bool $show Whether to show promotional surfaces.
		 */
		return (bool) apply_filters( 'localform_show_promotions', ! self::is_pro_active() );
	}

	/**
	 * The moment the discount stops being advertised.
	 *
	 * End of the closing day in UTC, so the code is offered for the whole of
	 * `COUPON_ENDS` wherever the reader happens to be rather than expiring at
	 * an hour that depends on the site's timezone.
	 */
	public static function coupon_deadline(): int {
		return (int) strtotime( self::COUPON_ENDS . ' 23:59:59 UTC' );
	}

	/**
	 * Whether the launch discount is still worth mentioning.
	 *
	 * Anything that switches the promotion off switches the discount off with
	 * it - there is no way to end up advertising a price to someone who has
	 * already bought, or to a site that asked for none of this.
	 *
	 * @param int|null $now Point in time to judge against. Defaults to now;
	 *                      tests pass their own so the expiry can be checked
	 *                      without waiting for it.
	 */
	public static function coupon_is_live( ?int $now = null ): bool {
		if ( ! self::should_promote() ) {
			return false;
		}

		return ( $now ?? time() ) <= self::coupon_deadline();
	}

	/**
	 * The closing date, written the way this site writes dates.
	 *
	 * Formatted from midday rather than from the deadline itself: `date_i18n`
	 * shifts a timestamp by the site's offset, and a moment on the stroke of
	 * midnight prints as the following day for half the world.
	 */
	private static function coupon_ends_label(): string {
		return date_i18n( get_option( 'date_format' ), (int) strtotime( self::COUPON_ENDS . ' 12:00:00 UTC' ) );
	}

	/**
	 * How many days of the offer are left, counting today as one of them.
	 *
	 * A date on its own asks the reader to do arithmetic before they can tell
	 * whether it matters; a count says so directly. Rounded up from the
	 * deadline, so the last day reads as "1 day left" rather than as nothing
	 * at all, and floored at zero for the window between the deadline passing
	 * and `coupon_is_live()` being asked again.
	 *
	 * @param int|null $now Point in time to count from. Defaults to now; tests
	 *                      pass their own.
	 */
	public static function coupon_days_left( ?int $now = null ): int {
		$seconds = self::coupon_deadline() - ( $now ?? time() );

		return max( 0, (int) ceil( $seconds / DAY_IN_SECONDS ) );
	}

	/**
	 * The offer's remaining time, in the words the reader gets.
	 */
	private static function coupon_countdown(): string {
		$days = self::coupon_days_left();

		if ( $days <= 1 ) {
			return __( 'Today is the last day.', 'localform' );
		}

		return sprintf(
			/* translators: %s: a number of days, already formatted for this locale. */
			_n( '%s day left.', '%s days left.', $days, 'localform' ),
			number_format_i18n( $days )
		);
	}

	/**
	 * Adds the Pro page to the LocalForm menu, last.
	 */
	public static function register_menu(): void {
		if ( ! self::should_promote() ) {
			return;
		}

		add_submenu_page(
			'localform',
			__( 'LocalForm Pro', 'localform' ),
			__( 'Pro', 'localform' ),
			'manage_options',
			'localform-pro',
			[ self::class, 'render_page' ]
		);
	}

	/**
	 * What the add-on adds, as label => one-line description.
	 *
	 * Kept factual and in step with what Pro ships. A promise here that Pro
	 * does not keep is a false claim, which is a guideline problem as well as
	 * a support one.
	 *
	 * @return array<string, string>
	 */
	private static function features(): array {
		return [
			__( 'Payments', 'localform' ) => __( 'Charge for a registration and take the money at submit - through Stripe, Mollie, or the WooCommerce shop the site already runs.', 'localform' ),
			__( 'Waiting list', 'localform' ) => __( 'Keep taking registrations once a form is full, and give somebody a place from the list when one frees up.', 'localform' ),
			__( 'Group bookings', 'localform' ) => __( 'One person registers their whole party. The maximum counts people rather than bookings, and the price is charged per person.', 'localform' ),
			__( 'Mailing list', 'localform' ) => __( 'Add whoever ticked your newsletter box to Flexmail, Brevo, MailerLite or Mailchimp - nobody who did not.', 'localform' ),
			__( 'Conditional fields', 'localform' ) => __( 'Show a question only when an earlier answer calls for it.', 'localform' ),
			__( 'Build with AI', 'localform' ) => __( 'Describe a form in your own words in the admin and have it built for you, using your own AI provider. Needs WordPress 7.0.', 'localform' ),
			__( 'Multiple event dates', 'localform' ) => __( 'One form for an event that runs on several dates, and a question asking who comes when.', 'localform' ),
			__( 'Multiple event prices', 'localform' ) => __( 'Labelled rates next to the standard price - adults, students, members.', 'localform' ),
			__( 'Attendance lists', 'localform' ) => __( 'One sheet per event date, each holding that session\'s registrants and a column to tick them off on the day.', 'localform' ),
			__( 'Insights', 'localform' ) => __( 'One screen counting every form together: what came in this period against the one before it, which forms are being answered, and which day of the week people fill them in on.', 'localform' ),
			__( 'Scheduled exports', 'localform' ) => __( 'A form\'s responses emailed to the people who need them every day, week or month - no login here required.', 'localform' ),
			__( 'File upload', 'localform' ) => __( 'A question that accepts a document or an image.', 'localform' ),
			__( 'Yes / No field', 'localform' ) => __( 'A single switch, for the one-question opt-ins a checkbox covers awkwardly.', 'localform' ),
			__( 'Field templates', 'localform' ) => __( 'Define a question once and insert it into any form.', 'localform' ),
			__( 'Field name rules', 'localform' ) => __( 'Hold every form to one name for the same question, so an integration keeps receiving the key it expects.', 'localform' ),
			__( 'Prefill from URL', 'localform' ) => __( 'Share a link that arrives with answers already filled in.', 'localform' ),
			__( 'Global webhook fields', 'localform' ) => __( 'Key-value pairs merged into every form\'s webhook payload.', 'localform' ),
			__( 'Events block', 'localform' ) => __( 'A block listing every upcoming event, with a register link per date.', 'localform' ),
			__( 'Elementor widgets', 'localform' ) => __( 'Form and event-listing widgets for Elementor.', 'localform' ),
		];
	}

	/**
	 * Where the line between the two actually falls, job by job.
	 *
	 * A feature list answers "what does Pro have"; this answers the question
	 * somebody on this page is really asking, which is "is what I already have
	 * enough". Each row names a job, says what this plugin does about it, and
	 * says what the add-on does on top - and the free column is written to be
	 * read, not to look thin. A reader who works out from this that they do
	 * not need Pro has been told the truth by the people selling it, which is
	 * worth more than the sale.
	 *
	 * @return array<int, array{job: string, free: string, pro: string}>
	 */
	private static function comparison(): array {
		return [
			[
				'job'  => __( 'Taking registrations for an event', 'localform' ),
				'free' => __( 'Date, time, location and organiser on the form, a maximum that closes it when it is reached, an opening and closing time, and a calendar invitation for whoever signed up.', 'localform' ),
				'pro'  => __( 'The money taken at the same time, a waiting list once it is full, several dates on one form, labelled price tiers, group bookings, and an attendance sheet per date.', 'localform' ),
			],
			[
				'job'  => __( 'Asking a lot of questions', 'localform' ),
				'free' => __( 'A dozen question types plus headings, text blocks and images, a section title that splits the form into steps with a progress bar, and required, placeholder and a length limit where they apply.', 'localform' ),
				'pro'  => __( 'A question that appears only when an earlier answer calls for it, file uploads, a Yes/No switch, and a question saved once and reused on any form.', 'localform' ),
			],
			[
				'job'  => __( 'Getting the answers where you need them', 'localform' ),
				'free' => __( 'A summary per question, CSV and XLSX export, an email per submission, and a webhook posting to Zapier, Make, n8n or Power Automate.', 'localform' ),
				'pro'  => __( 'Responses emailed on a schedule to people with no login here, whoever ticked your newsletter box added to Flexmail, Brevo, MailerLite or Mailchimp, and one screen counting every form together rather than one at a time.', 'localform' ),
			],
			[
				'job'  => __( 'Putting the form on your site', 'localform' ),
				'free' => __( 'A block, a shortcode, a page made for you, an embed for another site, and a QR code for the printed version.', 'localform' ),
				'pro'  => __( 'Elementor widgets, a block listing every upcoming event with a register link per date, and links that arrive with answers already filled in.', 'localform' ),
			],
		];
	}

	/**
	 * The four things somebody asks before buying, answered here rather than
	 * on a page they have to go and find.
	 *
	 * Kept to what is verifiably true of how Pro is sold and what it does when
	 * a licence lapses - see the licensing documentation, which these answers
	 * are a summary of and must not get ahead of.
	 *
	 * @return array<string, string>
	 */
	private static function questions(): array {
		return [
			__( 'Does anything I have now change?', 'localform' ) => __( 'No. Pro is an add-on: it appears inside the screens you already use and adds to them. Your forms, your responses and your settings are untouched by installing it, and this plugin has to stay active for it to run at all.', 'localform' ),
			__( 'Do I need a licence key for the free plugin?', 'localform' ) => __( 'No. There is no sign-up, no key and no trial in the free plugin, and there never will be. A licence key only ever belongs to the paid add-on.', 'localform' ),
			__( 'What happens if I stop paying?', 'localform' ) => __( 'Your data is never touched. Conditional rules, extra dates, uploaded files and everything else stay stored, your forms keep working, and the Pro features simply stop applying until a licence is active again - at which point they come straight back, with nothing to rebuild.', 'localform' ),
			__( 'How many sites does it cover?', 'localform' ) => __( 'That depends on the plan, and a licence can be moved off a site you are done with. The plans and what each covers are on localform.dev.', 'localform' ),
		];
	}

	/**
	 * Pictures of the two Pro features a sentence describes badly.
	 *
	 * Bundled with the plugin, never fetched from localform.dev. An `<img>`
	 * pointing at our own server would report every administrator who opened
	 * this page - their address, their browser, the time they did it - which
	 * is the tracking guideline 7 covers and the opposite of what this plugin
	 * promises everywhere else. A file in `assets/` shows the reader the same
	 * thing and tells us nothing about them.
	 *
	 * Deliberately short, for two reasons. Every install downloads these,
	 * including the many that never open this page, so a screenshot has to
	 * earn its kilobytes by showing something words cannot. And each one has
	 * to be a picture of a feature Pro actually has: a shot of something the
	 * free plugin already does, or of a screen that no longer looks like
	 * that, is a false claim in the same way a wrong line in `features()`
	 * would be. The AI builder is the obvious next one to add.
	 *
	 * `alt` describes the picture for someone who cannot see it; the caption
	 * names the feature for everyone. They differ on purpose - identical text
	 * in both is read out twice.
	 *
	 * @return array<string, array{caption: string, alt: string, width: int, height: int}>
	 */
	private static function screenshots(): array {
		return [
			'pro-conditional-fields.webp' => [
				'caption' => __( 'Conditional fields', 'localform' ),
				'alt'     => __( 'A question in the builder with "Only show this question when" switched on, above a rule reading: session_track equals Afternoon Session.', 'localform' ),
				'width'   => 760,
				'height'  => 480,
			],
			'pro-field-templates.webp'    => [
				'caption' => __( 'Field templates', 'localform' ),
				'alt'     => __( 'The Field Templates screen, showing a saved "How did you hear about us?" dropdown and its options.', 'localform' ),
				'width'   => 730,
				'height'  => 565,
			],
		];
	}

	/**
	 * The Pro page: a description, some pictures and two links, and nothing
	 * that pretends to be a control you cannot use.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap localform-admin-page localform-pro-page">
			<?php Admin::render_brand_strip(); ?>
			<h1><?php esc_html_e( 'LocalForm Pro', 'localform' ); ?></h1>

			<p class="localform-pro-lead">
				<?php esc_html_e( 'Everything in LocalForm is free, unlimited and stays that way - nothing on your site is waiting behind a purchase. Pro is a separate paid add-on, by the same author, for the jobs below.', 'localform' ); ?>
			</p>

			<?php if ( self::coupon_is_live() ) : ?>
				<div class="localform-settings-card localform-pro-card localform-pro-offer">
					<h3>
						<?php
						printf(
							/* translators: %d: the discount as a whole percentage, e.g. 70. */
							esc_html__( 'Launch offer: %d%% off Pro', 'localform' ),
							(int) self::COUPON_PERCENT
						);
						?>
					</h3>
					<p class="localform-pro-offer-lead">
						<?php
						printf(
							/* translators: 1: the discount as a whole percentage, e.g. 70. 2: the last date the offer runs. */
							esc_html__( '%1$d%% off your first year on every Pro plan. Open until %2$s.', 'localform' ),
							(int) self::COUPON_PERCENT,
							esc_html( self::coupon_ends_label() )
						);
						?>
						<strong class="localform-pro-offer-countdown"><?php echo esc_html( self::coupon_countdown() ); ?></strong>
					</p>
					<p class="localform-pro-offer-code">
						<span><?php esc_html_e( 'Use this code at checkout:', 'localform' ); ?></span>
						<code><?php echo esc_html( self::COUPON_CODE ); ?></code>
					</p>
				</div>
			<?php endif; ?>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'What the add-on adds', 'localform' ); ?></h3>
				<ul class="localform-pro-features">
					<?php foreach ( self::features() as $label => $description ) : ?>
						<li>
							<strong><?php echo esc_html( $label ); ?></strong>
							<span><?php echo esc_html( $description ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>

				<p class="localform-pro-trial">
					<?php esc_html_e( 'Pro can be tried for 14 days without a card, and refunded for 14 days after that.', 'localform' ); ?>
				</p>

				<p class="localform-pro-actions">
					<a class="button button-primary" href="<?php echo esc_url( self::STORE_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'See what Pro costs on localform.dev', 'localform' ); ?>
					</a>
					<a class="button" href="<?php echo esc_url( self::DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Read the documentation', 'localform' ); ?>
					</a>
				</p>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'Where the line falls', 'localform' ); ?></h3>
				<p class="localform-pro-compare-lead">
					<?php esc_html_e( 'The same jobs, side by side. If the left-hand column already covers what you do, you do not need the right-hand one.', 'localform' ); ?>
				</p>
				<table class="localform-pro-compare widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'The job', 'localform' ); ?></th>
							<th scope="col"><?php esc_html_e( 'LocalForm, free', 'localform' ); ?></th>
							<th scope="col"><?php esc_html_e( 'What Pro adds on top', 'localform' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( self::comparison() as $row ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $row['job'] ); ?></th>
								<?php // The labels repeat the headings for the narrow layout, where the table stacks and the header row is hidden. ?>
								<td data-label="<?php esc_attr_e( 'LocalForm, free', 'localform' ); ?>"><?php echo esc_html( $row['free'] ); ?></td>
								<td data-label="<?php esc_attr_e( 'What Pro adds on top', 'localform' ); ?>"><?php echo esc_html( $row['pro'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'What it looks like', 'localform' ); ?></h3>
				<div class="localform-pro-shots">
					<?php foreach ( self::screenshots() as $file => $shot ) : ?>
						<figure>
							<img
								src="<?php echo esc_url( LOCALFORM_PLUGIN_URL . 'assets/admin/images/' . $file ); ?>"
								alt="<?php echo esc_attr( $shot['alt'] ); ?>"
								width="<?php echo esc_attr( (string) $shot['width'] ); ?>"
								height="<?php echo esc_attr( (string) $shot['height'] ); ?>"
								loading="lazy"
								decoding="async"
							>
							<figcaption><?php echo esc_html( $shot['caption'] ); ?></figcaption>
						</figure>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'Before you decide', 'localform' ); ?></h3>
				<dl class="localform-pro-faq">
					<?php foreach ( self::questions() as $question => $answer ) : ?>
						<dt><?php echo esc_html( $question ); ?></dt>
						<dd><?php echo esc_html( $answer ); ?></dd>
					<?php endforeach; ?>
				</dl>
				<p class="localform-pro-faq-more">
					<a href="<?php echo esc_url( self::DOCS_URL ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'How licensing and activation work, in full', 'localform' ); ?>
					</a>
				</p>
			</div>

			<div class="localform-settings-card localform-pro-card">
				<h3><?php esc_html_e( 'Already bought it?', 'localform' ); ?></h3>
				<p>
					<?php esc_html_e( 'Pro is not in the WordPress plugin directory - it comes to you as a zip file. Install it under Plugins → Add Plugin → Upload Plugin, activate it, and its features appear inside the screens you already use. Keep this plugin active: Pro is an add-on to it, not a replacement.', 'localform' ); ?>
				</p>
			</div>

			<p class="localform-pro-note">
				<?php esc_html_e( 'LocalForm Pro is sold by the author of this plugin. The links above open localform.dev in a new tab; the plugin itself contacts no server of ours, here or anywhere else.', 'localform' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * What this site has already built that Pro happens to have an answer for.
	 *
	 * Form count says a site has been used; it says nothing about whether the
	 * reader wants any of this. These signals do, and every one of them is
	 * read off work the site has already done rather than out of anything we
	 * track. In the order they are asked, which is the order of how badly the
	 * site looks like it needs the answer:
	 *
	 * - `waiting_list` - a form with a maximum on it that is nearly at that
	 *   maximum. The most time-bound signal here by a distance: once the form
	 *   closes, the people who would have joined a list have already been
	 *   turned away, so this one is worth saying before any of the others.
	 * - `payments` - a form with an event date or a price on it. Taking the
	 *   money at the same time as the registration is the one job Pro does
	 *   that the free plugin cannot do at all.
	 * - `mailing_list` - a tick box that reads like a newsletter sign-up.
	 *   Somebody collecting addresses for a list is going to move them onto
	 *   that list somehow, and by hand is the usual answer.
	 * - `exports` - responses downloaded by hand several times over. The job
	 *   is already being done every week; Pro is offering to stop doing it.
	 * - `conditional` - a form long enough that hiding the questions which do
	 *   not apply would visibly shorten it.
	 *
	 * Deliberately uncached. It runs on two admin screens, for administrators,
	 * behind every other gate in `notice_is_due()` - a transient here would
	 * buy a few queries and cost a staleness bug on a site whose forms have
	 * just changed under it.
	 *
	 * @return string One of the signals above, or '' when nothing stands out.
	 */
	public static function intent_signal(): string {
		global $wpdb;

		$table = Form::table();

		if ( self::has_a_form_filling_up() ) {
			return 'waiting_list';
		}

		// The two tables below are the plugin's own, named from the site
		// prefix plus a plugin constant, so they can never be placeholders,
		// and every user-supplied value goes through prepare(). There is no
		// core API for a custom table and nothing worth caching in a signal
		// read once per admin screen.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$charging = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$table} WHERE event_date IS NOT NULL OR payment_price IS NOT NULL"
		);

		if ( $charging > 0 ) {
			return 'payments';
		}

		$recent = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT fields FROM {$table} ORDER BY updated_at DESC LIMIT %d",
				self::FORMS_SCANNED_FOR_SIGNAL
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$static = Form::static_field_types();
		$words  = self::newsletter_words();

		// Both of the signals below come out of the same pass over the same
		// forms. A newsletter box outranks a long form, so it returns where it
		// is found; a long form is remembered and answered at the end, once
		// the whole scan has had its chance to turn up something better.
		$long = false;

		foreach ( $recent as $json ) {
			$fields = json_decode( (string) $json, true );

			if ( ! is_array( $fields ) ) {
				continue;
			}

			$questions = 0;

			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) ) {
					continue;
				}

				if ( self::is_newsletter_optin( $field, $words ) ) {
					return 'mailing_list';
				}

				// Headings, text and images are not questions, and a form made
				// mostly of them is not the long form this is looking for.
				if ( ! in_array( $field['type'] ?? '', $static, true ) ) {
					++$questions;
				}
			}

			if ( $questions >= self::QUESTIONS_BEFORE_NOTICE ) {
				$long = true;
			}
		}

		if ( (int) get_option( self::EXPORT_COUNT_OPTION, 0 ) >= self::EXPORTS_BEFORE_NOTICE ) {
			return 'exports';
		}

		return $long ? 'conditional' : '';
	}

	/**
	 * Whether any form with a maximum on it is close to reaching it.
	 *
	 * Only forms that are actually keeping their responses are counted: a
	 * form saving nothing has no count for its maximum to be measured
	 * against, and `Submission` would have nothing to join to anyway.
	 *
	 * One grouped query rather than a form-by-form walk, so a site with a
	 * hundred capped forms costs the same as a site with one.
	 */
	private static function has_a_form_filling_up(): bool {
		global $wpdb;

		$forms       = Form::table();
		$submissions = Submission::table();

		// Both tables are the plugin's own, named from the site prefix plus a
		// plugin constant; the two thresholds are class constants passed as
		// placeholders. Nothing here is worth caching: it runs once per
		// admin screen and is answering "has anything changed?".
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$filling = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM (
					SELECT f.id
					FROM {$forms} f
					INNER JOIN {$submissions} s ON s.form_id = f.id
					WHERE f.save_submissions = 1
						AND f.max_submissions >= %d
					GROUP BY f.id, f.max_submissions
					HAVING COUNT(s.id) >= f.max_submissions * %f
				) AS filling",
				self::WAITING_LIST_MIN_MAX,
				self::WAITING_LIST_FILL
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $filling > 0;
	}

	/**
	 * The words that make a tick box a newsletter sign-up.
	 *
	 * Translated rather than hard-coded, because the box on a Dutch form says
	 * "nieuwsbrief" and a list of English words would never see it. Matching
	 * is `stripos`, so the case of the box's own wording does not matter but
	 * an accented letter has to be written the way the form writes it.
	 *
	 * Getting this wrong in either direction is cheap: a word too few means
	 * the notice falls back to its next signal, and a word too many means one
	 * sentence about mailing lists on a screen that already carries a link to
	 * the same page. Nothing is switched on or off by the answer.
	 *
	 * @return list<string>
	 */
	private static function newsletter_words(): array {
		/* translators: A comma-separated list of the words a newsletter sign-up tick box uses. Translate these into the words a form in your language would use, and keep any English ones that are common on sites in your language rather than replacing them. */
		$words = __( 'newsletter, mailing list, subscribe, sign me up, keep me posted', 'localform' );

		$words = array_filter( array_map( 'trim', explode( ',', $words ) ) );

		return array_values( $words );
	}

	/**
	 * Whether one field is a tick box asking to be added to a list.
	 *
	 * Only the two types a sign-up is ever built from. A text question that
	 * happens to mention a newsletter is somebody asking an open question
	 * about one, which is not the same thing at all.
	 *
	 * @param array<string, mixed> $field One sanitized field definition.
	 * @param list<string>         $words What a sign-up calls itself here.
	 */
	private static function is_newsletter_optin( array $field, array $words ): bool {
		if ( ! in_array( $field['type'] ?? '', [ 'consent', 'checkbox' ], true ) ) {
			return false;
		}

		// A consent field carries its wording in `content`, a checkbox in its
		// options, and either can have said it in the label.
		$haystack = implode(
			' ',
			array_merge(
				[ (string) ( $field['label'] ?? '' ), wp_strip_all_tags( (string) ( $field['content'] ?? '' ) ) ],
				array_map( 'strval', (array) ( $field['options'] ?? [] ) )
			)
		);

		foreach ( $words as $word ) {
			if ( false !== stripos( $haystack, $word ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The credit line under a form, when the site has asked for one.
	 *
	 * The only thing in this file a visitor ever sees, and the only one that
	 * had to be asked for first. Guideline 11 draws its line exactly here - a
	 * plugin may not put its own links on somebody's public pages without
	 * permission - so this is off on a fresh install, off after an update,
	 * and stays off until an administrator ticks the box under Settings >
	 * General. Nothing about the form changes when it is off, and nothing
	 * about it changes when it is on beyond one line of text.
	 *
	 * It does not consult `should_promote()`, and that is deliberate.
	 * Everything else in this file is an advert this plugin decided to show,
	 * which is why a filter can call the lot off. This is a line the site
	 * owner asked for by hand: a filter quietly cancelling it would make
	 * their own setting a lie, and a site that changes its mind has the same
	 * tick box to change it back with.
	 *
	 * The link carries nothing - no campaign parameter, no site name, no id.
	 * Whoever follows it arrives at localform.dev as an ordinary visitor, and
	 * we learn nothing about where they came from that any link would not
	 * have told us.
	 */
	public static function credit_html(): string {
		if ( ! Settings::credit_enabled() ) {
			return '';
		}

		return sprintf(
			'<p class="localform-credit">%s</p>',
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( self::SITE_URL ),
				esc_html__( 'Powered by LocalForm', 'localform' )
			)
		);
	}

	/**
	 * What the paid add-on has, out of what an import had to leave behind.
	 *
	 * The one place here that speaks into another feature's screen, and it
	 * earns that by answering a question the reader has just been made to ask.
	 * The import report already tells somebody their file upload question was
	 * dropped and LocalForm has no equivalent; leaving out that an add-on by
	 * the same author does have one is not restraint, it is letting them go
	 * looking somewhere else for it.
	 *
	 * It stays a footnote to the report and never becomes a control. Nothing
	 * is offered in place of the missing question, nothing on the Import
	 * screen is disabled, and the imported form is finished and usable
	 * whatever the reader does with this sentence - it says what exists and
	 * stops. A kind Pro has no answer for is not mentioned: a signature or a
	 * Google Forms grid gets the plain note it always got.
	 *
	 * @param list<string> $kinds Kinds of question left out, as the importers named them.
	 * @return string One sentence, or '' when there is nothing true to say.
	 */
	public static function import_note( array $kinds ): string {
		if ( ! self::should_promote() ) {
			return '';
		}

		// Compared against the same `__()` calls the importers pass in, so a
		// translated site matches on its own translations rather than on
		// English that never reaches it.
		$payments = [
			__( 'payment', 'localform' ),
			__( 'payment total', 'localform' ),
			__( 'card payment', 'localform' ),
		];

		$answers = [];

		foreach ( $kinds as $kind ) {
			if ( __( 'file upload', 'localform' ) === $kind ) {
				$answers['upload'] = __( 'a file upload question', 'localform' );
			}

			if ( in_array( $kind, $payments, true ) ) {
				$answers['payment'] = __( 'payment at submit through Stripe, Mollie or WooCommerce', 'localform' );
			}
		}

		if ( ! $answers ) {
			return '';
		}

		return sprintf(
			/* translators: %s: a list of what the add-on adds, e.g. "a file upload question and payment at submit". */
			__( 'LocalForm Pro, a paid add-on by the same author, has %s. Everything that did come across works without it.', 'localform' ),
			wp_sprintf_l( '%l', array_values( $answers ) )
		);
	}

	/**
	 * Notes that somebody downloaded a form's responses by hand.
	 *
	 * Called from the export handler, and does nothing at all on a site that
	 * has switched promotions off - there is no reason to count something
	 * whose only use is choosing a sentence that will never be shown. It also
	 * stops counting once the threshold is reached, so the option is written
	 * a few times and then left alone for the life of the install.
	 */
	public static function record_export(): void {
		if ( ! self::should_promote() ) {
			return;
		}

		$count = (int) get_option( self::EXPORT_COUNT_OPTION, 0 );

		if ( $count >= self::EXPORTS_BEFORE_NOTICE ) {
			return;
		}

		update_option( self::EXPORT_COUNT_OPTION, $count + 1, false );
	}

	/**
	 * The line the notice leads with, answering the need the site has shown.
	 *
	 * Every version of it describes something Pro really does and repeats that
	 * nothing already on the site changes. The generic one is what a site with
	 * no particular signal gets, and is the line this notice has always used.
	 */
	private static function notice_message( string $signal ): string {
		switch ( $signal ) {
			case 'waiting_list':
				return __( 'One of your forms is nearly at its maximum. LocalForm Pro keeps a full form open instead of closing it: the next person is told they are on the waiting list and where they stand, and you can give them the place when somebody drops out. Everything you have now stays free.', 'localform' );

			case 'payments':
				return __( 'You have a form with an event date or a price on it. LocalForm Pro can take the payment at the same time as the registration - through Stripe, Mollie or your own WooCommerce shop, into your own account, with no cut for us. Everything you have now stays free.', 'localform' );

			case 'mailing_list':
				return __( 'One of your forms asks people to join a mailing list. LocalForm Pro puts whoever ticked that box - and nobody who did not - straight onto your list at Flexmail, Brevo, MailerLite or Mailchimp. Everything you have now stays free.', 'localform' );

			case 'exports':
				return __( 'You have exported responses by hand a few times now. LocalForm Pro can email a form\'s responses to the people who need them every day, week or month, without any of them logging in here. Everything you have now stays free.', 'localform' );

			case 'conditional':
				return __( 'One of your forms is getting long. LocalForm Pro adds conditional fields, so a question only appears when an earlier answer calls for it. Everything you have now stays free.', 'localform' );

			default:
				return __( 'Need conditional questions, file uploads, or a form built for you by AI? LocalForm Pro is a paid add-on that adds them. Everything you have now stays free.', 'localform' );
		}
	}

	/**
	 * Whether the Forms-list notice is due for the current user.
	 *
	 * Deliberately narrow: the right screen, an administrator, a site that has
	 * built something with the plugin already, and a user who has not said no.
	 */
	public static function notice_is_due(): bool {
		if ( ! self::should_promote() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->id, self::NOTICE_SCREENS, true ) ) {
			return false;
		}

		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return false;
		}

		// One ask per screen. The review request is on the rarer schedule and
		// asks for something this plugin needs rather than something it sells,
		// so where both are due it goes first and this one waits for the next
		// visit. Two notices stacked on one screen is the dashboard-hijacking
		// this file exists to avoid, whatever either of them says.
		if ( Review_Request::notice_is_due() ) {
			return false;
		}

		// Not on day one. Someone still finding their way around the builder is
		// being sold to before they know whether they want the free version.
		// Either this site has built something Pro has an answer for - which is
		// a reason to mention it whatever the form count - or it has simply
		// been used enough that a pointer is not an interruption.
		return '' !== self::intent_signal() || Form::count() >= self::FORMS_BEFORE_NOTICE;
	}

	/**
	 * One line on the Forms list, with a way out that sticks.
	 *
	 * Not `is-dismissible`: core's × hides a notice for the page view only,
	 * and an × that brings the notice back tomorrow is worse than no ×. The
	 * link below posts the dismissal and it is remembered for good.
	 */
	public static function maybe_render_notice(): void {
		if ( ! self::notice_is_due() ) {
			return;
		}

		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=localform_dismiss_pro_notice' ),
			'localform_dismiss_pro_notice'
		);
		?>
		<div class="notice notice-info localform-pro-notice">
			<p>
				<?php echo esc_html( self::notice_message( self::intent_signal() ) ); ?>
				<?php if ( self::coupon_is_live() ) : ?>
					<strong>
						<?php
						printf(
							/* translators: 1: the discount as a whole percentage, e.g. 70. 2: the last date the offer runs. */
							esc_html__( 'It is %1$d%% off until %2$s.', 'localform' ),
							(int) self::COUPON_PERCENT,
							esc_html( self::coupon_ends_label() )
						);
						?>
					</strong>
				<?php endif; ?>
			</p>
			<p class="localform-pro-notice-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-pro' ) ); ?>"><?php esc_html_e( 'See what Pro adds', 'localform' ); ?></a>
				<a class="localform-pro-notice-dismiss" href="<?php echo esc_url( $dismiss_url ); ?>"><?php esc_html_e( 'Don\'t show this again', 'localform' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Remembers that this user does not want to be told about Pro again.
	 */
	public static function dismiss_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'localform' ), '', [ 'response' => 403 ] );
		}

		check_admin_referer( 'localform_dismiss_pro_notice' );

		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=localform' ) );
		exit;
	}

	/**
	 * Whether the screen being rendered is one of this plugin's own.
	 *
	 * The footer line is the one surface here that is not tied to a single
	 * screen, so this is the boundary that keeps it honest: LocalForm's own
	 * pages and nothing else. `toplevel_page_localform` is the Forms list;
	 * every other page in the menu is `localform_page_<slug>`, including any
	 * an add-on hangs off it. The Pro page itself is left out - a footer
	 * pointing at the page you are already reading is noise.
	 */
	private static function is_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || self::PRO_SCREEN === $screen->id ) {
			return false;
		}

		return 'toplevel_page_localform' === $screen->id
			|| str_starts_with( $screen->id, 'localform_page_' );
	}

	/**
	 * What the add-on adds, in one line.
	 *
	 * The jobs people come looking for, named rather than counted: "adds 11
	 * features" tells a reader nothing about whether any of them is the one
	 * they need. Shared by the two quiet surfaces below so they cannot drift
	 * apart, and short enough to sit in a footer without wrapping.
	 *
	 * Mailing lists earn their place here over something more impressive
	 * because "can it add people to Mailchimp?" is a question somebody arrives
	 * already asking, and a line that does not answer it sends them away.
	 */
	private static function summary(): string {
		return __( 'Payments, mailing lists, conditional fields, file uploads, and a form built for you by AI.', 'localform' );
	}

	/**
	 * The line at the foot of LocalForm's own screens.
	 *
	 * Replaces core's "Thank you for creating with WordPress" on this plugin's
	 * pages only - the footer is the quietest piece of furniture on a screen,
	 * which is why it can carry this on every visit without ever being in
	 * anybody's way. It is a sentence and a link: nothing to dismiss, nothing
	 * that moves, and nothing that stops the reader doing what they came for.
	 *
	 * The incoming text is replaced rather than appended to, core's
	 * `#footer-thankyou` span and all - that span is italicised, which is a
	 * flourish that suits a thank-you and not a sentence with a link in it.
	 * The class on the replacement is what `admin.css` reserves room for: see
	 * `#wpwrap:has(.localform-footer-note)` there for why a longer line needs
	 * the page to give up space rather than the footer to take it.
	 *
	 * @param string $text The footer text WordPress would otherwise print.
	 * @return string
	 */
	public static function footer_text( $text ) {
		if ( ! self::should_promote() || ! current_user_can( 'manage_options' ) || ! self::is_own_screen() ) {
			return $text;
		}

		$link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=localform-pro' ) ),
			esc_html__( 'See what Pro adds', 'localform' )
		);

		if ( self::coupon_is_live() ) {
			$link = sprintf(
				/* translators: 1: link reading "See what Pro adds". 2: the discount as a whole percentage, e.g. 70. */
				esc_html__( '%1$s - %2$d%% off while the launch offer lasts.', 'localform' ),
				$link,
				(int) self::COUPON_PERCENT
			);
		}

		return sprintf(
			'<span class="localform-footer-note">%s</span>',
			sprintf(
				/* translators: 1: one line naming what the Pro add-on adds. 2: a link reading "See what Pro adds". */
				esc_html__( 'LocalForm is free and unlimited. LocalForm Pro is a paid add-on by the same author: %1$s %2$s', 'localform' ),
				esc_html( self::summary() ),
				$link
			)
		);
	}

	/**
	 * A card at the foot of the Settings page's section menu.
	 *
	 * Below the sections, not among them: it is not a section, it does not
	 * pretend to be one, and nothing on the Settings page is missing or
	 * disabled because of it. Settings is where somebody goes when they are
	 * looking for the plugin to do something it might not do yet, which is the
	 * one screen where "there is an add-on" answers a question the reader is
	 * already asking.
	 *
	 * Rendered on `localform_settings_sidebar`, so the whole card comes and
	 * goes with `localform_show_promotions` like every other surface here.
	 */
	public static function render_settings_card(): void {
		if ( ! self::should_promote() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="localform-settings-sidebar-pro">
			<p class="localform-settings-sidebar-pro-title"><?php esc_html_e( 'LocalForm Pro', 'localform' ); ?></p>
			<p class="localform-settings-sidebar-pro-text"><?php echo esc_html( self::summary() ); ?></p>
			<?php if ( self::coupon_is_live() ) : ?>
				<p class="localform-settings-sidebar-pro-offer">
					<?php
					printf(
						/* translators: 1: the discount as a whole percentage, e.g. 70. 2: the last date the offer runs. */
						esc_html__( '%1$d%% off until %2$s.', 'localform' ),
						(int) self::COUPON_PERCENT,
						esc_html( self::coupon_ends_label() )
					);
					?>
				</p>
			<?php endif; ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=localform-pro' ) ); ?>">
				<?php esc_html_e( 'See what Pro adds', 'localform' ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Adds "Get Pro" to the plugin's own row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Existing action links.
	 * @return array<int|string, string>
	 */
	public static function plugin_action_links( array $links ): array {
		if ( ! self::should_promote() ) {
			return $links;
		}

		$links[] = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'admin.php?page=localform-pro' ) ),
			esc_html__( 'Get Pro', 'localform' )
		);

		return $links;
	}
}
