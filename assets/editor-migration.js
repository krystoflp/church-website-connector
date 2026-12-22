/* global wp, prepareGenerateBlocksMigration */
( function ( config ) {
	const { createElement: h, useState } = wp.element;
	const { Button, SelectControl, PanelBody } = wp.components;
	const title = 'ChurchWeb';
	function checkDraft() {
		const editor = wp.data.select( 'core/editor' );
		if ( editor.getCurrentPostId() !== config.id || editor.getCurrentPostType() !== config.kind ||
			editor.getEditedPostAttribute( 'status' ) !== 'draft' || editor.isEditedPostDirty() ||
			editor.isSavingPost() || editor.isAutosavingPost() || editor.isPostLocked() ) {
			throw Error( 'Resolve edits, saves or locks and reopen the saved draft first.' );
		}
	}
	function request( block, extra = {} ) {
		checkDraft();
		return wp.ajax.post( 'churchweb_prepare', {
			id: config.id, nonce: config.nonce,
			payload: JSON.stringify( { content: config.content, block, ...extra } ),
		} );
	}
	function sidebar() {
		const [ index, select ] = useState( 0 );
		const [ busy, working ] = useState( false );
		const [ message, report ] = useState( '' );
		const [ details, show ] = useState( '' );
		const section = config.sections[ index ];
		async function prepare() {
			working( true );
			report( 'Checking the saved draft…' );
			show( '' );
			try {
				const { assessment, challenge } = await request( section.block );
				checkDraft();
				const { steps, edit } = await prepareGenerateBlocksMigration( assessment );
				show( JSON.stringify( steps, null, 2 ) + '\nOriginal\n' + assessment.source + '\nProposed\n' + edit.markup );
				const { expires } = await request( section.block, { challenge, edit } );
				checkDraft();
				report( 'Prepared for same-account MCP review until ' + expires + '. No draft changes.' );
			} catch ( error ) {
				report( 'Stopped. ' + ( typeof error === 'string' ? error : error?.message || 'Reopen the draft and try again.' ) );
			} finally {
				working( false );
			}
		}
		return h( wp.editor.PluginSidebar, { name: 'migration', title, icon: 'update' },
			h( PanelBody, { title: 'Legacy GenerateBlocks' },
				h( 'p', null, 'Draft #' + config.id + '. Prepare one section for review. This replaces your previous result without saving the draft.' ),
				h( SelectControl, { label: 'Saved section', disabled: busy, value: String( index ),
					onChange: value => { select( Number( value ) ); report( '' ); show( '' ); },
					options: config.sections.map( ( row, i ) => ( { value: String( i ), label: '#' + row.block + ' · ' + row.section_id } ) ) } ),
				h( 'p', null, 'Dependencies: ' + ( section.dependencies.join( ', ' ) || 'None identified' ) ),
				section.blockers.length ? h( 'p', { role: 'alert' }, section.blockers.join( ', ' ) ) :
					h( Button, { variant: 'primary', disabled: busy, onClick: prepare }, 'Prepare block migration' ),
				h( 'p', { role: 'status' }, message ),
				details && h( 'details', null, h( 'summary', null, 'Mapping and markup' ),
					h( 'pre', { style: { whiteSpace: 'pre-wrap', overflowWrap: 'anywhere' } }, details ) )
			)
		);
	}
	wp.plugins.registerPlugin( 'churchweb-draft', { render: sidebar } );
} )( window.churchWebDraft );
