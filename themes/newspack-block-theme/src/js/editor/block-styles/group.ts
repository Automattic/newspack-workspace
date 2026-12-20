// Remove the Border style that is coming from newspack-plugin.
wp.domReady( () => {
	wp.blocks.unregisterBlockStyle( 'core/group', 'border' );
} );
