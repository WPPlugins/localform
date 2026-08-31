<?php
/**
 * What one import source has to answer.
 *
 * A source knows how to turn somebody else's idea of a form into this
 * plugin's: it lists what it can see, and it converts one of those into a
 * definition {@see Importer::definition_to_form()} can save. It never writes
 * anything itself, and it never reads a request - the screen hands it a single
 * reference string and takes back a definition.
 *
 * Two shapes exist, and `mode()` says which:
 *
 * - `list`  - the forms are already on this site (another plugin's posts), so
 *             the source can enumerate them and the reference is one of their
 *             ids.
 * - `paste` - the form lives somewhere else, so there is nothing to enumerate
 *             and the reference is whatever the user pasted in.
 *
 * @package LocalForm
 */

namespace LocalForm;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Importer_Source {

	/** Machine name, used in the URL and in `localform_importers`. */
	abstract public function slug(): string;

	/** What the source is called, in the reader's language. */
	abstract public function label(): string;

	/** One sentence: what gets imported, and from where. */
	abstract public function description(): string;

	/**
	 * Turns one source form into a form definition.
	 *
	 * Only `fields` is required of an implementation; a source with no title,
	 * no description or nothing to report may leave those out.
	 *
	 * @param string $reference A form id from `available_forms()`, or the text
	 *                          the user pasted for a `paste` source.
	 * @return array{title?: string, description?: string, fields: array<int, array<string, mixed>>, notes?: list<string>}
	 * @throws \Exception If the reference cannot be read as a form.
	 */
	abstract public function to_definition( string $reference ): array;

	/**
	 * Whether this source has anything to offer on this site.
	 *
	 * A `list` source answers false when it finds no forms of its own, so the
	 * screen shows only what the reader can actually act on. A `paste` source
	 * is always available: there is nothing to detect.
	 */
	public function is_available(): bool {
		return 'paste' === $this->mode() || ! empty( $this->available_forms() );
	}

	/**
	 * `list` or `paste`. See the class comment.
	 */
	public function mode(): string {
		return 'list';
	}

	/**
	 * The forms this source can see, as id => title.
	 *
	 * @return array<int|string, string>
	 */
	public function available_forms(): array {
		return [];
	}

	/**
	 * What to write above the box on a `paste` source's screen.
	 */
	public function paste_label(): string {
		return __( 'Paste it here', 'localform' );
	}

	/**
	 * The kinds of question this source had to leave out, as they were named.
	 *
	 * Collected as `skipped()` writes each note, because the notes themselves
	 * are finished sentences and reading a kind back out of one would be
	 * guesswork. The screen uses this to say something true about the import
	 * as a whole - see `Import_Page::render_report()` - which is a job no
	 * single note can do.
	 *
	 * @var list<string>
	 */
	private array $skipped_kinds = [];

	/**
	 * What this source left out over the imports it has run, named once each.
	 *
	 * @return list<string>
	 */
	public function skipped_kinds(): array {
		return array_values( array_unique( $this->skipped_kinds ) );
	}

	/**
	 * A question this source has and LocalForm does not, written down for the
	 * person who will wonder where it went.
	 *
	 * Deliberately plain: it says what happened and stops. Nothing here sells
	 * anything, including the questions the paid add-on happens to have -
	 * a promotion never sits where a feature would be.
	 *
	 * @param string $label The question's own wording, as the source had it.
	 * @param string $kind  What kind of question it was, in the reader's language.
	 */
	protected function skipped( string $label, string $kind ): string {
		$this->skipped_kinds[] = $kind;

		$label = trim( $label );

		if ( '' === $label ) {
			return sprintf(
				/* translators: %s: kind of question, e.g. "file upload". */
				__( 'A %s question was left out - LocalForm has no question of that kind.', 'localform' ),
				$kind
			);
		}

		return sprintf(
			/* translators: 1: the question's wording, 2: kind of question, e.g. "file upload". */
			__( '"%1$s" was left out - it is a %2$s question, which LocalForm has no equivalent for.', 'localform' ),
			$label,
			$kind
		);
	}

	/**
	 * A question that came across as something else, written down for the same
	 * reason.
	 *
	 * @param string $label The question's own wording.
	 * @param string $as    What it became, in the reader's language.
	 */
	protected function converted( string $label, string $as ): string {
		return sprintf(
			/* translators: 1: the question's wording, 2: the LocalForm question type it became. */
			__( '"%1$s" came across as a %2$s question - check it reads the way you want.', 'localform' ),
			trim( $label ),
			$as
		);
	}
}
