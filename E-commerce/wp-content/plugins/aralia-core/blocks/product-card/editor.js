wp.blocks.registerBlockType( 'aralia/product-card', {
	edit() {
		return wp.element.createElement(
			'p',
			wp.blockEditor.useBlockProps(),
			wp.i18n.__( 'Tarjeta de producto Aralía', 'aralia' )
		);
	},
	save() {
		return null;
	},
} );
