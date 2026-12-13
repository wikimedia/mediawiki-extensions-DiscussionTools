const ThreadItem = require( './ThreadItem.js' );
// Placeholder headings must have a level higher than real headings (1-6)
const PLACEHOLDER_HEADING_LEVEL = 99;

/**
 * A heading item
 *
 * @class
 * @extends ThreadItem
 * @constructor
 * @param {Object} range
 * @param {number|null} headingLevel Heading level (1-6). Use null for a placeholder heading.
 */
function HeadingItem( range, headingLevel ) {
	// Parent constructor
	HeadingItem.super.call( this, 'heading', 0, range );

	this.placeholderHeading = headingLevel === null;
	this.headingLevel = this.placeholderHeading ? PLACEHOLDER_HEADING_LEVEL : headingLevel;
}

OO.inheritClass( HeadingItem, ThreadItem );

/**
 * Get the heading title, as used in links to the section
 *
 * @return {string} Title, or an empty string for a placeholder heading
 */
HeadingItem.prototype.getLinkableTitle = function () {
	let title = '';
	// If this comment is in 0th section, there's no section title for the edit summary
	if ( !this.placeholderHeading ) {
		const id = this.getLinkableId();
		if ( id ) {
			// Replace underscores with spaces to undo Sanitizer::escapeIdInternal().
			// This assumes that $wgFragmentMode is [ 'html5', 'legacy' ] or [ 'html5' ],
			// otherwise the escaped IDs are super garbled and can't be unescaped reliably.
			title = id.replace( /_/g, ' ' );
		}
		// else: Not a real section, probably just HTML markup in wikitext
	}
	return title;
};

/**
 * Return the ID found on the headline node, if it has one.
 *
 * In Parsoid HTML, it is stored in the `<hN id>` attribute.
 * In legacy parser HTML, it is stored in the `<hN data-mw-anchor>` attribute.
 * In integration tests and in JS, things are a little bit wilder than that.
 */
HeadingItem.prototype.getLinkableId = function () {
	const headline = this.range.startContainer;
	return headline.getAttribute( 'id' ) || headline.getAttribute( 'data-mw-anchor' ) || '';
};

/**
 * Check whether this heading can be used for topic subscriptions.
 *
 * @return {boolean}
 */
HeadingItem.prototype.isSubscribable = function () {
	return (
		// Placeholder headings have nothing to attach the button to.
		!this.placeholderHeading &&
		// We only allow subscribing to level 2 headings, because the user interface for sub-headings
		// would be difficult to present.
		this.headingLevel === 2 &&
		// Check if the name corresponds to a section that contain no comments (only sub-sections).
		// They can't be distinguished from each other, so disallow subscribing.
		this.name !== 'h-'
	);
};

module.exports = HeadingItem;
