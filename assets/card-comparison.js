// Administrator-led comparison. Never load draft scripts or send images to WordPress.
( () => {
	const box = document.getElementById( 'churchweb-compare' );
	if ( ! box ) return;
	const button = box.querySelector( 'button' );
	function add( tag, text, parent = box ) {
		const node = document.createElement( tag );
		node.textContent = text;
		parent.append( node );
		return node;
	}
	const breaks = add( 'input', '' );
	breaks.value = '767,1024';
	breaks.setAttribute( 'aria-label', 'Site breakpoints in CSS pixels' );
	add( 'p', 'Include all site breakpoints, comma separated. Use 100% zoom. Only use this view for static cards. Stop if scripts, missing assets or different page context could affect appearance or behaviour.' );
	const message = add( 'p', '' );
	message.setAttribute( 'role', 'status' );
	const views = add( 'div', '' );
	function requireMatch( ok, reason ) {
		if ( ! ok ) throw Error( reason );
	}
	async function digest( bytes ) {
		return Array.from( new Uint8Array( await crypto.subtle.digest( 'SHA-256', bytes ) ), n => n.toString( 16 ).padStart( 2, '0' ) ).join( '' );
	}
	async function send( manifest ) {
		const result = await fetch( window.ajaxurl, {
			method: 'POST', mode: 'same-origin', redirect: 'error', cache: 'no-store',
			body: new URLSearchParams( { action: 'churchweb_compare', nonce: box.dataset.nonce, manifest: JSON.stringify( manifest ) } ),
		} );
		const response = await result.json();
		requireMatch( response.success, response.data || 'Check your review session.' );
		return response.data;
	}
	async function frame( html, url, width, selector, label ) {
		const node = add( 'iframe', '', views.querySelector( '.churchweb-pair' ) );
		node.title = label;
		node.setAttribute( 'sandbox', 'allow-same-origin' );
		node.referrerPolicy = 'no-referrer';
		node.style.cssText = 'display:block;transform:translateZ(0);grid-area:1/1;border:0;max-width:none;width:' + width + 'px;height:900px';
		const loaded = new Promise( resolve => { node.onload = resolve; } );
		const base = document.createElement( 'base' );
		base.href = url;
		node.srcdoc = '<!doctype html><meta name="referrer" content="no-referrer">' + base.outerHTML + html.replace( /<!doctype html>/i, '' );
		await loaded;
		const doc = node.contentDocument;
		requireMatch( doc && ! doc.querySelector( '#wpadminbar, iframe, video, canvas, meta[http-equiv="refresh" i]' ), 'Unsupported interactive or signed-in context.' );
		doc.onclick = event => event.preventDefault();
		for ( const image of doc.images ) image.loading = 'eager';
		await Promise.all( [ doc.fonts.ready, ...Array.from( doc.images, image => image.decode() ) ] );
		requireMatch( Array.from( doc.querySelectorAll( 'link[rel="stylesheet"]' ) ).every( el => el.sheet ), 'Missing stylesheet.' );
		node.style.height = doc.documentElement.scrollHeight + 'px';
		await new Promise( resolve => requestAnimationFrame( () => requestAnimationFrame( resolve ) ) );
		const root = doc.querySelector( selector );
		requireMatch( root && doc.querySelectorAll( selector ).length === 1 && node.clientWidth === width &&
			doc.documentElement.scrollHeight === node.clientHeight, 'Unexpected layout or section. Check page context.' );
		const rect = el => {
			const { x, y, width: w, height: h } = el.getBoundingClientRect();
			return [ x, y, w, h ];
		};
		const measure = el => {
			const style = node.contentWindow.getComputedStyle( el );
			return [ rect( el ), ...[ 'fontFamily', 'fontSize', 'lineHeight', 'color', 'textAlign' ].map( key => style[ key ] ) ];
		};
		const backgrounds = new Set();
		for ( const element of root.querySelectorAll( '*' ) ) {
			for ( const pseudo of [ null, '::before', '::after' ] ) {
				const css = node.contentWindow.getComputedStyle( element, pseudo );
				for ( const match of css.backgroundImage.matchAll( /url\("([^"]+)"\)/g ) ) backgrounds.add( match[ 1 ] );
			}
		}
		await Promise.all( Array.from( backgrounds, src => {
			const image = new Image();
			image.src = src;
			return image.decode();
		} ) );
		const links = Array.from( root.querySelectorAll( 'a' ) );
		const headings = Array.from( root.querySelectorAll( 'h2' ) );
		const names = links.map( el => ( el.getAttribute( 'aria-label' ) || el.innerText ).trim() );
		requireMatch( links.length && headings.length === links.length && root.offsetHeight, 'Missing card or heading.' );
		const metrics = { images: Array.from( root.querySelectorAll( 'img' ), el => [ el.currentSrc, el.alt ] ),
			height: node.clientHeight, backgrounds: Array.from( backgrounds ).sort(), section: rect( root ), headings: headings.map( el => [ el.innerText, measure( el ) ] ),
			links: links.map( el => [ el.href, el.tabIndex ] ) };
		const file = add( 'input', '', add( 'label', label + ' PNG ', views ) );
		file.type = 'file';
		file.accept = 'image/png';
		file.setAttribute( 'aria-label', label + ' full iframe PNG' );
		return { file, metrics, names, node };
	}
	async function pixels( view, width ) {
		const file = view.file.files[ 0 ];
		requireMatch( file && file.type === 'image/png', 'Select both full iframe PNGs.' );
		const image = await createImageBitmap( file );
		const scale = image.width / width;
		requireMatch( scale >= 1 && scale <= 4 && image.height === view.metrics.height * scale, 'Capture the full iframe. Expected ' + width + ' × ' + view.metrics.height + ' CSS pixels, received ' + image.width + ' × ' + image.height + '.' );
		const canvas = document.createElement( 'canvas' );
		canvas.width = image.width;
		canvas.height = image.height;
		const ctx = canvas.getContext( '2d', { willReadFrequently: true } );
		ctx.drawImage( image, 0, 0 );
		image.close();
		const hash = ( ...area ) => digest( ctx.getImageData( ...area ).data );
		return { page: await hash( 0, 0, canvas.width, canvas.height ),
			section: await hash( ...view.metrics.section.map( n => Math.round( n * scale ) ) ) };
	}
	async function start() {
		button.disabled = true;
		breaks.disabled = true;
		const widths = new Set( [ 320, 390, 766, 767, 768, 1023, 1024, 1025, 1440 ] );
		for ( const point of breaks.value.split( ',' ).map( Number ) ) {
			for ( const w of [ point - 1, point, point + 1 ] ) widths.add( w );
		}
		const ordered = Array.from( widths ).sort( ( a, b ) => a - b );
		const grant = await send( { widths: ordered } );
		const url = new URL( grant.url );
		requireMatch( url.origin === location.origin && url.protocol === 'https:' && ! navigator.serviceWorker?.controller, 'Use the authorised HTTPS origin without an intercepting worker.' );
		const options = { mode: 'same-origin', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer' };
		const before = await fetch( url, options );
		const after = await fetch( url, { ...options, method: 'POST', headers: { 'X-ChurchWeb-Render': grant.render_token } } );
		const proof = after.headers.get( 'X-ChurchWeb-Evidence' );
		requireMatch( [ before, after ].every( r => r.status === 200 && /^text\/html/i.test( r.headers.get( 'Content-Type' ) ) ) &&
			! before.headers.has( 'X-ChurchWeb-Preview' ) && after.headers.get( 'X-ChurchWeb-Preview' ) === grant.body_sha256 &&
			/no-store/i.test( after.headers.get( 'Cache-Control' ) ) && /^[a-f0-9]{64}$/.test( proof ), 'Protected response unavailable.' );
		const originals = await before.text(), drafts = await after.text();
		const rows = {}, details = {};
		const check = add( 'button', 'Check pair and continue' );
		check.type = 'button';
		const checks = [ 'Page, section, images, styling and breakpoint behaviour match the signed-out page',
			'Hover, focus, keyboard order, activation, destinations and click areas verified',
			'Accessible names, contrast, zoom and recovery checked. Only agreed differences remain' ].map( text => {
			const item = add( 'input', '', add( 'label', text, add( 'p', '' ) ) );
			item.type = 'checkbox';
			return item;
		} );
		for ( const width of ordered ) {
			views.replaceChildren();
			const toggle = add( 'button', 'Show replacement', views );
			toggle.type = 'button';
			const pair = add( 'div', '', views );
			pair.className = 'churchweb-pair';
			pair.style.display = 'grid';
			const left = await frame( originals, url, width, '.gb-container-' + CSS.escape( grant.section ), 'Original' );
			const right = await frame( drafts, url, width, '.gb-element-' + CSS.escape( grant.section ), 'Replacement' );
			requireMatch( JSON.stringify( left.metrics ) === JSON.stringify( right.metrics ) && right.names.every( Boolean ), 'Layout, links, heading styles or accessible names need review at ' + width + 'px.' );
			right.node.style.visibility = 'hidden';
			let inspected = false;
			const align = () => window.scrollTo( 0, window.scrollY + left.node.getBoundingClientRect().top - 100 );
			toggle.onclick = () => {
				inspected = true;
				const showDraft = right.node.style.visibility === 'hidden';
				left.node.style.visibility = showDraft ? 'hidden' : 'visible';
				right.node.style.visibility = showDraft ? 'visible' : 'hidden';
				toggle.textContent = showDraft ? 'Show original' : 'Show replacement';
				align();
			};
			details[ width ] = { metrics: left.metrics, original: left.names, draft: right.names };
			add( 'pre', JSON.stringify( details[ width ], null, 2 ), views );
			message.textContent = width + 'px. Save each entire iframe using Capture node screenshot in browser developer tools. Select the two separate PNGs below. Retain them privately.';
			for ( const { node } of [ left, right ] ) {
				const position = node.getBoundingClientRect();
				node.style.position = 'relative';
				node.style.top = Math.ceil( position.top ) - position.top + 'px';
				node.style.left = Math.ceil( position.left ) - position.left + 'px';
			}
			align();
			for ( const item of checks ) item.checked = false;
			check.disabled = false;
			await new Promise( resolve => { check.onclick = resolve; } );
			check.disabled = true;
			requireMatch( inspected && checks.every( item => item.checked ), 'Complete every manual check before submitting.' );
			const a = await pixels( left, width ), b = await pixels( right, width );
			requireMatch( a.page === b.page && a.section === b.section && left.file.files[ 0 ].name !== right.file.files[ 0 ].name, 'Review different pixels or duplicate filenames.' );
			rows[ width ] = { original: a.page, draft: b.page, section: a.section,
				measurements: await digest( new TextEncoder().encode( JSON.stringify( details[ width ] ) ) ) };
		}
		const publicPage = await fetch( url, options );
		requireMatch( publicPage.ok && ! publicPage.headers.has( 'X-ChurchWeb-Preview' ) && ( await publicPage.text() ).includes( 'gb-container-' + grant.section ), 'Recheck the signed-out original.' );
		const evidence = await send( { rows, proof, checked: true } );
		const link = add( 'a', 'Save private measurements and evidence' );
		link.href = URL.createObjectURL( new Blob( [ JSON.stringify( { evidence, details }, null, 2 ) ], { type: 'application/json' } ) );
		link.download = 'churchweb-comparison.json';
		message.textContent = 'Ready for independent review. No publication. ' + evidence.comparison_sha256;
	}
	button.onclick = () => start().catch( error => { message.textContent = 'Comparison stopped. ' + error.message + ' Reload to retry.'; } );
} )();
