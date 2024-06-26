/**
 * Tab option for the reply widget mode switcher
 *
 * @class
 * @extends OO.ui.TabOptionWidget
 * @constructor
 * @param {Object} [config] Configuration options
 */
function ModeTabOptionWidget() {
	// Parent constructor
	ModeTabOptionWidget.super.apply( this, arguments );

	this.$element.addClass( 'ext-discussiontools-ui-modeTab' );
}

OO.inheritClass( ModeTabOptionWidget, OO.ui.TabOptionWidget );

ModeTabOptionWidget.static.highlightable = true;

module.exports = ModeTabOptionWidget;
