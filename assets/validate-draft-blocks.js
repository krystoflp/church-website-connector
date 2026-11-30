/* Run with the target WordPress editor registry. The returned hashes identify the exact validated bytes. */
async function validateDraftBlocks( edits, version ) {
	const results = [];
	for ( const { block, markup } of edits ) {
		const raw = wp.blockSerializationDefaultParser.parse( markup );
		const parsed = wp.blocks.parse( markup );
		function check( source, candidate ) {
			const type = wp.blocks.getBlockType( source.blockName );
			if ( ! type || ! candidate || candidate.name !== source.blockName ||
				! candidate.isValid || ! wp.blocks.validateBlock( candidate )[ 0 ] ||
				Object.keys( source.attrs ).some( key => ! Object.hasOwn( type.attributes, key ) ) ||
				source.innerBlocks.length !== candidate.innerBlocks.length ) {
				throw new Error( 'Editor validation failed for block ' + block + ' (' + source.blockName + ').' );
			}
			source.innerBlocks.forEach( ( child, index ) => check( child, candidate.innerBlocks[ index ] ) );
		}
		if ( raw.length !== 1 || ! raw[ 0 ].blockName || parsed.length !== 1 ) {
			throw new Error( 'Supply one complete registered block for selection ' + block + '.' );
		}
		check( raw[ 0 ], parsed[ 0 ] );
		const bytes = await crypto.subtle.digest( 'SHA-256', new TextEncoder().encode( markup ) );
		const digest = Array.from( new Uint8Array( bytes ), value => value.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		results.push( { block, markup, editor_sha256: digest, editor_wordpress: version } );
	}
	return results;
}
