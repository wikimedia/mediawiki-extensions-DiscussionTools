<?php

namespace MediaWiki\Extension\DiscussionTools\Maintenance;

use MediaWiki\Json\FormatJson;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Status\Status;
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
 * Fetch the Parsoid HTML of test cases again from the production wiki that they came from.
 *
 * Only test cases from a production wiki revision are fetched. The source revision is read
 * from the <html about="…/Special:Redirect/revision/N"> attribute. If the top-level sections
 * of the test case are a part of the page, only these sections are kept.
 */
class RefetchParsoidTestCases extends Maintenance {

	private const PRODUCTION_HOST_REGEX =
		'/^[a-z0-9-]+\.(wikipedia|wiktionary|wikibooks|wikinews|wikiquote|wikisource|wikiversity|wikivoyage|' .
		'wikimedia|wikidata|mediawiki)\.org$/';

	/**
	 * Test cases that must not be fetched again, because the current HTML does not test the same thing
	 */
	private const SKIPPED_CASES = [
		'cases/ar-no-paragraph-parsoid/ar-no-paragraph-parsoid.html' =>
			'Most comments come from a transcluded page that has since been archived',
		'cases/en-bigafd-parsoid/en-bigafd-parsoid.html' =>
			'The transcluded discussion pages have changed a lot since the test case was made',
		'cases/transclusions3/transclusions3.html' =>
			'Current Parsoid HTML does not have the partially template-generated comments (T289873)',
		'cases/transclusions4/transclusions4.html' =>
			'Current Parsoid HTML does not have the partially template-generated comments (T289873)',
	];

	private const USER_AGENT =
		'DiscussionTools test case refetch (https://www.mediawiki.org/wiki/Extension:DiscussionTools)';

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Fetch the Parsoid HTML of DiscussionTools test cases again from production' );
		$this->addOption( 'dry-run', 'Show the test cases and URLs, but do not fetch or write anything' );
		$this->addArg( 'case', 'Only fetch these test case files (path relative to tests/)', false, true );
	}

	public function execute() {
		$testsDir = dirname( __DIR__ ) . '/tests';
		$only = $this->getArgs();

		foreach ( $this->getTestCaseFiles( $testsDir ) as $relPath ) {
			if ( $only && !in_array( $relPath, $only, true ) ) {
				continue;
			}
			$path = "$testsDir/$relPath";
			$oldHtml = file_get_contents( $path );
			$oldDoc = DOMUtils::parseHTML( $oldHtml );
			$url = $this->getSourceUrl( $oldDoc );
			if ( !$url ) {
				continue;
			}

			$this->output( "$relPath\n  $url\n" );
			if ( isset( self::SKIPPED_CASES[$relPath] ) ) {
				$this->output( '  Skipped: ' . self::SKIPPED_CASES[$relPath] . "\n" );
				continue;
			}
			if ( $this->hasOption( 'dry-run' ) ) {
				continue;
			}

			$newHtml = $this->fetch( $url );
			if ( $newHtml === null ) {
				continue;
			}
			$newDoc = DOMUtils::parseHTML( $newHtml );

			$sectionIds = $this->getSectionIds( DOMCompat::getBody( $oldDoc ) );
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
	 * Get the REST API URL of the Parsoid HTML for the source revision, if it is on a production wiki.
	 */
	private function getSourceUrl( Document $doc ): ?string {
		$htmlVersion = DOMCompat::querySelector( $doc,
			'meta[property="mw:htmlVersion"], meta[property="mw:html:version"]' );
		if ( !$htmlVersion ) {
			// Not Parsoid HTML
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
		return "https://$host/w/rest.php/v1/revision/$revId/html";
	}

	private function fetch( string $url ): ?string {
		$request = $this->getServiceContainer()->getHttpRequestFactory()->create(
			$url,
			[ 'userAgent' => self::USER_AGENT, 'timeout' => 120 ],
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
$maintClass = RefetchParsoidTestCases::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
