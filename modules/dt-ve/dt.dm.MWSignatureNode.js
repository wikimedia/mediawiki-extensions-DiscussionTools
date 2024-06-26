/**
 * Signature node model, used to show the signature which DiscussionTools adds automatically
 *
 * @class
 * @extends ve.dm.MWSignatureNode
 * @constructor
 */
function DtDmMWSignatureNode() {
	// Parent constructor
	DtDmMWSignatureNode.super.apply( this, arguments );
}

OO.inheritClass( DtDmMWSignatureNode, ve.dm.MWSignatureNode );

DtDmMWSignatureNode.static.name = 'dtMwSignature';

// Match the special marker we use when switching from source to visual mode
DtDmMWSignatureNode.static.matchTagNames = [ 'span' ];

DtDmMWSignatureNode.static.matchRdfaTypes = null;

/**
 * @inheritdoc
 */
DtDmMWSignatureNode.static.matchFunction = function ( domElement ) {
	return domElement.getAttribute( 'data-dtsignatureforswitching' ) !== null;
};

/**
 * @inheritdoc
 */
DtDmMWSignatureNode.static.toDataElement = function () {
	return { type: 'dtMwSignature' };
};

ve.dm.modelRegistry.register( DtDmMWSignatureNode );

module.exports = DtDmMWSignatureNode;
