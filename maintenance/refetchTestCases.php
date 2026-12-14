<?php

namespace MediaWiki\Extension\DiscussionTools\Maintenance;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\TextContent;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Json\FormatJson;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Parsoid\DOM\Document;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Utils\DOMCompat;
use Wikimedia\Parsoid\Utils\DOMUtils;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

/**
 * Fetch the test case HTML again from the source each test case came from.
 *
 * Parsoid test cases are fetched from the Parsoid REST API. The source revision is read
 * from the <html about="…/Special:Redirect/revision/N"> attribute. If the top-level sections
 * of the test case are a part of the page, only these sections are kept.
 *
 * Legacy (oldparser) test cases are fetched with action=parse&prop=parseroutput (T428786),
 * which exposes the wikitext parser output before the OutputTransform pipeline runs. The source
 * revision is taken from the corresponding Parsoid test case, or the LEGACY_SOURCES constant.
 * The fetched HTML is stored as-is, without a <div class="mw-parser-output"> wrapper.
 *
 * Synthetic test cases (which have no production source) can have a .wikitext source file next to
 * the HTML; they are recreated by saving it to a page on the local wiki and fetching the rendered
 * HTML back. See tests/cases/LOCAL_WIKI.md.
 */
class RefetchTestCases extends Maintenance {

	private const PRODUCTION_HOST_REGEX =
		'/^[a-z0-9-]+\.(wikipedia|wiktionary|wikibooks|wikinews|wikiquote|wikisource|wikiversity|wikivoyage|' .
		'wikimedia|wikidata|mediawiki)\.org$/';

	/**
	 * Test cases that must not be fetched again, because the current HTML does not test the same thing
	 */
	private const SKIPPED_CASES = [
		'cases/ar-no-paragraph-parsoid/ar-no-paragraph-parsoid.html' =>
			'Most comments come from a transcluded page that has since been archived',
		'cases/ar-no-paragraph-oldparser/ar-no-paragraph-oldparser.html' =>
			'Most comments come from a transcluded page that has since been archived',
		'cases/en-bigafd-parsoid/en-bigafd-parsoid.html' =>
			'The transcluded discussion pages have changed a lot since the test case was made',
		'cases/transclusions3/transclusions3.html' =>
			'Current Parsoid HTML does not have the partially template-generated comments (T289873)',
		'cases/transclusions4/transclusions4.html' =>
			'Current Parsoid HTML does not have the partially template-generated comments (T289873)',
	];

	/**
	 * Sources for legacy (oldparser) test cases that don't have a corresponding Parsoid test case.
	 * Test cases without an entry here and without a Parsoid test are skipped (they have no known
	 * production source).
	 *
	 * @var array<string, array{host: string, revId?: int, title?: string, variant?: string, replace?: array}>
	 */
	private const LEGACY_SOURCES = [
		'cases/wrappers2-oldparser/wrappers2-oldparser.html' => [
			'host' => 'en.wikipedia.org',
			'revId' => 1058459889,
			'replace' => [
				'/^.*(?=<h2 data-mw-anchor="The_Signpost:_29_August_2021")/s',
				"\n\n<!-- Content omitted here to simplify the test case -->\n\n",
			]
		],
		'cases/double-signature1/double-signature1.html' => [
			'host' => 'en.wikipedia.org',
			'revId' => 1002108637,
		],
		'cases/double-signature2/double-signature2.html' => [
			'host' => 'en.wikipedia.org',
			'revId' => 1009060583,
		],
		'cases/unclosed-font/unclosed-font.html' => [
			'host' => 'nl.wikipedia.org',
			'revId' => 57970619,
		],
		'cases/sr-cyrl/sr-cyrl.html' => [
			'host' => 'sr.wikipedia.org',
			'title' => 'Википедија:Трг/Архива/Техника/35',
			'variant' => 'sr-ec',
		],
		'cases/sr-latn/sr-latn.html' => [
			'host' => 'sr.wikipedia.org',
			'title' => 'Википедија:Трг/Архива/Техника/35',
			'variant' => 'sr-el',
		],
		'cases/fake-headings/fake-headings.html' => [
			'host' => 'pl.wikipedia.org',
			'title' => 'Wikipedia:Propozycje_do_Artykułów_na_Medal/Apostoł_Pawieł',
		],
	];

	private const USER_AGENT =
		'DiscussionTools test case refetch (https://www.mediawiki.org/wiki/Extension:DiscussionTools)';

	/** Prefix of the local wiki page titles used for test cases that have no title in the listings */
	private const LOCAL_PAGE_PREFIX = 'DiscussionTools test cases/';

	/**
	 * Map of test case file to .wikitext source (both relative to tests/), for cases whose source
	 * is not named after them because several cases share a single file.
	 */
	private const WIKITEXT_SOURCES = [
		'cases/dt-tags-oldparser/dt-tags-oldparser.html' =>
			'cases/dt-tags-oldparser/dt-tags.wikitext',
		'cases/dt-tags-parsoid/dt-tags-parsoid.html' =>
			'cases/dt-tags-oldparser/dt-tags.wikitext',
		'cases/heading-style-oldparser/heading-style-oldparser.html' =>
			'cases/heading-style-oldparser/heading-style.wikitext',
		'cases/heading-style-parsoid/heading-style-parsoid.html' =>
			'cases/heading-style-oldparser/heading-style.wikitext',
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Fetch the DiscussionTools test case HTML again from production' );
		$this->addOption( 'dry-run', 'Show the test cases and URLs, but do not fetch or write anything' );
		$this->addArg( 'case', 'Only fetch these test case files (path relative to tests/)', false, true );
	}

	public function execute() {
		$testsDir = dirname( __DIR__ ) . '/tests';
		$only = $this->getArgs();
		$listingTitles = $this->getListingTitles( "$testsDir/cases" );

		foreach ( $this->getTestCaseFiles( $testsDir ) as $relPath ) {
			if ( $only && !in_array( $relPath, $only, true ) ) {
				continue;
			}
			$path = "$testsDir/$relPath";
			$oldHtml = file_get_contents( $path );
			$oldDoc = DOMUtils::parseHTML( $oldHtml );

			$wikitext = $this->getLocalWikitext( $relPath, $testsDir );
			if ( $wikitext !== null ) {
				// Synthetic test case: recreate it on the local wiki, under the page title from the
				// test case listings if one exists, or a title derived from the fixture path otherwise
				$title = $listingTitles[$relPath]
					?? self::LOCAL_PAGE_PREFIX . preg_replace( '/\.html$/', '', basename( $relPath ) );
				$this->output( "$relPath\n  Local page: $title\n" );
				if ( isset( self::SKIPPED_CASES[$relPath] ) ) {
					$this->output( '  Skipped: ' . self::SKIPPED_CASES[$relPath] . "\n" );
					continue;
				}
				if ( $this->hasOption( 'dry-run' ) ) {
					continue;
				}
				$revId = $this->createLocalPage( $title, $wikitext, $relPath );
				if ( $revId === null ) {
					continue;
				}
				if ( $this->isParsoidHtml( $oldDoc ) ) {
					$url = $this->getWikiServerUrl() . "/rest.php/v1/revision/$revId/html";
					$fetcher = fn () => $this->fetch( $url );
				} else {
					$url = $this->getWikiServerUrl() . '/api.php';
					$fetcher = fn () => $this->fetchLegacyParserOutput( [
						'local' => true,
						'title' => $title,
					] );
				}
			} elseif ( $this->isParsoidHtml( $oldDoc ) ) {
				$url = $this->getSourceUrl( $oldDoc );
				if ( !$url ) {
					continue;
				}
				$fetcher = fn () => $this->fetch( $url );
			} else {
				$source = $this->getLegacySource( $relPath, $testsDir );
				if ( !$source ) {
					// No known production source (synthetic test case)
					continue;
				}
				$url = $this->getLegacySourceUrl( $source );
				$fetcher = fn () => $this->fetchLegacyParserOutput( $source );
			}

			$this->output( "$relPath\n  $url\n" );
			if ( isset( self::SKIPPED_CASES[$relPath] ) ) {
				$this->output( '  Skipped: ' . self::SKIPPED_CASES[$relPath] . "\n" );
				continue;
			}
			if ( $this->hasOption( 'dry-run' ) ) {
				continue;
			}

			$newHtml = $fetcher();
			if ( $newHtml === null ) {
				continue;
			}
			$newDoc = DOMUtils::parseHTML( $newHtml );

			// Sections are Parsoid-specific; legacy parser output is not trimmed
			$sectionIds = $this->isParsoidHtml( $oldDoc )
				? $this->getSectionIds( DOMCompat::getBody( $oldDoc ) )
				: [];
			if ( $sectionIds && $sectionIds !== $this->getSectionIds( DOMCompat::getBody( $newDoc ) ) ) {
				// The test case can be a part of the page
				$sections = $this->findSections( $newDoc, $sectionIds );
				if ( $sections ) {
					$newHtml = $this->keepSections( $newHtml, $sections );
					$newDoc = DOMUtils::parseHTML( $newHtml );
					$this->output( "  Kept sections " . implode( ', ', $sectionIds ) . "\n" );
				} else {
					$this->output( "  Warning: sections changed, kept the whole page\n" );
				}
			}

			// Ensure the file ends with exactly one newline
			$newHtml = rtrim( $newHtml, "\r\n" ) . "\n";

			$oldText = $this->getNormalizedText( $oldDoc );
			$newText = $this->getNormalizedText( $newDoc );
			if ( $oldText !== $newText ) {
				// Templates are expanded at their current version, or the test case was edited by hand
				$this->output( '  Warning: text content changed (' . mb_strlen( $oldText ) . ' to ' .
					mb_strlen( $newText ) . " characters), check the diff\n" );
			}

			// These metadata change often, avoid updating files if not needed
			$ignored = '/http-equiv="x-mediawiki-render-id" content="[^"]+"|data-mw-parsoid-version="[^"]+"/';
			if ( preg_replace( $ignored, '', $oldHtml ) === preg_replace( $ignored, '', $newHtml ) ) {
				$this->output( "  Unchanged except for metadata, skipping\n" );
				continue;
			}

			file_put_contents( $path, $newHtml );
		}

		$this->output(
			"\nTo update the expected outputs, run the PHP tests with DISCUSSIONTOOLS_OVERWRITE_TESTS=1 " .
			"(see tests/cases/README.txt).\n"
		);
	}

	/**
	 * Get the input HTML files of all test cases, from the "dom" keys in tests/cases/*.json.
	 *
	 * @return string[] Paths relative to tests/
	 */
	private function getTestCaseFiles( string $testsDir ): array {
		$files = [];
		foreach ( glob( "$testsDir/cases/*.json" ) as $jsonFile ) {
			$cases = FormatJson::decode( file_get_contents( $jsonFile ), true );
			if ( !is_array( $cases ) ) {
				continue;
			}
			foreach ( $cases as $case ) {
				if ( is_array( $case ) && isset( $case['dom'] ) && str_ends_with( $case['dom'], '.html' ) ) {
					$files[] = $case['dom'];
				}
			}
		}
		$files = array_unique( $files );
		sort( $files );
		return $files;
	}

	/**
	 * Get the wikitext source of a test case, if it has one (a .wikitext file with the same name
	 * as the HTML file, in the same directory).
	 */
	private function getLocalWikitext( string $relPath, string $testsDir ): ?string {
		if ( isset( self::WIKITEXT_SOURCES[$relPath] ) ) {
			$source = "$testsDir/" . self::WIKITEXT_SOURCES[$relPath];
			return is_file( $source ) ? file_get_contents( $source ) : null;
		}
		$wikitextFile = preg_replace( '/\.html$/', '.wikitext', "$testsDir/$relPath" );
		return is_file( $wikitextFile ) ? file_get_contents( $wikitextFile ) : null;
	}

	/**
	 * Base URL (including the script path) of the wiki this script is running against.
	 */
	private function getWikiServerUrl(): string {
		$config = $this->getServiceContainer()->getMainConfig();
		$server = (string)$config->get( 'Server' );
		if ( str_starts_with( $server, '//' ) ) {
			// Protocol-relative URLs cannot be used for HTTP requests
			$server = 'http:' . $server;
		}
		return rtrim( $server . (string)$config->get( 'ScriptPath' ), '/' );
	}

	/**
	 * Collect the page titles from the test case listings (the JSON files in tests/cases/),
	 * as a map of test case HTML path (relative to tests/) to page title.
	 *
	 * @return array<string, string>
	 */
	private function getListingTitles( string $casesDir ): array {
		$titles = [];
		foreach ( glob( "$casesDir/*.json" ) ?: [] as $file ) {
			$list = FormatJson::decode( (string)file_get_contents( $file ), true );
			if ( !is_array( $list ) ) {
				continue;
			}
			foreach ( $list as $entry ) {
				if ( !is_array( $entry ) ) {
					continue;
				}
				if ( is_string( $entry['dom'] ?? null ) && is_string( $entry['title'] ?? null ) ) {
					$titles[$entry['dom']] ??= $entry['title'];
				}
			}
		}
		return $titles;
	}

	/**
	 * Create (or update) a page with the wikitext of a test case on the local wiki,
	 * and return the id of the new revision.
	 */
	private function createLocalPage( string $titleString, string $wikitext, string $relPath ): ?int {
		$title = Title::newFromText( $titleString );
		if ( !$title ) {
			$this->error( "  Invalid title: $titleString\n" );
			return null;
		}
		$page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title );

		// Reuse the current revision if the wikitext is unchanged, so that re-runs don't create new
		// revisions (which would change the revision-specific metadata in the fetched HTML).
		// Compare against the normalized text, because saving trims it via ContentHandler::prepareSave().
		$revId = (int)$page->getLatest();
		$content = $revId ? $page->getContent() : null;
		if ( $content instanceof WikitextContent
			&& $content->getText() === TextContent::normalizeLineEndings( $wikitext ) ) {
			return $revId;
		}

		$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER, [ 'steal' => true ] );
		if ( !$user ) {
			$this->error( "  Failed to get the system user for editing pages\n" );
			return null;
		}
		$updater = $page->newPageUpdater( $user );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $wikitext ) );
		$rev = $updater->saveRevision(
			CommentStoreComment::newUnsavedComment( "Update source of the $relPath test case" ),
			EDIT_SUPPRESS_RC
		);
		if ( $rev === null ) {
			$this->error( $updater->getStatus() );
			return null;
		}
		return $rev->getId();
	}

	/**
	 * Check if the HTML is Parsoid HTML (has the mw:htmlVersion meta element).
	 */
	private function isParsoidHtml( Document $doc ): bool {
		return (bool)DOMCompat::querySelector( $doc,
			'meta[property="mw:htmlVersion"], meta[property="mw:html:version"]' );
	}

	/**
	 * Get the [host, revId] of the source revision from the <html about> attribute,
	 * if it is on a production wiki.
	 *
	 * @return array{host: string, revId: int}|null
	 */
	private function getRevisionFromAbout( Document $doc ): ?array {
		if ( !$this->isParsoidHtml( $doc ) ) {
			return null;
		}
		$about = $doc->documentElement->getAttribute( 'about' ) ?? '';
		// The "Special:Redirect" part of the path is localized
		if ( !preg_match( '#^(?:https?:)?//([^/]+)/wiki/[^/]+/revision/(\d+)$#', $about, $m ) ) {
			return null;
		}
		[ , $host, $revId ] = $m;
		if ( !preg_match( self::PRODUCTION_HOST_REGEX, $host ) ) {
			return null;
		}
		return [ 'host' => $host, 'revId' => (int)$revId ];
	}

	/**
	 * Get the REST API URL of the Parsoid HTML for the source revision, if it is on a production wiki.
	 */
	private function getSourceUrl( Document $doc ): ?string {
		$rev = $this->getRevisionFromAbout( $doc );
		if ( !$rev ) {
			return null;
		}
		return "https://{$rev['host']}/w/rest.php/v1/revision/{$rev['revId']}/html";
	}

	/**
	 * Get the source of a legacy (oldparser) test case: either from the LEGACY_SOURCES table,
	 * or from the Parsoid test case (cases/X-oldparser/… ↔ cases/X-parsoid/…).
	 *
	 * @return array{host: string, revId?: int, title?: string, variant?: string, replace?: array}|null
	 */
	private function getLegacySource( string $relPath, string $testsDir ): ?array {
		if ( isset( self::LEGACY_SOURCES[$relPath] ) ) {
			return self::LEGACY_SOURCES[$relPath];
		}
		$otherRelPath = preg_replace( '/-oldparser(?=\/|\.html$)/', '-parsoid', $relPath );
		if ( $otherRelPath === $relPath || !is_file( "$testsDir/$otherRelPath" ) ) {
			return null;
		}
		return $this->getRevisionFromAbout( DOMUtils::parseHTML( file_get_contents( "$testsDir/$otherRelPath" ) ) );
	}

	/**
	 * Get the action=parse API URL of a legacy source, for display.
	 *
	 * @param array{local?: bool, host?: string, revId?: int, title?: string, variant?: string, replace?: array} $source
	 */
	private function getLegacySourceUrl( array $source ): string {
		$query = $this->getLegacyQuery( $source );
		$base = isset( $source['local'] ) ? $this->getWikiServerUrl() . '/api.php'
			: ( isset( $source['host'] ) ? 'https://' . $source['host'] . '/w/api.php' :
				throw new \RuntimeException( '`host` or `local` required' ) );
		return $base . '?' . http_build_query( $query );
	}

	/**
	 * @param array{local?: bool, host?: string, revId?: int, title?: string, variant?: string, replace?: array} $source
	 * @return string[]
	 */
	private function getLegacyQuery( array $source ): array {
		$query = [
			'action' => 'parse',
			'prop' => 'parseroutput',
			'parser' => 'legacy',
			'format' => 'json',
			'formatversion' => '2',
		];
		if ( isset( $source['revId'] ) ) {
			$query['oldid'] = (string)$source['revId'];
		} elseif ( isset( $source['title'] ) ) {
			$query['page'] = $source['title'];
		} else {
			throw new \RuntimeException( 'Legacy source needs a revId or a title' );
		}
		if ( isset( $source['variant'] ) ) {
			$query['variant'] = $source['variant'];
		}
		return $query;
	}

	/**
	 * Fetch the legacy wikitext parser output (before the OutputTransform pipeline) of a source
	 * revision with action=parse&prop=parseroutput (T428786).
	 *
	 * @param array{local?: bool, host?: string, revId?: int, title?: string, variant?: string, replace?: array} $source
	 */
	private function fetchLegacyParserOutput( array $source ): ?string {
		$url = $this->getLegacySourceUrl( $source );

		$json = $this->fetch( $url );
		if ( $json === null ) {
			return null;
		}
		$response = FormatJson::decode( $json, true );
		// prop=parseroutput is an @internal API (T428786); fail loudly if the format changes
		$html = $response['parse']['parseroutput']['ContentHolder']['htmlMap']['body'] ?? null;
		if ( !is_string( $html ) ) {
			$this->error( "  Unexpected response shape from prop=parseroutput:\n" .
				substr( $json, 0, 500 ) . "\n" );
			return null;
		}
		if ( isset( $source['replace'] ) ) {
			$html = preg_replace( $source['replace'][0], $source['replace'][1], $html );
		}
		return $html;
	}

	/**
	 * @param string $url
	 * @param array<string, string>|null $postData If given, send a POST request with these form fields
	 */
	private function fetch( string $url, ?array $postData = null ): ?string {
		$options = [ 'userAgent' => self::USER_AGENT, 'timeout' => 120 ];
		if ( $postData !== null ) {
			$options['method'] = 'POST';
			$options['postData'] = $postData;
		}
		$request = $this->getServiceContainer()->getHttpRequestFactory()->create(
			$url,
			$options,
			__METHOD__
		);
		$status = $request->execute();
		if ( !$status->isOK() ) {
			$this->error( "  Failed: HTTP {$request->getStatus()}: " .
				Status::wrap( $status )->getMessage( false, false, 'en' )->text() . "\n" );
			return null;
		}
		return $request->getContent();
	}

	/**
	 * @return Element[] <section> elements that are children of the node
	 */
	private function getSections( Element $node ): array {
		$sections = [];
		foreach ( $node->childNodes as $child ) {
			if ( $child instanceof Element && DOMUtils::nodeName( $child ) === 'section' ) {
				$sections[] = $child;
			}
		}
		return $sections;
	}

	/**
	 * @return string[] IDs of the <section> elements that are children of the node
	 */
	private function getSectionIds( Element $node ): array {
		return array_map(
			static fn ( Element $section ) => $section->getAttribute( 'data-mw-section-id' ) ?? '',
			$this->getSections( $node )
		);
	}

	/**
	 * Find sibling sections with the given IDs, in this order, at any depth.
	 *
	 * Section IDs are not unique (e.g. -1 and -2), so match the full sequence.
	 *
	 * @param Document $doc
	 * @param string[] $sectionIds
	 * @return Element[]|null
	 */
	private function findSections( Document $doc, array $sectionIds ): ?array {
		$parents = [ DOMCompat::getBody( $doc ) ];
		foreach ( DOMCompat::querySelectorAll( $doc, 'section' ) as $section ) {
			$parents[] = $section;
		}
		$count = count( $sectionIds );
		foreach ( $parents as $parent ) {
			$sections = $this->getSections( $parent );
			$ids = $this->getSectionIds( $parent );
			for ( $i = 0; $i + $count <= count( $ids ); $i++ ) {
				if ( array_slice( $ids, $i, $count ) === $sectionIds ) {
					return array_slice( $sections, $i, $count );
				}
			}
		}
		return null;
	}

	/**
	 * Replace the contents of <body> with the given sections.
	 *
	 * @param string $html
	 * @param Element[] $sections Sections from the parsed $html
	 */
	private function keepSections( string $html, array $sections ): string {
		$sectionsHtml = '';
		foreach ( $sections as $section ) {
			$sectionsHtml .= DOMCompat::getOuterHTML( $section );
		}
		preg_match( '/<body[^>]*>/', $html, $m, PREG_OFFSET_CAPTURE );
		$bodyEnd = $m[0][1] + strlen( $m[0][0] );
		return substr( $html, 0, $bodyEnd ) . $sectionsHtml . "</body></html>\n";
	}

	private function getNormalizedText( Document $doc ): string {
		return trim( preg_replace( '/\s+/u', ' ', DOMCompat::getBody( $doc )->textContent ) );
	}
}

// @codeCoverageIgnoreStart
$maintClass = RefetchTestCases::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
