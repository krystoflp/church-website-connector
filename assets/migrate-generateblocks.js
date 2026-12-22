/* Load with validate-draft-blocks.js in the installed editor. No editor dispatch, save or network call. */
async function prepareGenerateBlocksMigration( assessment ) {
	const { source, section, editor_wordpress: version } = assessment;
	if ( section.blockers.length || assessment.post.status !== 'draft' ) {
		throw Error( 'Review the complete, unlocked section in an ordinary draft.' );
	}
	const { blocks } = wp;
	const raw = wp.blockSerializationDefaultParser.parse( source );
	const parsed = blocks.parse( source );
	const roles = {
		accordion: 'accordion', 'accordion-item': 'accordion-item', 'accordion-content': 'accordion-content',
		'accordion-toggle': 'accordion-toggle', tabs: 'tabs', 'tab-buttons': 'tabs-menu',
		'tab-button': 'tab-menu-item', 'tab-items': 'tab-items', 'tab-item': 'tab-item',
	};
	const types = { container: 'element', grid: 'element', 'button-container': 'element', button: 'text',
		headline: 'text', image: 'media', 'query-loop': 'query' };
	const steps = [];
	if ( raw.length !== 1 || parsed.length !== 1 || raw[ 0 ].attrs?.uniqueId !== section.section_id ) {
		throw Error( 'Read one complete original section again.' );
	}

	async function create( name, attrs, children ) {
		if ( ! blocks.getBlockType( name ) ) {
			throw Error( 'Missing editor block ' + name );
		}
		if ( Object.keys( attrs.styles || {} ).length ) {
			const selector = gb.blockStyles.getSelector( name, attrs.uniqueId );
			attrs.css = await gb.stylesBuilder.getCss( selector, attrs.styles );
			if ( ! selector || ! attrs.css ) {
				throw Error( 'The installed editor could not build scoped styles.' );
			}
		}
		return blocks.createBlock( name, attrs, children );
	}

	async function convert( old, block, parent ) {
		const a = old.attrs;
		const id = a.uniqueId;
		const kind = old.blockName.split( '/' )[ 1 ];
		const role = a.variantRole;
		const loop = kind === 'grid' && parent?.blockName === 'generateblocks/query-loop';
		const target = role ? 'generateblocks-pro/' + roles[ role ] :
			'generateblocks/' + ( loop ? 'looper' : a.isQueryLoopItem ? 'loop-item' : types[ kind ] );
		if ( ! block?.isValid || block.name !== old.blockName || old.innerBlocks.length !== block.innerBlocks.length ||
			! types[ kind ] || ! blocks.getBlockType( target ) || a.useGlobalStyle || a.globalStyleId ) {
			throw Error( 'Use the editor to review unsupported block ' + old.blockName );
		}
		const children = [];
		for ( const [ i, item ] of old.innerBlocks.entries() ) {
			children.push( await convert( item, block.innerBlocks[ i ], old ) );
		}
		// Never let a grid transform recalculate responsive widths or erase child sizing.
		const native = ! role && ! loop && ! a.isQueryLoopItem && kind !== 'query-loop' &&
			blocks.getPossibleBlockTransformations( [ block ] ).some( t => t.name === target ) ?
			blocks.switchToBlockType( block, target ) : null;
		const attrs = native?.length === 1 ? { ...native[ 0 ].attributes } : { tagName: 'div' };
		steps.push( { id, target, method: native ? 'native' : 'rebuild' } );
		attrs.uniqueId = id;
		delete attrs.css;
		if ( a.metadata ) {
			attrs.metadata = a.metadata;
		}
		const style = { ...attrs.styles };
		attrs.styles = style;
		if ( role || ! native ) {
			Object.assign( style, a.spacing, a.typography, a.borders, a.sizing );
			for ( const key of [ 'display', 'flexDirection', 'alignItems', 'justifyContent', 'position', 'overflowX', 'overflowY', 'backgroundColor' ] ) {
				if ( a[ key ] ) {
					style[ key ] = a[ key ];
				}
			}
			if ( a.textColor ) {
				style.color = a.textColor;
			}
			for ( const key of Object.keys( style ) ) {
				if ( ! style[ key ] ) {
					delete style[ key ];
				}
			}
		}
		if ( kind === 'grid' ) {
			const gap = Number( a.horizontalGap || 0 );
			if ( ! Number.isFinite( gap ) || ! Number.isFinite( Number( a.verticalGap || 0 ) ) ) {
				throw Error( 'Check custom grid gap units manually.' );
			}
			attrs.styles = { display: 'flex', flexWrap: 'wrap', rowGap: Number( a.verticalGap || 0 ) + 'px',
				marginLeft: -gap + 'px', alignItems: a.verticalAlignment || 'stretch',
				justifyContent: a.horizontalAlignment || 'flex-start' };
		}
		if ( kind === 'query-loop' ) {
			attrs.query = a.query || {};
			attrs.inheritQuery = Boolean( a.inheritQuery );
		}
		if ( role === 'accordion-item' ) {
			attrs.openByDefault = Boolean( a.accordionItemOpen );
		}
		if ( role === 'tab-button' || role === 'tab-item' ) {
			attrs.tabItemOpen = Boolean( a.tabItemOpen );
		}
		if ( role === 'tab-button' || role === 'accordion-toggle' ) {
			attrs.tagName = 'button';
			if ( ! children.length ) {
				const label = new DOMParser().parseFromString( old.innerHTML, 'text/html' ).body.textContent.trim();
				if ( ! label ) {
					throw Error( 'Missing interactive label.' );
				}
				children.push( await create( 'generateblocks/text', { uniqueId: 'label-' + id,
					tagName: 'span', content: wp.escapeHtml.escapeHTML( label ) }, [] ) );
			}
		} else if ( kind === 'headline' || kind === 'button' || kind === 'image' ) {
			if ( ! native ) {
				throw Error( 'No native transformation for ' + id );
			}
		}
		if ( a.useDynamicData ) {
			const suffix = a.dynamicSource === 'post-type' && Number.isInteger( a.postId ) ? ' id:' + a.postId : '';
			if ( a.dynamicContentType === 'post-title' && kind === 'headline' ) {
				attrs.content = '{{post_title' + suffix + '}}';
			} else if ( a.dynamicContentType === 'featured-image' && kind === 'container' ) {
				attrs.htmlAttributes = { ...attrs.htmlAttributes, style: '--inline-bg-image: url({{featured_image' + suffix + '}})' };
				Object.assign( style, { backgroundImage: 'var(--inline-bg-image)', backgroundSize: 'cover',
					backgroundPosition: 'center center', backgroundRepeat: 'no-repeat' } );
			} else {
				throw Error( 'Check unsupported dynamic source in the editor.' );
			}
			if ( a.dynamicLinkType ) {
				if ( kind !== 'container' || a.dynamicLinkType !== 'single-post' || children.length !== 1 ||
					String( children[ 0 ].attributes.content ) !== '{{post_title' + suffix + '}}' ) {
					throw Error( 'A linked card needs one matching dynamic title.' );
				}
				attrs.tagName = 'a';
				attrs.htmlAttributes.href = '{{post_permalink' + suffix + '}}';
				style.textDecoration = 'none';
				style.color = style.color || 'inherit';
			}
		}
		if ( parent?.blockName !== 'generateblocks/grid' ) {
			return create( target, attrs, children );
		}
		const widths = a.sizing || {};
		const column = { boxSizing: 'border-box', paddingLeft: Number( parent.attrs.horizontalGap || 0 ) + 'px',
			width: widths.width || '100%' };
		for ( const [ key, rule ] of [ [ 'widthTablet', 'mediumWidth' ], [ 'widthMobile', 'smallWidth' ] ] ) {
			if ( widths[ key ] ) {
				column[ gb.stylesBuilder.getAtRuleValue( rule ) ] = { width: widths[ key ] };
			}
		}
		for ( const key of [ 'width', 'widthMobile', 'widthTablet' ] ) {
			delete style[ key ];
		}
		if ( a.isQueryLoopItem ) {
			Object.assign( style, column );
			return create( target, attrs, children );
		}
		const card = await create( target, attrs, children );
		return create( 'generateblocks/element', { uniqueId: 'col-' + id, tagName: 'div', styles: column }, [ card ] );
	}
	const converted = await convert( raw[ 0 ], parsed[ 0 ] );
	const markup = blocks.serialize( [ converted ] );
	const [ edit ] = await validateDraftBlocks( [ { block: section.block, markup } ], version );
	return { steps, edit: { ...edit, section_id: section.section_id } };
}
