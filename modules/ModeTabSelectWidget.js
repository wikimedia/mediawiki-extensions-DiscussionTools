/**
 * Tab select widget for the reply widget mode switcher
 *
 * @class
 * @extends OO.ui.TabSelectWidget
 * @constructor
 * @param {Object} [config] Configuration options
 */
function ModeTabSelectWidget() {
	// Parent constructor
	ModeTabSelectWidget.super.apply( this, arguments );
}

OO.inheritClass( ModeTabSelectWidget, OO.ui.TabSelectWidget );

/**
 * @inheritdoc
 */
ModeTabSelectWidget.prototype.onDocumentKeyDown = function ( e ) {
	// Handle Space like Enter
	if ( e.keyCode === OO.ui.Keys.SPACE ) {
		e = $.Event( e, { keyCode: OO.ui.Keys.ENTER } );
	}
	ModeTabSelectWidget.super.prototype.onDocumentKeyDown.call( this, e );
};

module.exports = ModeTabSelectWidget;
