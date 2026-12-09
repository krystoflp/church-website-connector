<?php
/** Exercise saved File blocks through the registered preview and apply abilities. */
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostFiles;

require_once '/wordpress/wp-load.php';
if ( file_exists( '/provider-fixtures/GeneratePress-AI-MCP.php' ) ) {
	require_once '/provider-fixtures/GeneratePress-AI-MCP.php';
	require_once '/provider-fixtures/GeneratePress-AI-OAuth.php';
} else {
	class GeneratePress_AI_MCP {}
	class GeneratePress_AI_OAuth {}
}
define( 'GENERATEPRESS_AI_VERSION', '1.0.0' );
wp_set_current_user( 1 );

function file_editor_assert( $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( 'FILE EDITOR: ' . $message );
	}
}

function file_editor_tool( string $name, array $input ) {
	$result = wp_get_ability( 'church-connector/' . $name )->execute( array( 'site_url' => home_url() ) + $input );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $name . ': ' . $result->get_error_message() );
	}
	return $result;
}

function file_editor_pdf( string $filename ): array {
	$upload = wp_upload_bits( $filename, null, "%PDF-1.4\n" . $filename . "\n%%EOF" );
	$id     = wp_insert_attachment( array( 'post_title' => $filename, 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), $upload['file'] );
	return array( 'id' => $id, 'href' => wp_get_attachment_url( $id ) );
}

function file_editor_fixture( array $media, string $shape ): string {
	$attrs    = $media + array( 'displayPreview' => 'preview-off' !== $shape, 'previewHeight' => 880, 'showDownloadButton' => in_array( $shape, array( 'download', 'legacy-download' ), true ) );
	$old      = 'Earlier magazine';
	$name     = 'faulty-label' === $shape ? 'Embed of ' . $old : $old;
	$button   = 'wp-block-file__button wp-element-button';
	$link_end = '';
	$wrap     = 'class="wp-block-file"';
	if ( 'legacy-download' === $shape ) {
		$name   = 'Embed of ' . $old . '.';
		$button = 'wp-block-file__button';
	}
	if ( 'new-tab' === $shape ) {
		$link_end           = ' target="_blank" rel="noreferrer noopener"';
		$attrs['align']     = 'wide';
		$attrs['className'] = 'magazine';
		$attrs['anchor']    = 'this-issue';
		$wrap               = 'class="wp-block-file alignwide magazine" id="this-issue"';
	}
	$url  = esc_url( $media['href'] );
	$html = '<div ' . $wrap . '>';
	if ( $attrs['displayPreview'] ) {
		$html .= '<object class="wp-block-file__embed" data="' . $url . '" type="application/pdf" style="width:100%;height:880px" aria-label="' . $name . '"></object>';
	}
	$html .= '<a id="wp-block-file--media-test" href="' . $url . '"' . $link_end . '>' . $old . '</a>';
	if ( $attrs['showDownloadButton'] ) {
		$html .= '<a href="' . $url . '" class="' . $button . '" download aria-describedby="wp-block-file--media-test">Download issue</a>';
	}
	return get_comment_delimited_block_content( 'core/file', $attrs, "\n" . $html . "</div>\n" );
}

function file_editor_replace( int $id, array $media, string $label, int $file_number = 1 ) {
	$state   = file_editor_tool( 'get-post-workflow', array( 'id' => $id ) );
	$preview = file_editor_tool( 'preview-pdf-replacement', array( 'id' => $id, 'state_hash' => $state['post']['state_hash'], 'file_block' => $file_number, 'attachment_id' => $media['id'], 'label' => $label ) );
	$result = file_editor_tool( 'apply-post-edit', array( 'preview_token' => $preview['preview_token'], 'approved' => true ) );
	file_editor_assert( true === $result['verified'], 'Read back the approved PDF replacement.' );
	return get_post( $id )->post_content;
}

function file_editor_check_scanner( array $first, array $second ): void {
	// Two identical File blocks, with ordinary HTML and multibyte text between their delimiters.
	$pattern_id = wp_insert_post( array( 'post_type' => 'wp_block', 'post_title' => 'Synced notice', 'post_status' => 'publish', 'post_content' => '<p>Notices</p>' ), true );
	file_editor_assert( is_int( $pattern_id ) && $pattern_id > 0, 'Create the synced pattern for the nested scanner fixture.' );
	$file      = file_editor_fixture( $first, 'modern' );
	$lead      = '<p>Café — £5</p><!-- wp:group --><div class="wp-block-group">';
	$reference = get_comment_delimited_block_content( 'core/block', array( 'ref' => $pattern_id ), '' );
	$prefix    = $lead . $file . '<!-- wp:details --><details class="wp-block-details"><summary>Événements</summary>' . $reference;
	$suffix    = '</details><!-- /wp:details --></div><!-- /wp:group --><p>Après</p>';
	$content   = $prefix . $file . $suffix;
	$refs      = array();
	$blocks    = array();
	$files     = PostFiles\ranges( $content, $refs, $blocks );
	file_editor_assert( is_array( $files ) && array_column( $files, 'start' ) === array( strlen( $lead ), strlen( $prefix ) ), 'File numbers identify both opening byte offsets in document order.' );
	file_editor_assert( array_column( $files, 'end' ) === array( strlen( $lead . $file ), strlen( $prefix . $file ) ), 'File ranges end exactly after each closing delimiter.' );
	file_editor_assert( array_column( $blocks, 'name' ) === array( 'core/group', 'core/file', 'core/details', 'core/block', 'core/file' ) && array_column( $blocks, 'parent' ) === array( 0, 1, 1, 3, 3 ), 'Only block delimiters contribute to block numbers and parents.' );
	file_editor_assert( $refs === array( $pattern_id ) && $blocks[4]['end'] === $blocks[4]['inner'], 'The self-closing synced reference has its original integer ID and empty body.' );
	$target_id = wp_insert_post( wp_slash( array( 'post_title' => 'Nested leaflets', 'post_status' => 'draft', 'post_content' => $content ) ), true );
	file_editor_assert( is_int( $target_id ) && get_post( $target_id )->post_content === $content, 'WordPress stored the nested source byte for byte.' );
	$saved  = file_editor_replace( $target_id, $second, 'Nouvelle feuille', 2 );
	file_editor_assert( str_starts_with( $saved, $prefix ) && str_ends_with( $saved, $suffix ), 'A reviewed replacement of the second File block preserves every neighbouring byte.' );
	$edited = parse_blocks( substr( $saved, strlen( $prefix ), -strlen( $suffix ) ) );
	file_editor_assert( 1 === count( $edited ) && 'core/file' === $edited[0]['blockName'] && $second['id'] === $edited[0]['attrs']['id'] && str_contains( $edited[0]['innerHTML'], '>Nouvelle feuille</a>' ), 'Only the selected File block acquires the approved PDF and label.' );

	$blocks = array();
	PostFiles\ranges( '<!-- wp:paragraph {broken} --><!-- /wp:paragraph --><!-- wp:paragraph --><!-- /wp:paragraph -->', $refs, $blocks );
	file_editor_assert( null === $blocks[1]['attrs'] && array() === $blocks[2]['attrs'], 'Invalid attribute JSON and omitted block attributes retain distinct values.' );
	foreach ( array( '<!-- wp:file /-->', '<!-- /wp:file -->', '<!-- wp:group -->', '<!-- wp:group --><!-- /wp:file -->' ) as $broken ) {
		$scan = PostFiles\ranges( $broken );
		file_editor_assert( is_wp_error( $scan ) && 'church_connector_rest_post_blocks' === $scan->get_error_code(), 'An incomplete or unsupported File block structure must be reported.' );
	}
	$file_block = '<!-- wp:file --><!-- /wp:file -->';
	$fifty      = str_repeat( $file_block, 50 );
	file_editor_assert( 50 === count( PostFiles\ranges( $fifty ) ) && is_wp_error( PostFiles\ranges( $fifty . $file_block ) ), 'The scanner accepts 50 File blocks and refuses the fifty-first.' );
	$void_block = '<!-- wp:latest-posts /-->';
	$thousand   = str_repeat( $void_block, 1000 );
	$blocks     = PostDetails\locations( $thousand );
	file_editor_assert( is_array( $blocks ) && 1000 === count( $blocks ) && is_wp_error( PostDetails\locations( $thousand . $void_block ) ), 'Selection counts self-closing blocks towards the 1000 block limit.' );
}

$first  = file_editor_pdf( 'previous-magazine.pdf' );
$second = file_editor_pdf( 'december-magazine.pdf' );
$spacer = "\n\n<!-- wp:spacer {\"height\":\"4em\"} -->\n" . '<div style="height:4em" aria-hidden="true" class="wp-block-spacer"></div>' . "\n<!-- /wp:spacer -->";
$cases  = array();

file_editor_check_scanner( $first, $second );

foreach ( array( 'modern', 'faulty-label', 'legacy-download', 'download', 'preview-off', 'new-tab' ) as $shape ) {
	$source = file_editor_fixture( $first, $shape ) . $spacer;
	$fixture_id     = wp_insert_post( wp_slash( array( 'post_title' => $shape . ' File block', 'post_content' => $source, 'post_status' => 'draft' ) ) );
	$source = get_post( $fixture_id )->post_content;
	$suffix = substr( $source, PostFiles\ranges( $source )[0]['end'] );
	file_editor_assert( str_contains( $suffix, 'height:4em' ), 'Source contains the saved spacer.' );
	foreach ( array( 'December Parish & People (PDF)', 'Embed of “Hymns” & the choir' ) as $pass => $label ) {
		$media = 0 === $pass ? $second : $first;
		$saved = file_editor_replace( $fixture_id, $media, $label );
		file_editor_assert( str_ends_with( $saved, $suffix ) && 'draft' === get_post_status( $fixture_id ), 'Preserve adjacent spacer and draft status: ' . $shape . '-' . $pass );
		$block   = parse_blocks( $saved )[0];
		$html    = new WP_HTML_Tag_Processor( $block['innerHTML'] );
		$render  = new WP_HTML_Tag_Processor( do_blocks( $saved ) );
		$preview = 'preview-off' !== $shape;
		$button  = in_array( $shape, array( 'legacy-download', 'download' ), true );
		file_editor_assert( $preview === $html->next_tag( 'OBJECT' ) && $preview === $render->next_tag( 'OBJECT' ), 'Preserve preview visibility.' );
		if ( $preview ) {
			file_editor_assert( $html->get_attribute( 'aria-label' ) === $label && $html->get_attribute( 'data' ) === $media['href'] && $html->get_attribute( 'style' ) === 'width:100%;height:880px', 'Save the exact native embed label, attachment and height.' );
			file_editor_assert( $render->get_attribute( 'aria-label' ) === sprintf( __( 'Embed of %s.' ), $label ), 'Core supplies the translated embed description once.' );
		}
		$cases[ $shape . '-' . $pass ] = array( 'source' => $source, 'saved' => $saved, 'label' => $label, 'id' => $media['id'], 'url' => $media['href'], 'preview' => $preview, 'button' => $button, 'target' => 'new-tab' === $shape ? '_blank' : null );
		$source = $saved;
	}
}

$evidence = file_editor_fixture( $first, 'modern' );
foreach ( array(
	'rich label'       => str_replace( '>Earlier magazine</a>', '><em>Earlier magazine</em></a>', $evidence ),
	'custom HTML'      => str_replace( '</div>', '<span>Authored text</span></div>', $evidence ),
	'wrong height'     => str_replace( 'height:880px', 'height:900px', $evidence ),
	'custom behaviour' => str_replace( '<a id=', '<a data-local-action="toggle" id=', $evidence ),
	'custom button'    => str_replace( 'wp-element-button', 'my-button', file_editor_fixture( $first, 'download' ) ),
	'named download'   => str_replace( ' download aria-', ' download="custom-name.pdf" aria-', file_editor_fixture( $first, 'download' ) ),
	'authored label'    => str_replace( 'aria-label="Earlier magazine"', 'aria-label="The large-print accessible edition"', $evidence ),
	'bound fields'     => str_replace( '<!-- wp:file {', '<!-- wp:file {"metadata":{"bindings":{"fileName":{"source":"test/source"}}},', $evidence ),
) as $name => $source ) {
	$fixture_id      = wp_insert_post( wp_slash( array( 'post_title' => $name, 'post_content' => $source, 'post_status' => 'draft' ) ) );
	$before  = get_post( $fixture_id )->post_content;
	$state   = file_editor_tool( 'get-post-workflow', array( 'id' => $fixture_id ) );
	$preview = wp_get_ability( 'church-connector/preview-pdf-replacement' )->execute( array( 'site_url' => home_url(), 'id' => $fixture_id, 'state_hash' => $state['post']['state_hash'], 'file_block' => 1, 'attachment_id' => $second['id'], 'label' => 'New issue' ) );
	file_editor_assert( is_wp_error( $preview ) && 'church_connector_rest_pdf_block' === $preview->get_error_code() && $before === get_post( $fixture_id )->post_content, 'Unrecognised shape must be refused before writing: ' . $name );
}
file_put_contents( '/reports/pdf-editor-cases.json', wp_json_encode( array( 'wordpress' => $GLOBALS['wp_version'], 'cases' => $cases ) ) );
