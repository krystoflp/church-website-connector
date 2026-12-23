<?php
/** Native regression checks for metadata saves and the PDF shown in publication previews. */
use ChurchWebsiteConnector\RestTools;

require_once '/wordpress/wp-load.php';

if ( file_exists( '/provider-fixtures/GeneratePress-AI-MCP.php' ) ) {
	require_once '/provider-fixtures/GeneratePress-AI-MCP.php';
	require_once '/provider-fixtures/GeneratePress-AI-OAuth.php';
} else {
	// Public CI exercises registered abilities without distributing the provider.
	class GeneratePress_AI_MCP {}
	class GeneratePress_AI_OAuth {}
}
define( 'GENERATEPRESS_AI_VERSION', '1.0.0' );
wp_set_current_user( 1 );
$original_zone = get_option( 'timezone_string' );
update_option( 'timezone_string', 'Europe/London' );
$checks = array();
function guard_assert( $ok, $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( 'PUBLICATION: ' . $label );
	}
	$GLOBALS['checks'][] = $label;
}
function guard_call( $ability, $args ) {
	return wp_get_ability( 'church-connector/' . $ability )->execute( $args + array( 'site_url' => home_url() ) );
}
function guard_ok( $result ) {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_code() . ': ' . $result->get_error_message() );
	}
	return $result;
}
function guard_error( $result, $code ) {
	return is_wp_error( $result ) && $result->get_error_code() === 'church_connector_rest_' . $code && $result->get_error_data()['status'] === 409;
}
function guard_state( $fixture_id, $metadata = false ) {
	$target = array( 'kind' => get_post_type( $fixture_id ), 'id' => $fixture_id );
	$read   = guard_ok( guard_call( $metadata ? 'get-item-details' : 'get-publication-workflow', $target ) );
	return $target + array( 'state_hash' => $read[ $metadata ? 'item' : 'post' ]['state_hash'] );
}
function guard_title( $fixture_id, $title ) {
	return guard_call( 'preview-item-update', guard_state( $fixture_id, true ) + array( 'changes' => array( 'title' => $title ) ) );
}
function guard_apply( $preview, $tool = 'apply-item-update', $confirmation = 'approved' ) {
	return guard_call( $tool, array( 'preview_token' => guard_ok( $preview )['preview_token'], $confirmation => true ) );
}
function guard_scheduled( $kind, $timestamp ) {
	// Seed a genuinely due item as it would be stored while WP-Cron is delayed.
	$seed = static function ( $data ) {
		$data['post_status'] = 'future';
		return $data;
	};
	add_filter( 'wp_insert_post_data', $seed );
	try {
		$fixture_date = gmdate( 'Y-m-d H:i:s', $timestamp );
		return wp_insert_post( array( 'post_type' => $kind, 'post_title' => 'Original title', 'post_status' => 'future', 'post_date' => get_date_from_gmt( $fixture_date ), 'post_date_gmt' => $fixture_date ), true );
	} finally {
		remove_filter( 'wp_insert_post_data', $seed );
	}
}
foreach ( array( 'post', 'page' ) as $kind ) {
	$when = time() + DAY_IN_SECONDS;
	$fixture_id   = guard_scheduled( $kind, $when );
	$saved = guard_ok( guard_apply( guard_title( $fixture_id, 'New title' ) ) );
	guard_assert( $saved['updated'] && get_post( $fixture_id )->post_title === 'New title' && get_post_status( $fixture_id ) === 'future' && get_post( $fixture_id )->post_date_gmt === gmdate( 'Y-m-d H:i:s', $when ) && wp_next_scheduled( 'publish_future_post', array( $fixture_id ) ) === $when, 'Upcoming ' . $kind . ' accepts the title and keeps the exact date and cron event' );
	$due = time() - 300;
	$fixture_id  = guard_scheduled( $kind, $due );
	guard_assert( guard_error( guard_title( $fixture_id, 'Unapproved publication' ), 'metadata_status' ), 'Overdue ' . $kind . ' refuses a title-only preview' );
	guard_assert( get_post( $fixture_id )->post_title === 'Original title' && get_post_status( $fixture_id ) === 'future' && wp_next_scheduled( 'publish_future_post', array( $fixture_id ) ) === $due, 'Overdue ' . $kind . ' retains title, status and cron event' );
	do_action( 'publish_future_post', $fixture_id );
	guard_assert( get_post_status( $fixture_id ) === 'publish' && get_post( $fixture_id )->post_title === 'Original title', 'WordPress can still publish the due ' . $kind . ' through its native cron hook' );
}
$when    = time() + 65;
$fixture_id      = guard_scheduled( 'post', $when );
$preview = guard_ok( guard_title( $fixture_id, 'Title reviewed before due window' ) );
sleep( max( 0, $when - 59 - time() ) );
guard_assert( guard_error( guard_apply( $preview ), 'metadata_status' ) && get_post_status( $fixture_id ) === 'future' && get_post( $fixture_id )->post_title === 'Original title' && wp_next_scheduled( 'publish_future_post', array( $fixture_id ) ) === $when, 'Crossing the publication threshold after preview stops apply without writing' );

$fixture_id      = wp_insert_post( array( 'post_title' => 'Original draft', 'post_status' => 'draft' ) );
$term    = wp_insert_term( 'Publication guard', 'category' )['term_id'];
$preview = guard_call( 'preview-item-update', guard_state( $fixture_id, true ) + array( 'changes' => array( 'title' => 'Reviewed draft title', 'categories' => array( $term ) ) ) );
$categories_before = wp_get_post_categories( $fixture_id );
$force   = static function ( $data, $args ) use ( $fixture_id ) {
	if ( ( $args['ID'] ?? 0 ) === $fixture_id ) {
		$data['post_status'] = 'publish';
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $force, 100, 2 );
$decorate_query = static function ( $query ) {
	return str_starts_with( $query, 'UPDATE ' ) ? $query . ' /* fixture query monitor */' : $query;
};
add_filter( 'query', $decorate_query, PHP_INT_MIN );
$other_page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Separate item' ) );
$other_write = static function ( $target ) use ( $fixture_id, $other_page ) {
	if ( $target === $fixture_id ) {
		wp_update_post( array( 'ID' => $other_page, 'post_title' => 'Separate save completed' ) );
	}
};
$attach_other_write = static function ( $prepared ) use ( $other_write ) {
	add_action( 'pre_post_update', $other_write, PHP_INT_MAX );
	return $prepared;
};
add_filter( 'rest_pre_insert_post', $attach_other_write );
try {
	guard_assert( guard_error( guard_apply( $preview ), 'metadata_status' ) && get_post_status( $fixture_id ) === 'draft' && get_post( $fixture_id )->post_title === 'Original draft' && wp_get_post_categories( $fixture_id ) === $categories_before, 'A late status change blocks the entire metadata save, including title and categories' );
	guard_assert( ! doing_action( 'pre_post_update' ) && ! rest_get_server()->is_dispatching(), 'Refusing a late change leaves the WordPress save hook and REST request finished' );
	guard_assert( get_post( $other_page )->post_title === 'Separate save completed', 'An unrelated nested page save completes while the conflicting write is refused' );
} finally {
	remove_filter( 'rest_pre_insert_post', $attach_other_write );
	remove_action( 'pre_post_update', $other_write, PHP_INT_MAX );
	remove_filter( 'query', $decorate_query, PHP_INT_MIN );
	remove_filter( 'wp_insert_post_data', $force, 100 );
}
guard_ok( guard_apply( guard_title( $fixture_id, 'Reviewed draft title' ) ) );
guard_assert( get_post_status( $fixture_id ) === 'draft' && get_post( $fixture_id )->post_title === 'Reviewed draft title', 'A fresh draft title edit works after a refused save' );
$approved = guard_title( $fixture_id, 'Title before an independent publication' );
$publish_separately = static function ( $post ) use ( $fixture_id ) {
	if ( $post->ID === $fixture_id ) {
		wp_publish_post( $fixture_id );
	}
};
add_action( 'rest_after_insert_post', $publish_separately );
try {
	guard_assert( guard_error( guard_apply( $approved ), 'update_unverified' ) && get_post_status( $fixture_id ) === 'publish', 'An independent publication after the save is reported on read-back' );
} finally {
	remove_action( 'rest_after_insert_post', $publish_separately );
}

function guard_pdf( $filename ) {
	$upload = wp_upload_bits( $filename, null, "%PDF-1.4\n" . $filename . "\n%%EOF" );
	$fixture_id     = wp_insert_attachment( array( 'post_title' => $filename, 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit' ), $upload['file'] );
	return array( 'id' => $fixture_id, 'href' => wp_get_attachment_url( $fixture_id ) );
}
$current = guard_pdf( 'current-guard-notice.pdf' );
$old     = guard_pdf( 'earlier-guard-notice.pdf' );
$url     = $current['href'];
$path    = wp_parse_url( $url, PHP_URL_PATH );
$link    = '<a href="' . $url . '">Notice</a>';
$wrong   = '<a href="' . $old['href'] . '">Older notice</a>';
$button  = '<a download href="' . $url . '">Download</a>';
$embed   = '<object type="application/pdf" data="' . $url . '"></object>';
$fixture_date    = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
$date_local = str_replace( ' ', 'T', get_date_from_gmt( $fixture_date ) );
$future_local = wp_date( 'Y-m-d\TH:i:s', time() + DAY_IN_SECONDS );
function guard_block( $attrs, $html ) {
	return get_comment_delimited_block_content( 'core/file', $attrs, '<div class="wp-block-file">' . $html . '</div>' );
}
function guard_draft( $kind, $content ) {
	global $fixture_date;
	return wp_insert_post( wp_slash( array( 'post_title' => 'Publication test', 'post_type' => $kind, 'post_status' => 'draft', 'post_date' => get_date_from_gmt( $fixture_date ), 'post_date_gmt' => $fixture_date, 'post_content' => $content ) ), true );
}
function guard_publish_preview( $fixture_id ) {
	if ( 'page' === get_post_type( $fixture_id ) ) {
		return guard_call( 'preview-page-publication', guard_state( $fixture_id ) + array( 'date_local' => $GLOBALS['date_local'] ) );
	}
	// The immediate post workflow uses its own state reader.
	$post = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $fixture_id ) ) )['post'];
	return guard_call( 'preview-draft-publish', array( 'id' => $fixture_id, 'state_hash' => $post['state_hash'] ) );
}
$valid = guard_block( $current, $link );
foreach ( array(
	'visible link' => array( $current, $wrong . $button . $embed ),
	'download button' => array( $current, $link . str_replace( $url, $old['href'], $button ) ),
	'embedded preview' => array( $current, $link . str_replace( $url, $old['href'], $embed ) ),
	'first of multiple links' => array( $current, $wrong . $link ),
	'present embed with missing data' => array( $current, $link . '<object type="application/pdf"></object>' ),
	'present link with missing href' => array( $current, '<a>Notice</a>' . $button ),
	'empty markup with only a saved URL' => array( $current, '' ),
	'query selecting another resource' => array( $current, str_replace( $url, $url . '?file=older', $link ) ),
	'cross-site URL with same path' => array( $current, str_replace( $url, 'https://another.example' . $path, $link ) ),
	'network-path URL on another host' => array( $current, str_replace( $url, '//another.example' . $path, $link ) ),
	'custom iframe with separately supplied content' => array( $current, $link . '<iframe src="' . $url . '" srcdoc="other content"></iframe>' ),
	'stored href' => array( array( 'href' => $old['href'] ) + $current, $link ),
	'stored textLinkHref' => array( $current + array( 'textLinkHref' => $old['href'] ), $link ),
) as $label => list( $attrs, $html ) ) {
	$bad = guard_block( $attrs, $html );
	$fixture_id  = guard_draft( 'post', $valid . '<!-- wp:group --><div>' . $bad . '</div><!-- /wp:group -->' );
	$r   = guard_publish_preview( $fixture_id );
	guard_assert( guard_error( $r, 'pdf_target' ) && str_contains( $r->get_error_message(), 'File block 2' ) && get_post_status( $fixture_id ) === 'draft', 'Publishing identifies the affected nested block for ' . $label );
}
foreach ( array(
	'link only' => $link,
	'link and download' => $link . $button,
	'link and preview' => $link . $embed,
	'root-relative link and viewer fragment' => str_replace( $url, $path . '#page=2', $link ) . $embed . $button,
	'same host with default port and different capitalisation' => str_replace( $url, 'https://CONNECTOR.EXAMPLE:443' . $path, $link ),
	'same-origin network-path link' => str_replace( $url, '//connector.example' . $path, $link ),
) as $label => $html ) {
	$fixture_id     = guard_draft( 'post', guard_block( $current, $html ) );
	$before = get_post( $fixture_id )->post_content;
	$p      = guard_ok( guard_publish_preview( $fixture_id ) );
	$file   = $p['post']['file_blocks'][0];
	if ( 'link only' === $label ) {
		$previous_review                      = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $fixture_id ) ) )['post']['file_blocks'][0];
		$previous_review['media_library_pdf'] = $file['media_library_pdf'];
		guard_assert( wp_json_encode( $previous_review ) === wp_json_encode( $file ), 'A previously valid PDF preview retains its original hash input across the upgrade' );
	}
	guard_ok( guard_apply( $p, 'apply-draft-publish', 'confirm_publish' ) );
	guard_assert( $file['link_url'] === $url && $file['media_library_pdf']['sha256'] === hash_file( 'sha256', get_attached_file( $current['id'] ) ) && get_post_status( $fixture_id ) === 'publish' && get_post( $fixture_id )->post_content === $before, 'Valid ' . $label . ' publishes with the reviewed PDF bytes and original markup' );
}
// Browser resolution depends on the exact public directory, including its trailing slash.
$base = 'https://connector.example/parish/news/weekly/';
$approved = 'https://connector.example/parish/files/Minutes.pdf';
$relative = '../../files/Minutes.pdf#page=7';
$matcher = static fn( $value, $from ) => \ChurchWebsiteConnector\PostFiles\matches_pdf_url( $value, $approved, $from );
guard_assert( $matcher( $relative, $base ) && ! $matcher( $relative, untrailingslashit( $base ) ) && ! $matcher( $relative, $base . 'more/' ), 'The same reference matches only the reviewed public directory' );
foreach ( array( '', '#page=7', '../../files/minutes.pdf', '../../files/%4Dinutes.pdf', '../../files%2FMinutes.pdf', '../../files/Minutes.pdf?x', '%2e%2e/../files/Minutes.pdf', '..\\../files/Minutes.pdf', " \t" . $relative, '//other.example/parish/files/Minutes.pdf' ) as $bad_url ) {
	guard_assert( ! $matcher( $bad_url, $base ), 'Ambiguous, indirect and different file paths stay refused' );
}
global $wp_rewrite;
$structure = get_option( 'permalink_structure' );
$wp_rewrite->set_permalink_structure( '/%postname%/' );
flush_rewrite_rules( false );
$relative = '..' . $path . '#page=7';
$links = str_replace( $url, $relative, $link . $button . $embed );
$values = array( 'href' => $relative, 'textLinkHref' => $relative ) + $current;
$document = guard_block( $values, $links );
foreach ( array( 'page', 'post' ) as $kind ) {
	$doc_id = guard_draft( $kind, $document );
	wp_update_post( array( 'ID' => $doc_id, 'post_title' => 'Relative document ' . $kind ) );
	$draft_url = get_preview_post_link( $doc_id );
	$p = guard_ok( guard_publish_preview( $doc_id ) );
	$public = $p['post']['document_base'];
	guard_assert( $public !== $draft_url && str_ends_with( $public, '/' ) && $p['post']['file_blocks'][0]['media_library_pdf']['url'] === $url, 'Relative attributes and HTML use the proposed public permalink' );
	$saved_doc = guard_ok( guard_apply( $p, 'apply-draft-publish', 'confirm_publish' ) );
	guard_assert( $saved_doc['verified'] && get_permalink( $doc_id ) === $public && get_post( $doc_id )->post_content === $document, 'All relative targets and fragments survived native publication' );
	if ( 'page' === $kind ) {
		$live_doc = $doc_id;
		$revision = _wp_put_post_revision( get_post( $live_doc ) );
		wp_update_post( array( 'ID' => $live_doc, 'post_content' => 'Interim content' ) );
		$restore = guard_ok( guard_call( 'preview-revision-restore', guard_state( $live_doc ) + array( 'revision_id' => $revision ) ) );
		guard_assert( $public === $restore['post']['document_base'], 'Restoration uses the current receiving page' );
		guard_ok( guard_apply( $restore, 'apply-revision-restore', 'confirm_restore' ) );
	}
}
$shared = wp_insert_post( wp_slash( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Relative document', 'post_content' => $document ) ) );
$reference = get_comment_delimited_block_content( 'core/block', array( 'ref' => $shared ), '' );
$incoming = guard_draft( 'page', $reference );
$transfer = static fn() => guard_call( 'preview-page-body-transfer', guard_state( $live_doc ) + array( 'source_id' => $incoming, 'source_state_hash' => guard_state( $incoming )['state_hash'] ) );
$preview = guard_ok( $transfer() );
guard_assert( $preview['post']['document_base'] === get_permalink( $live_doc ) && $preview['post']['document_base'] !== get_permalink( $incoming ), 'Shared content uses the live destination during transfer' );
guard_ok( guard_apply( $preview, 'apply-post-edit' ) );
guard_assert( get_post( $live_doc )->post_content === $reference && get_post( $shared )->post_content === $document, 'Transfer keeps the pattern and its original destinations' );
$child = guard_draft( 'page', $reference );
wp_update_post( array( 'ID' => $child, 'post_parent' => $live_doc, 'post_title' => 'Deeper page' ) );
guard_assert( guard_error( guard_publish_preview( $child ), 'pattern_file' ), 'The same pattern resolves to a different file one level deeper' );
$text_upload = wp_upload_bits( 'agenda.txt', null, 'Agenda for review' );
$text_id = wp_insert_attachment( array( 'post_title' => 'Agenda', 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ), $text_upload['file'] );
$text_relative = '..' . wp_parse_url( wp_get_attachment_url( $text_id ), PHP_URL_PATH );
$text_link = '<a href="' . $text_relative . '">Agenda</a>';
$text_page = guard_draft( 'page', guard_block( array( 'id' => $text_id, 'href' => $text_relative ), $text_link ) );
wp_update_post( array( 'ID' => $text_page, 'post_title' => 'Document review' ) );
$text_preview = guard_ok( guard_publish_preview( $text_page ) );
$verified_text = $text_preview['post']['file_blocks'][0]['media_library_document'];
guard_assert( $verified_text['attachment_id'] === $text_id && hash( 'sha256', 'Agenda for review' ) === $verified_text['sha256'], 'A relative non-PDF document also requires its exact local attachment and bytes' );
file_put_contents( $text_upload['file'], 'Different agenda' );
guard_assert( is_wp_error( guard_apply( $text_preview, 'apply-draft-publish', 'confirm_publish' ) ) && 'draft' === get_post_status( $text_page ), 'A document changed in place needs fresh approval' );
guard_assert( guard_error( guard_publish_preview( guard_draft( 'page', guard_block( array(), $text_link ) ) ), 'file_reference' ), 'An unbound relative document cannot be verified by filename' );
$doc_id = guard_draft( 'page', $document );
wp_update_post( array( 'ID' => $doc_id, 'post_title' => 'Relative document post' ) );
guard_assert( is_wp_error( guard_publish_preview( $doc_id ) ), 'An existing post owns the proposed page address' );
wp_update_post( array( 'ID' => $doc_id, 'post_title' => 'Reviewed directory' ) );
guard_assert( is_wp_error( guard_call( 'preview-publication-schedule', guard_state( $doc_id ) + array( 'date_local' => $future_local ) ) ) && ! wp_next_scheduled( 'publish_future_post', array( $doc_id ) ), 'A later cron run cannot inherit approval for a directory-dependent link' );
$p = guard_ok( guard_publish_preview( $doc_id ) );
$change_slug = static function ( $data, $input ) use ( $doc_id ) {
	if ( $doc_id === (int) ( $input['ID'] ?? 0 ) ) {
		$data['post_name'] = 'changed-during-write';
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $change_slug, 10, 2 );
guard_assert( is_wp_error( guard_apply( $p, 'apply-draft-publish', 'confirm_publish' ) ) && 'draft' === get_post_status( $doc_id ), 'The prepared native slug must still produce the approved destination' );
remove_filter( 'wp_insert_post_data', $change_slug );
$p = guard_ok( guard_publish_preview( $doc_id ) );
$wp_rewrite->set_permalink_structure( '/%postname%' );
flush_rewrite_rules( false );
guard_assert( is_wp_error( guard_apply( $p, 'apply-draft-publish', 'confirm_publish' ) ) && 'draft' === get_post_status( $doc_id ), 'Even a base change reaching the same file invalidates approval' );
$wp_rewrite->set_permalink_structure( '/%postname%/' );
flush_rewrite_rules( false );
$p = guard_ok( guard_publish_preview( $doc_id ) );
$after_route = static function ( $permalink, $id ) use ( $doc_id ) {
	return $id === $doc_id && 'publish' === get_post_status( $id ) ? home_url( '/changed-after-save/' ) : $permalink;
};
add_filter( 'page_link', $after_route, 10, 2 );
try {
	$result = guard_apply( $p, 'apply-draft-publish', 'confirm_publish' );
	guard_assert( guard_error( $result, 'post_read_back' ) && 'publish' === get_post_status( $doc_id ), 'A changed permalink after storage is never reported as a verified publication' );
} finally {
	remove_filter( 'page_link', $after_route, 10 );
}
$wp_rewrite->set_permalink_structure( $structure );
flush_rewrite_rules( false );
$fixture_page = guard_draft( 'page', guard_block( $current, $wrong ) );
guard_assert( guard_error( guard_publish_preview( $fixture_page ), 'pdf_target' ), 'Immediate page publication rejects a mismatched PDF' );
guard_assert( guard_error( guard_call( 'preview-publication-schedule', guard_state( $fixture_page ) + array( 'date_local' => $future_local ) ), 'pdf_target' ) && ! wp_next_scheduled( 'publish_future_post', array( $fixture_page ) ), 'Scheduling a mismatched page creates no event' );
wp_update_post( wp_slash( array( 'ID' => $fixture_page, 'post_content' => $valid ) ) );
$schedule = guard_call( 'preview-publication-schedule', guard_state( $fixture_page ) + array( 'date_local' => $future_local ) );
$pdf_path = get_attached_file( $current['id'] );
$bytes    = file_get_contents( $pdf_path );
file_put_contents( $pdf_path, $bytes . 'changed' );
$stale = guard_apply( $schedule, 'apply-publication-schedule', 'confirm_schedule_change' );
guard_assert( guard_error( $stale, 'stale' ) && get_post_status( $fixture_page ) === 'draft', 'The schedule apply rechecks PDF bytes even at the same URL' );
$fresh = \ChurchWebsiteConnector\RestTools\review_details( $stale )['refreshed_preview'];
guard_assert( $fresh['preview_token'] !== $schedule['preview_token'] && $fresh['post']['file_blocks'][0]['media_library_pdf']['sha256'] === hash_file( 'sha256', $pdf_path ) && is_wp_error( guard_apply( $schedule, 'apply-publication-schedule', 'confirm_schedule_change' ) ), 'The refresh reviews the new PDF bytes and invalidates the earlier approval' );
file_put_contents( $pdf_path, $bytes );
$restored = guard_apply( $fresh, 'apply-publication-schedule', 'confirm_schedule_change' );
guard_assert( guard_error( $restored, 'stale' ) && ! wp_next_scheduled( 'publish_future_post', array( $fixture_page ) ), 'A second change to the attachment still requires a fresh schedule approval' );
guard_ok( guard_apply( \ChurchWebsiteConnector\RestTools\review_details( $restored )['refreshed_preview'], 'apply-publication-schedule', 'confirm_schedule_change' ) );
wp_update_post( wp_slash( array( 'ID' => $fixture_page, 'post_content' => guard_block( $current, $wrong ) ) ) );
guard_assert( guard_error( guard_call( 'preview-publication-schedule', guard_state( $fixture_page ) + array( 'date_local' => $future_local ) ), 'pdf_target' ), 'Rescheduling checks links edited since the original schedule' );
$schedule_error = guard_call( 'preview-publication-schedule', guard_state( $fixture_page ) + array( 'date_local' => $future_local ) );
$cron_before = wp_next_scheduled( 'publish_future_post', array( $fixture_page ) );
$repaired = guard_ok( guard_apply( \ChurchWebsiteConnector\RestTools\review_details( $schedule_error )['correction_preview'], 'apply-post-edit' ) );
guard_assert( 'future' === $repaired['post']['status'] && $cron_before === wp_next_scheduled( 'publish_future_post', array( $fixture_page ) ) && ! str_contains( get_post( $fixture_page )->post_content, $old['href'] ), 'Repairing a scheduled page preserves the exact native publication event' );
$cancel = guard_call( 'preview-cancel-schedule', guard_state( $fixture_page ) );
guard_ok( guard_apply( $cancel, 'apply-publication-schedule', 'confirm_schedule_change' ) );
guard_assert( get_post_status( $fixture_page ) === 'draft' && ! wp_next_scheduled( 'publish_future_post', array( $fixture_page ) ), 'A mistaken PDF never prevents cancelling the existing schedule' );

$simple = guard_draft( 'post', guard_block( $current, $wrong ) );
$mismatch = guard_publish_preview( $simple );
$details = \ChurchWebsiteConnector\RestTools\review_details( $mismatch );
guard_assert( 'earlier-guard-notice.pdf' === $details['linked_filename'] && 'current-guard-notice.pdf' === $details['expected_filename'] && 'replace_pdf' === $details['correction_preview']['operation'], 'A publication mismatch identifies both files and prepares a separate repair' );
$repair = $details['correction_preview'];
guard_assert( is_wp_error( guard_apply( $repair, 'apply-draft-publish', 'confirm_publish' ) ) && get_post_status( $simple ) === 'draft' && str_contains( get_post( $simple )->post_content, $old['href'] ), 'A repair token cannot publish the notice or change its content during review' );
guard_ok( guard_apply( $repair, 'apply-post-edit' ) );
guard_assert( get_post_status( $simple ) === 'draft' && ! str_contains( get_post( $simple )->post_content, $old['href'] ), 'Approving only the correction repairs the link and preserves draft status' );
$protected = guard_draft( 'page', guard_block( $current, $wrong . '<iframe srcdoc="custom"></iframe>' ) );
$manual_issue = \ChurchWebsiteConnector\RestTools\review_details( guard_publish_preview( $protected ) );
guard_assert( empty( $manual_issue['correction_preview'] ) && $manual_issue['edit_url'] === get_edit_post_link( $protected, 'raw' ), 'Custom PDF markup returns its editor link and no repair token' );
$moved = guard_draft( 'post', guard_block( $current, $wrong ) );
$repair = \ChurchWebsiteConnector\RestTools\review_details( guard_publish_preview( $moved ) )['correction_preview'];
wp_update_post( wp_slash( array( 'ID' => $moved, 'post_content' => $valid . guard_block( $current, $wrong ) ) ) );
$changed = guard_apply( $repair, 'apply-post-edit' );
guard_assert( guard_error( $changed, 'stale' ) && empty( \ChurchWebsiteConnector\RestTools\review_details( $changed )['refreshed_preview'] ) && str_contains( get_post( $moved )->post_content, $old['href'] ), 'Moving the selected File block asks for identification and cannot retarget the edit' );
$title = guard_ok( guard_title( $simple, 'Requested title' ) );
wp_update_post( array( 'ID' => $simple, 'post_title' => 'Another editor’s title' ) );
$stale = guard_apply( $title );
$fresh = \ChurchWebsiteConnector\RestTools\review_details( $stale )['refreshed_preview'];
guard_assert( guard_error( $stale, 'stale' ) && 'Another editor’s title' === $fresh['diff']['title']['before'] && 'Requested title' === $fresh['diff']['title']['after'] && 'Another editor’s title' === get_the_title( $simple ), 'A stale title edit shows the current and proposed titles without writing' );
$no_approval = guard_call( 'apply-item-update', array( 'preview_token' => $fresh['preview_token'], 'approved' => false ) );
guard_assert( is_wp_error( $no_approval ) && is_wp_error( guard_apply( $title ) ), 'Fresh approval is required and the superseded title token cannot be reused' );
guard_ok( guard_apply( $fresh ) );
guard_assert( 'Requested title' === get_the_title( $simple ) && get_post_status( $simple ) === 'draft', 'Only the newly approved title is saved' );
$prior = guard_ok( guard_title( $simple, 'First tab' ) );
$slot = \ChurchWebsiteConnector\RestTools\stage_name( get_current_user_id() );
$prior_record = get_option( $slot );
$other_tab = guard_ok( guard_title( $simple, 'Second tab' ) );
$blocked = \ChurchWebsiteConnector\RestTools\preview( guard_state( $simple, true ) + array( 'site_url' => home_url(), 'changes' => array( 'title' => 'First tab' ) ), $prior_record );
guard_assert( guard_error( $blocked, 'token' ) && get_option( $slot )['token_hash'] === hash( 'sha256', $other_tab['preview_token'] ), 'Refreshing a superseded request preserves the new preview in another tab' );
guard_ok( guard_apply( $other_tab ) );
$notice_id = guard_draft( 'post', $valid );
$reviewed  = guard_publish_preview( $notice_id );
wp_update_post( wp_slash( array( 'ID' => $notice_id, 'post_content' => guard_block( $current, $wrong ) ) ) );
guard_assert( guard_error( guard_apply( $reviewed, 'apply-draft-publish', 'confirm_publish' ), 'stale' ) && get_post_status( $notice_id ) === 'draft', 'Changing the visitor link after approval invalidates the publication token' );
$state  = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $notice_id ) ) )['post'];
$repair = guard_call( 'preview-pdf-replacement', array( 'id' => $notice_id, 'state_hash' => $state['state_hash'], 'file_block' => 1, 'attachment_id' => $current['id'], 'label' => 'Corrected weekly notice' ) );
$before_repair = get_post( $notice_id )->post_content;
foreach ( array( 'missing', 'different' ) as $digest_case ) {
	$record = get_option( $slot );
	if ( 'missing' === $digest_case ) {
		unset( $record['replacement_content_hash'] ); // An approval staged on 1.13.7.
	} else {
		$record['replacement_content_hash'] = hash( 'sha256', 'Different saved markup with the same review summary' );
	}
	update_option( $slot, $record, false );
	$refused = guard_apply( $repair, 'apply-post-edit' );
	guard_assert( guard_error( $refused, 'stale' ) && get_post( $notice_id )->post_content === $before_repair, 'A ' . $digest_case . ' PDF output digest cannot authorise an edit' );
	$refreshed = \ChurchWebsiteConnector\RestTools\review_response( $refused );
	guard_assert( str_contains( $refreshed['message'], 'exact replacement markup' ) && is_wp_error( guard_apply( $repair, 'apply-post-edit' ) ), 'The refreshed PDF approval explains the markup check and supersedes the old token' );
	$repair = $refreshed['data']['refreshed_preview'];
}
$expected_digest = get_option( $slot )['replacement_content_hash'];
guard_ok( guard_apply( $repair, 'apply-post-edit' ) );
guard_assert( hash( 'sha256', get_post( $notice_id )->post_content ) === $expected_digest, 'Saved replacement bytes match the exact approved output' );
guard_ok( guard_apply( guard_publish_preview( $notice_id ), 'apply-draft-publish', 'confirm_publish' ) );
guard_assert( get_post_status( $notice_id ) === 'publish' && ! str_contains( get_post( $notice_id )->post_content, $old['href'] ), 'Replacing the mismatched PDF restores the normal notice publication workflow' );
$manual_id = guard_draft( 'post', guard_block( array(), '<a href="https://external.example/notice.pdf">Other document</a>' ) );
$manual = guard_ok( guard_publish_preview( $manual_id ) )['post']['file_blocks'][0];
guard_assert( empty( $manual['attachment_id'] ) && ! isset( $manual['media_library_pdf'] ) && $manual['link_url'] === 'https://external.example/notice.pdf', 'An unlinked external File block stays available for manual review without a verified hash' );

// A token created before publication previews included wording must require a new decision.
foreach ( array( 'publish' => 'post', 'publish_page' => 'page', 'schedule' => 'post' ) as $operation => $kind ) {
	$source     = '<!-- wp:paragraph --><p>Morning worship begins at ten.</p><!-- /wp:paragraph -->';
	$wording_id = guard_draft( $kind, $source );
	wp_update_post( array( 'ID' => $wording_id, 'post_excerpt' => 'Sunday service' ) );
	$schedule = 'schedule' === $operation;
	$first    = guard_ok(
		$schedule
			? guard_call( 'preview-publication-schedule', guard_state( $wording_id ) + array( 'date_local' => $future_local ) )
			: guard_publish_preview( $wording_id )
	);
	$wording = $first['post']['wording_review'];
	guard_assert( 'inline' === $wording['mode'] && $source === $wording['body_source'] && 'Sunday service' === $wording['excerpt_source'], 'First ' . $operation . ' approval includes the complete short saved wording and excerpt' );
	$legacy = get_option( $slot );
	unset( $legacy['publication_wording_reviewed'] );
	update_option( $slot, $legacy, false );
	$tool    = $schedule ? 'apply-publication-schedule' : 'apply-draft-publish';
	$confirm = $schedule ? 'confirm_schedule_change' : 'confirm_publish';
	$refused = guard_apply( $first, $tool, $confirm );
	guard_assert( is_wp_error( $refused ) && 'draft' === get_post_status( $wording_id ) && ! wp_next_scheduled( 'publish_future_post', array( $wording_id ) ), 'A legacy ' . $operation . ' approval cannot release unreviewed wording' );
	guard_assert( is_wp_error( guard_apply( $first, $tool, $confirm ) ), 'Reusing the legacy ' . $operation . ' token cannot release the draft' );
}

$wording_id = guard_draft( 'post', '<p>Same visitor-facing body throughout.</p>' );
wp_update_post( array( 'ID' => $wording_id, 'post_excerpt' => 'For the first service.' ) );
$draft_state = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $wording_id ) ) )['post'];
$date_review = guard_ok( guard_call( 'preview-draft-date', array( 'id' => $wording_id, 'state_hash' => $draft_state['state_hash'], 'date_local' => wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) ) );
guard_assert( ! isset( $date_review['post']['wording_review'] ), 'Separately saving a draft date does not ask for publication wording approval' );
wp_set_post_categories( $wording_id, array( $term ) );
$refused_date = guard_apply( $date_review, 'apply-post-edit' );
$date_message = \ChurchWebsiteConnector\RestTools\review_response( $refused_date );
guard_assert( guard_error( $refused_date, 'stale' ) && str_contains( $date_message['message'], 'categories' ) && ! str_contains( $date_message['message'], 'post content' ) && isset( $date_message['data']['refreshed_preview'] ), 'Date reapproval identifies the actual intervening field without exposing draft content' );
$first = guard_ok( guard_publish_preview( $wording_id ) );
wp_update_post( array( 'ID' => $wording_id, 'post_excerpt' => 'For both services.' ) );
$stale  = guard_apply( $first, 'apply-draft-publish', 'confirm_publish' );
guard_assert( guard_error( $stale, 'stale' ) && 'draft' === get_post_status( $wording_id ) && 'For both services.' === get_post( $wording_id )->post_excerpt, 'An excerpt-only edit invalidates publication and preserves the independently saved excerpt' );
$fresh = \ChurchWebsiteConnector\RestTools\review_details( $stale )['refreshed_preview'];
guard_assert( $first['preview_token'] !== $fresh['preview_token'] && 'For both services.' === $fresh['post']['wording_review']['excerpt_source'] && '<p>Same visitor-facing body throughout.</p>' === $fresh['post']['wording_review']['body_source'], 'After an excerpt-only edit the fresh approval contains the new excerpt and current body' );

$ran_shortcode = false;
add_shortcode(
	'wording_test',
	static function () use ( &$ran_shortcode ) {
		$ran_shortcode = true;
		return 'WordPress rendered this shortcode';
	}
);
try {
	$complex_id = guard_draft( 'post', '[wording_test]' );
	wp_update_post( array( 'ID' => $complex_id, 'post_excerpt' => 'Service details' ) );
	$complex = guard_ok( guard_publish_preview( $complex_id ) )['post']['wording_review'];
	guard_assert( ! $ran_shortcode && 'wordpress' === $complex['mode'] && ! isset( $complex['body_source'] ) && 'Service details' === $complex['excerpt_source'], 'A shortcode draft directs the user to WordPress without executing the shortcode or claiming its source is visitor-facing wording' );
	guard_assert( get_preview_post_link( $complex_id ) === $complex['preview_url'] && get_edit_post_link( $complex_id, 'raw' ) === $complex['edit_url'], 'Complex wording links to the exact native preview and editor for the draft' );
} finally {
	remove_shortcode( 'wording_test' );
}

$long_excerpt_id = guard_draft( 'post', '<p>Short body</p>' );
wp_update_post( array( 'ID' => $long_excerpt_id, 'post_excerpt' => str_repeat( 'Additional detail. ', 2000 ) ) );
$long_excerpt = guard_ok( guard_publish_preview( $long_excerpt_id ) )['post']['wording_review'];
guard_assert( 'wordpress' === $long_excerpt['mode'] && ! isset( $long_excerpt['excerpt_source'] ) && ! isset( $long_excerpt['body_source'] ) && get_preview_post_link( $long_excerpt_id ) === $long_excerpt['preview_url'], 'A long excerpt on a short post stays out of the response and points to the complete WordPress review' );

$notice = guard_draft( 'post', '<p>The fair opens at 11am.</p>' );
$first  = guard_ok( guard_publish_preview( $notice ) );
wp_update_post( array( 'ID' => $notice, 'post_content' => '<p>The fair has been cancelled.</p>' ) );
$stale  = guard_apply( $first, 'apply-draft-publish', 'confirm_publish' );
$latest = \ChurchWebsiteConnector\RestTools\review_details( $stale )['refreshed_preview'];
guard_assert( array( 'before' => '<p>The fair opens at 11am.</p>', 'after' => '<p>The fair has been cancelled.</p>' ) === $latest['post']['body_comparison'] && 'draft' === get_post_status( $notice ), 'A refreshed publication review shows the complete changed body before publication' );
guard_ok( guard_apply( $latest, 'apply-draft-publish', 'confirm_publish' ) );

$notice = guard_draft( 'page', str_repeat( 'Paragraph ', 2000 ) );
$first  = guard_ok( guard_call( 'preview-publication-schedule', guard_state( $notice ) + array( 'date_local' => $future_local ) ) );
$long   = $first['post']['wording_review'];
guard_assert( 'wordpress' === $long['mode'] && ! isset( $long['body_source'] ) && get_preview_post_link( $notice ) === $long['preview_url'], 'First scheduling review of a lengthy page links to its full native preview instead of returning truncated wording' );
wp_update_post( array( 'ID' => $notice, 'post_content' => 'Short final text' ) );
$stale = guard_apply( $first, 'apply-publication-schedule', 'confirm_schedule_change' );
$issue = \ChurchWebsiteConnector\RestTools\review_details( $stale );
guard_assert( 'church_connector_rest_publication_body_review' === $issue['review_issue']['code'] && ! isset( $issue['refreshed_preview'] ) && ! wp_next_scheduled( 'publish_future_post', array( $notice ) ), 'An oversized changed body requires review in the editor and offers no new schedule token' );

$missing = guard_pdf( 'missing-after-review.pdf' );
$block   = guard_block( $missing, '<a href="' . $missing['href'] . '">Notice</a>' );
$notice  = guard_draft( 'post', $block );
$before  = guard_ok( guard_publish_preview( $notice ) );
wp_delete_attachment( $missing['id'], true );
guard_assert( guard_error( guard_publish_preview( $notice ), 'file_reference' ) && guard_error( guard_apply( $before, 'apply-draft-publish', 'confirm_publish' ), 'file_reference' ) && 'draft' === get_post_status( $notice ), 'A deleted positive attachment ID blocks both fresh and outstanding publication approvals' );
guard_assert( guard_error( guard_call( 'preview-publication-schedule', guard_state( $notice ) + array( 'date_local' => $future_local ) ), 'file_reference' ), 'A notice with a deleted local file cannot be scheduled' );

foreach ( array( 'publish', 'future' ) as $status ) {
	$when    = time() + ( 'future' === $status ? DAY_IN_SECONDS : -DAY_IN_SECONDS );
	$post_id = wp_insert_post( wp_slash( array(
		'post_title' => 'Revision file check', 'post_type' => 'post', 'post_status' => $status,
		'post_date' => wp_date( 'Y-m-d H:i:s', $when ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $when ),
		'post_content' => guard_block( $current, $wrong ),
	) ) );
	$revision_id = _wp_put_post_revision( get_post( $post_id ) );
	wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => $valid ) ) );
	$input = guard_state( $post_id ) + array( 'revision_id' => $revision_id );
	$diff  = guard_ok( guard_call( 'compare-post-revision', array_diff_key( $input, array( 'state_hash' => true ) ) ) );
	guard_assert( isset( $diff['post']['file_review_issue'] ) && $old['href'] === $diff['post']['file_blocks'][0]['link_url'], 'The revision comparison identifies its own proposed mismatched link on a ' . $status . ' post' );
	guard_assert( guard_error( guard_call( 'preview-revision-restore', $input ), 'revision_file' ) && $valid === get_post( $post_id )->post_content && $status === get_post_status( $post_id ), 'Restoring the mismatched revision to a ' . $status . ' post cannot issue an approval or change the saved file' );
	$correct_revision = _wp_put_post_revision( get_post( $post_id ) );
	wp_update_post( wp_slash( array( 'ID' => $post_id, 'post_content' => '<p>Different text</p>' ) ) );
	$before_event = wp_next_scheduled( 'publish_future_post', array( $post_id ) );
	$good = guard_ok( guard_call( 'preview-revision-restore', guard_state( $post_id ) + array( 'revision_id' => $correct_revision ) ) );
	guard_assert( $current['id'] === $good['post']['file_blocks'][0]['media_library_pdf']['attachment_id'], 'A valid ' . $status . ' revision previews its actual attachment' );
	guard_ok( guard_apply( $good, 'apply-revision-restore', 'confirm_restore' ) );
	guard_assert( $valid === get_post( $post_id )->post_content && $before_event === wp_next_scheduled( 'publish_future_post', array( $post_id ) ), 'A valid ' . $status . ' restore preserves the publication event' );

}

// Shared patterns are separate editable objects. Their nested files must never be repaired by replacing bytes in this page.
$pattern_ref = static fn( $value ) => get_comment_delimited_block_content( 'core/block', array( 'ref' => $value ), '' );
$nested = wp_insert_post( wp_slash( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Nested notice', 'post_content' => $valid ) ) );
$outer = wp_insert_post( wp_slash( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Weekly notices', 'post_content' => $pattern_ref( $nested ) ) ) );
$shared_page = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Shared pattern test', 'post_content' => $pattern_ref( $outer ) ) ) );
$pattern_state = guard_state( $shared_page );
$preview = guard_ok( guard_publish_preview( $shared_page ) );
$wording = $preview['post']['wording_review'];
guard_assert( 'wordpress' === $wording['mode'] && ! isset( $wording['body_source'] ) && get_preview_post_link( $shared_page ) === $wording['preview_url'], 'A short page containing nested synced content directs the user to its native preview' );
$patterns = array_column( $preview['post']['synced_patterns'], null, 'id' );
guard_assert( array() === $preview['post']['file_blocks'] && $current['id'] === $patterns[ $nested ]['file_blocks'][0]['media_library_pdf']['attachment_id'], 'Nested shared patterns identify the verified PDF and keep its index local to its source pattern' );
wp_update_post( wp_slash( array( 'ID' => $nested, 'post_content' => $valid . '<p>Additional shared notice</p>' ) ) );
$stale = guard_apply( $preview, 'apply-draft-publish', 'confirm_publish' );
$detail = \ChurchWebsiteConnector\RestTools\review_details( $stale );
guard_assert( $pattern_state['state_hash'] !== guard_state( $shared_page )['state_hash'] && guard_error( $stale, 'stale' ) && empty( $detail['refreshed_preview'] ) && $detail['review_issue']['code'] === 'church_connector_rest_pattern_review' && 'draft' === get_post_status( $shared_page ), 'Changing a nested pattern invalidates the approval and requests a native read before another publication preview' );
wp_update_post( wp_slash( array( 'ID' => $nested, 'post_content' => guard_block( $current, '<a href="' . esc_url( $old['href'] ) . '">Wrong notice</a>' ) ) ) );
$mismatch = guard_publish_preview( $shared_page );
$detail = \ChurchWebsiteConnector\RestTools\review_details( $mismatch );
guard_assert( guard_error( $mismatch, 'pattern_file' ) && $nested === $detail['pattern_id'] && empty( $detail['correction_preview'] ), 'Shared-file mismatches identify the pattern and never offer to edit it through the containing page' );
wp_update_post( wp_slash( array( 'ID' => $nested, 'post_content' => $pattern_ref( $outer ) ) ) );
guard_assert( guard_error( guard_publish_preview( $shared_page ), 'pattern_review' ), 'A circular shared reference cannot issue a publication approval' );
wp_update_post( wp_slash( array( 'ID' => $nested, 'post_content' => $valid ) ) );
$overridden = get_comment_delimited_block_content( 'core/block', array( 'ref' => $nested, 'content' => array( 'Notice' => array( 'content' => 'Different instance text' ) ) ), '' );
wp_update_post( wp_slash( array( 'ID' => $outer, 'post_content' => $overridden ) ) );
guard_assert( guard_error( guard_publish_preview( $shared_page ), 'pattern_review' ), 'A pattern instance with unverified overrides needs native review' );
wp_update_post( wp_slash( array( 'ID' => $outer, 'post_content' => str_repeat( $pattern_ref( $nested ), 51 ) ) ) );
guard_assert( guard_error( guard_publish_preview( $shared_page ), 'pattern_review' ), 'Repeated references cannot exceed the pattern traversal budget' );
wp_update_post( wp_slash( array( 'ID' => $outer, 'post_content' => $pattern_ref( $nested ) ) ) );
wp_trash_post( $nested );
guard_assert( guard_error( guard_publish_preview( $shared_page ), 'pattern_review' ), 'A trashed shared pattern requires native review before publication' );
wp_untrash_post( $nested );
wp_update_post( array( 'ID' => $nested, 'post_status' => 'publish' ) );
$cancel_id = guard_scheduled( 'page', time() + 2 * DAY_IN_SECONDS );
wp_update_post( wp_slash( array( 'ID' => $cancel_id, 'post_content' => $pattern_ref( 99999999 ) ) ) );
$cancel = guard_ok( guard_call( 'preview-cancel-schedule', guard_state( $cancel_id ) ) );
guard_assert( ! isset( $cancel['post']['wording_review'] ), 'Stopping an existing schedule does not ask the user to approve wording for publication' );
guard_ok( guard_apply( $cancel, 'apply-publication-schedule', 'confirm_schedule_change' ) );
guard_assert( 'draft' === get_post_status( $cancel_id ) && ! wp_next_scheduled( 'publish_future_post', array( $cancel_id ) ), 'A broken synced reference does not prevent stopping an existing publication schedule' );
$shared_good = guard_ok( guard_publish_preview( $shared_page ) );
guard_ok( guard_apply( $shared_good, 'apply-draft-publish', 'confirm_publish' ) );
guard_assert( 'publish' === get_post_status( $shared_page ) && str_contains( do_blocks( get_post( $shared_page )->post_content ), $current['href'] ), 'Unchanged reviewed nested patterns publish the expected visitor PDF' );

$late_pdf = guard_pdf( 'final-write-guard.pdf' );
$protected_page = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Final media check', 'post_content' => guard_block( $late_pdf, '<a href="' . esc_url( $late_pdf['href'] ) . '">Leaflet</a>' ) ) ) );
$preview = guard_ok( guard_publish_preview( $protected_page ) );
$swap_file = static function ( $pre, $hook ) use ( $late_pdf, $old ) {
	if ( \ChurchWebsiteConnector\RestTools\EXPIRE_HOOK === $hook ) { update_attached_file( $late_pdf['id'], get_attached_file( $old['id'] ) ); }
	return $pre;
};
add_filter( 'pre_clear_scheduled_hook', $swap_file, 10, 2 );
$refused = guard_apply( $preview, 'apply-draft-publish', 'confirm_publish' );
remove_filter( 'pre_clear_scheduled_hook', $swap_file, 10 );
guard_assert( guard_error( $refused, 'post_guard' ) && 'draft' === get_post_status( $protected_page ) && $old['href'] === wp_get_attachment_url( $late_pdf['id'] ), 'An attachment repointed while claiming approval cannot publish its previously reviewed link' );
$protected_page = wp_insert_post( wp_slash( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Final bytes', 'post_content' => $valid ) ) );
$preview = guard_ok( guard_call( 'preview-publication-schedule', guard_state( $protected_page ) + array( 'date_local' => $future_local ) ) );
$changed_pdf = static function ( $id ) use ( $protected_page, $current ) {
	if ( $id === $protected_page ) { file_put_contents( get_attached_file( $current['id'] ), '%PDF-1.4 replaced at the same URL' ); }
};
add_action( 'pre_post_update', $changed_pdf );
$refused = guard_apply( $preview, 'apply-publication-schedule', 'confirm_schedule_change' );
remove_action( 'pre_post_update', $changed_pdf );
guard_assert( guard_error( $refused, 'post_guard' ) && 'draft' === get_post_status( $protected_page ) && ! wp_next_scheduled( 'publish_future_post', array( $protected_page ) ), 'Replacing PDF bytes at the same filename immediately before storage refuses scheduling and leaves no public event' );

$stamp = time() + 3 * DAY_IN_SECONDS;
$event_post = guard_scheduled( 'page', $stamp );
$revision = _wp_put_post_revision( get_post( $event_post ) );
wp_update_post( array( 'ID' => $event_post, 'post_title' => 'Newer event title' ) );
foreach ( array( false, $stamp + HOUR_IN_SECONDS ) as $event ) {
	wp_clear_scheduled_hook( 'publish_future_post', array( $event_post ) );
	if ( $event ) { wp_schedule_single_event( $event, 'publish_future_post', array( $event_post ) ); }
	$refused = guard_call( 'preview-revision-restore', guard_state( $event_post ) + array( 'revision_id' => $revision ) );
	guard_assert( guard_error( $refused, 'revision_schedule' ) && $event === wp_next_scheduled( 'publish_future_post', array( $event_post ) ) && get_post( $event_post )->post_title === 'Newer event title', 'A revision cannot recreate or advance an inconsistent native schedule' );
}
wp_clear_scheduled_hook( 'publish_future_post', array( $event_post ) );
wp_schedule_single_event( $stamp, 'publish_future_post', array( $event_post ) );
$preview = guard_ok( guard_call( 'preview-revision-restore', guard_state( $event_post ) + array( 'revision_id' => $revision ) ) );
$remove_event = static function ( $pre, $hook ) use ( $event_post ) {
	if ( \ChurchWebsiteConnector\RestTools\EXPIRE_HOOK === $hook ) { wp_clear_scheduled_hook( 'publish_future_post', array( $event_post ) ); }
	return $pre;
};
add_filter( 'pre_clear_scheduled_hook', $remove_event, 10, 2 );
$refused = guard_apply( $preview, 'apply-revision-restore', 'confirm_restore' );
remove_filter( 'pre_clear_scheduled_hook', $remove_event, 10 );
guard_assert( guard_error( $refused, 'post_guard' ) && ! wp_next_scheduled( 'publish_future_post', array( $event_post ) ) && get_post( $event_post )->post_title === 'Newer event title', 'Revision restore leaves an independently removed publication event alone during the final save' );

// An editor's draft view may supply a transient local date without saving a publication date.
function guard_date_preview( $id, $date ) {
	$state = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $id ) ) )['post'];
	return guard_ok( guard_call( 'preview-draft-date', array( 'id' => $id, 'state_hash' => $state['state_hash'], 'date_local' => $date ) ) );
}

// Exercise the poster workflow with the empty settings a native draft insert can store.
$poster_attrs = array( 'id' => 1, 'sizeSlug' => 'full', 'linkDestination' => 'media' );
$poster_markup = '<figure class="wp-block-image size-full"><a href="https://connector.example/poster.png"><img src="https://connector.example/poster.png" class="wp-image-1" alt="Poster"></a></figure>';
$poster_block = get_comment_delimited_block_content( 'core/image', $poster_attrs, $poster_markup );
guard_assert( null !== \ChurchWebsiteConnector\PostDetails\saved_poster( $poster_block, $poster_attrs ), 'One linked core Image can be reviewed' );
foreach ( array( '', $poster_markup, $poster_block . $poster_block ) as $invalid_poster ) {
	guard_assert( null === \ChurchWebsiteConnector\PostDetails\saved_poster( $invalid_poster, $poster_attrs ), 'Poster review requires exactly one parsed Image block' );
}
$events = guard_ok( wp_insert_term( 'Poster events', 'category' ) )['term_id'];
$upload = wp_upload_bits( 'events-poster.png', null, file_get_contents( ABSPATH . 'wp-includes/images/w-logo-blue-white-bg.png' ) );
$poster = guard_ok(
	wp_insert_attachment(
		array(
			'post_title'     => 'Events poster',
			'post_mime_type' => 'image/png',
		),
		$upload['file'],
		0,
		true
	)
);
add_filter( 'get_default_comment_status', '__return_empty_string' );
try {
	$poster_post = guard_ok(
		wp_insert_post(
			array(
				'post_title'    => 'Service with a poster',
				'post_name'     => 'service-with-a-poster',
				'post_status'   => 'draft',
				'post_content'  => '<!-- wp:paragraph --><p>Service details</p><!-- /wp:paragraph -->',
				'post_category' => array( $events ),
			),
			true
		)
	);
} finally {
	remove_filter( 'get_default_comment_status', '__return_empty_string' );
}
$image = guard_ok( guard_call( 'preview-item-update', guard_state( $poster_post, true ) + array( 'changes' => array( 'featured_media' => $poster ) ) ) );
guard_ok( guard_apply( $image ) );
$before = RestTools\metadata_columns( RestTools\stored_post( $poster_post ) );
guard_assert( '' === $before['comment_status'] && '' === $before['ping_status'] && '0000-00-00 00:00:00' === $before['post_date_gmt'], 'The featured poster draft is undated and has both discussion choices empty' );
$when         = wp_date( 'Y-m-d', time() - 2 * DAY_IN_SECONDS ) . 'T12:00:00';
$substitution = static function ( $data, $args ) use ( $poster_post ) {
	if ( (int) ( $args['ID'] ?? 0 ) === $poster_post ) {
		$data['ping_status'] = 'open';
	}
	return $data;
};

$date = guard_date_preview( $poster_post, $when );
add_filter( 'wp_insert_post_data', $substitution, 10, 2 );
try {
	$refused = guard_apply( $date, 'apply-post-edit', 'approved' );
} finally {
	remove_filter( 'wp_insert_post_data', $substitution );
}
$after = RestTools\metadata_columns( RestTools\stored_post( $poster_post ) );
guard_assert( guard_error( $refused, 'post_guard' ) && $after === $before, 'A later ping-status substitution still prevents the date save and leaves the reviewed row intact' );

$date = guard_date_preview( $poster_post, $when );
guard_ok( guard_apply( $date, 'apply-post-edit', 'approved' ) );
$expected                  = $before;
$expected['post_date']     = str_replace( 'T', ' ', $when );
$expected['post_date_gmt'] = get_gmt_from_date( $expected['post_date'] );
$after                     = RestTools\metadata_columns( RestTools\stored_post( $poster_post ) );
guard_assert( $after === $expected, 'A reviewed date changes only the dates and keeps the draft, wording and both empty settings' );
guard_assert( array( $events ) === wp_get_post_categories( $poster_post ) && get_post_thumbnail_id( $poster_post ) === $poster, 'A dated draft keeps its poster and category' );
guard_assert( is_wp_error( guard_apply( $date, 'apply-post-edit', 'approved' ) ), 'The successful date approval on the poster draft cannot be reused' );

$state   = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $poster_post ) ) )['post'];
$publish = array(
	'id'         => $poster_post,
	'state_hash' => $state['state_hash'],
);
$review  = guard_ok( guard_call( 'preview-draft-publish', $publish ) );
add_filter( 'wp_insert_post_data', $substitution, 10, 2 );
try {
	$refused = guard_apply( $review, 'apply-draft-publish', 'confirm_publish' );
} finally {
	remove_filter( 'wp_insert_post_data', $substitution );
}
guard_assert( guard_error( $refused, 'post_guard' ) && 'draft' === get_post_status( $poster_post ), 'A later ping-status substitution also stops first publication of the reviewed draft' );
$review = guard_ok( guard_call( 'preview-draft-publish', $publish ) );
guard_ok( guard_apply( $review, 'apply-draft-publish', 'confirm_publish' ) );
$expected['post_status'] = 'publish';
$after                   = RestTools\metadata_columns( RestTools\stored_post( $poster_post ) );
guard_assert( $after === $expected, 'Separate publication approval keeps the date, wording and both empty discussion settings' );
guard_assert( array( $events ) === wp_get_post_categories( $poster_post ) && get_post_thumbnail_id( $poster_post ) === $poster, 'First publication keeps the reviewed poster and category' );

$draft = wp_insert_post( array( 'post_title' => 'Draft date review', 'post_status' => 'draft' ) );
global $wpdb;
$wpdb->update( $wpdb->posts, array( 'post_date' => '2026-01-02 09:00:00' ), array( 'ID' => $draft ) );
clean_post_cache( $draft );
$saved = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $draft ) ) )['post'];
$view  = new WP_Query( array( 'p' => $draft ) );
guard_assert( $view->is_preview() && $view->post->post_date !== '2026-01-02 09:00:00' && null === $saved['date_local'], 'The signed-in draft preview assigns a temporary date while the saved draft is undated' );
wp_cache_set( $draft, clone $view->post, 'posts' );
$read = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $draft ) ) )['post'];
guard_assert( $read === $saved, 'A cached signed-in preview object gives the same workflow review as the saved draft' );
// Repopulate the preview object even after the native edit-context read, before either hash is calculated.
$recache = static function ( $response, $handler, $request ) use ( $draft, $view ) {
	if ( 'GET' === $request->get_method() && '/wp/v2/posts/' . $draft === $request->get_route() ) {
		wp_cache_set( $draft, clone $view->post, 'posts' );
	}
	return $response;
};
add_filter( 'rest_request_after_callbacks', $recache, 10, 3 );
try {
	$preview = guard_ok( guard_call( 'preview-draft-date', array( 'id' => $draft, 'state_hash' => $saved['state_hash'], 'date_local' => '2026-02-01T11:30:00' ) ) );
	$dated   = guard_ok( guard_apply( $preview, 'apply-post-edit', 'approved' ) );
} finally {
	remove_filter( 'rest_request_after_callbacks', $recache, 10 );
}
guard_assert( 'draft' === $dated['post']['status'] && '2026-02-01T11:30:00Z' === $dated['post']['date_gmt'] && is_wp_error( guard_apply( $preview, 'apply-post-edit', 'approved' ) ), 'One approval sets the exact draft date despite the cached preview and remains single use' );
$wpdb->update( $wpdb->posts, array( 'post_date_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $draft ) );
clean_post_cache( $draft );
$preview = guard_date_preview( $draft, '2026-06-05' );
$wpdb->update( $wpdb->posts, array( 'post_date' => '2026-05-04 12:00:00' ), array( 'ID' => $draft ) );
$result = guard_apply( $preview, 'apply-post-edit', 'approved' );
guard_assert( guard_error( $result, 'stale' ) && '2026-05-04 12:00:00' === get_post( $draft )->post_date && '0000-00-00 00:00:00' === get_post( $draft )->post_date_gmt, 'A genuine local-only edit with zero GMT and unchanged modified time still invalidates the approval' );

// A native editor can save independently after pre_post_update, even within a callback on this request.
$other_category = wp_insert_term( 'Late date review category', 'category' )['term_id'];
foreach ( array( 'wording', 'category' ) as $change ) {
	$old_date = get_post( $draft )->post_date;
	$preview  = guard_date_preview( $draft, '2026-06-05' );
	$edited   = false;
	$race     = static function ( $sql ) use ( $draft, $change, $other_category, $wpdb, &$edited, &$race ) {
		if ( ! $edited && str_starts_with( $sql, "UPDATE `{$wpdb->posts}` SET" ) && str_contains( $sql, '2026-06-05' ) ) {
			$edited = true;
			remove_filter( 'query', $race, 100 );
			if ( 'wording' === $change ) {
				wp_update_post( array( 'ID' => $draft, 'post_content' => 'Independent editor wording', 'edit_date' => true ) );
			} else {
				wp_set_post_categories( $draft, array( $other_category ) );
			}
		}
		return $sql;
	};
	add_filter( 'query', $race, 100 );
	try {
		$result = guard_apply( $preview, 'apply-post-edit', 'approved' );
	} finally {
		remove_filter( 'query', $race, 100 );
	}
	clean_post_cache( $draft );
	$row = get_post( $draft );
	guard_assert( $edited && guard_error( $result, 'post_guard' ) && $old_date === $row->post_date && '0000-00-00 00:00:00' === $row->post_date_gmt, "A last-moment $change edit stops the conditional date write" );
	guard_assert( 'wording' === $change ? 'Independent editor wording' === $row->post_content : array( $other_category ) === wp_get_post_categories( $draft ), "A last-moment $change edit survives the refused date change" );
}
$before  = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $draft ) ) )['post'];
$preview = guard_date_preview( $draft, '2026-06-05' );
$new_category = wp_insert_term( 'Actual reassignment', 'category' )['term_id'];
wp_set_post_categories( $draft, array( $new_category ) );
wp_cache_set( $draft, $before['categories'], 'category_relationships' );
$cached = guard_ok( guard_call( 'get-post-workflow', array( 'id' => $draft ) ) )['post'];
guard_assert( $cached['state_hash'] === $before['state_hash'], 'A stale relationship cache can reproduce the earlier native REST hash after a real category change' );
$refused = guard_apply( $preview, 'apply-post-edit', 'approved' );
clean_object_term_cache( $draft, 'post' );
guard_assert( guard_error( $refused, 'post_guard' ) && '0000-00-00 00:00:00' === get_post( $draft )->post_date_gmt && array( $new_category ) === wp_get_post_categories( $draft ), 'An apparently unchanged REST review cannot approve a date over different saved term relationships' );
function guard_public_item( string $kind = 'post', array $fields = array() ): int {
	$gmt = $fields['post_date_gmt'] ?? gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	return guard_ok( wp_insert_post( $fields + array(
		'post_type'     => $kind,
		'post_status'   => 'publish',
		'post_title'    => 'Public withdrawal fixture',
		'post_content'  => '<p>Public withdrawal content.</p>',
		'post_excerpt'  => 'Public withdrawal excerpt.',
		'post_date'     => get_date_from_gmt( $gmt ),
		'post_date_gmt' => $gmt,
	), true ) );
}

function guard_unpublish_preview( int $withdrawal_id ) {
	return guard_call( 'preview-unpublish', guard_state( $withdrawal_id ) );
}

function guard_unpublish_apply( $preview ) {
	return guard_apply( $preview, 'apply-unpublish', 'confirm_unpublish' );
}

global $wp_rewrite;
$permalinks = get_option( 'permalink_structure' );
$wp_rewrite->set_permalink_structure( '/%postname%/' );
$wp_rewrite->flush_rules( false );
$upload = wp_upload_bits( 'withdrawal-fixture.pdf', null, "%PDF-1.4\n%%EOF\n" );
guard_assert( empty( $upload['error'] ), 'Create a PDF for the withdrawal fixture' );
$attachment = guard_ok( wp_insert_attachment( array( 'post_title' => 'Withdrawal PDF', 'post_mime_type' => 'application/pdf' ), $upload['file'], 0, true ) );
update_attached_file( $attachment, $upload['file'] );
$file_markup = '<!-- wp:file {"id":' . $attachment . '} --><div class="wp-block-file"><a href="' . esc_url( $upload['url'] ) . '">Original advert</a></div><!-- /wp:file -->';
$privacy_option = get_option( 'wp_page_for_privacy_policy' );
foreach ( array( 'post', 'page' ) as $kind ) {
	$parent_id = 'page' === $kind ? guard_public_item( 'page' ) : 0;
	$withdrawal_id = guard_public_item( $kind, array( 'post_content' => $file_markup, 'post_parent' => $parent_id ) );
	add_post_meta( $withdrawal_id, '_thumbnail_id', $attachment );
	if ( 'post' === $kind ) {
		stick_post( $withdrawal_id );
		wp_set_post_tags( $withdrawal_id, array( 'Withdrawal fixture tag' ) );
	} else {
		update_option( 'wp_page_for_privacy_policy', $withdrawal_id );
	}
	$before = RestTools\metadata_columns( get_post( $withdrawal_id ) );
	unset( $before['post_status'] );
	$revision = guard_ok( _wp_put_post_revision( get_post( $withdrawal_id ) ) );
	$terms    = wp_get_object_terms( $withdrawal_id, get_object_taxonomies( $kind ), array( 'fields' => 'ids' ) );
	$url      = get_permalink( $withdrawal_id );
	$route    = RestTools\route( $kind, $withdrawal_id );
	$preview  = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
	guard_assert( 'publish' === $preview['post']['status'] && 'draft' === $preview['post']['change']['after_status'] && $url === $preview['post']['public_url'] && $withdrawal_id === $preview['post']['id'], "Preview names the exact public $kind, URL and transition" );
	guard_assert( ( 'page' === $kind ) === $preview['post']['configured_privacy_page'] && ( 'post' === $kind ) === $preview['post']['sticky_post'], 'Preview identifies the configured policy and sticky-post dependencies' );
	wp_set_current_user( 0 );
	guard_assert( 200 === rest_do_request( $route )->get_status(), "Anonymous REST still exposes the $kind after preview" );
	guard_assert( $withdrawal_id === url_to_postid( $url ), "The former $kind permalink still resolves after preview ($url)" );
	$sitemap = new WP_Sitemaps_Posts();
	guard_assert( in_array( $url, array_column( $sitemap->get_url_list( 1, $kind ), 'loc' ), true ), "The published $kind appears in the native sitemap" );
	wp_set_current_user( 1 );
	$result = guard_ok( guard_unpublish_apply( $preview ) );
	guard_assert( $result['saved'] && $result['verified'] && $withdrawal_id === $result['post']['id'] && 'draft' === $result['post']['status'] && $url === $result['former_public_url'] && get_edit_post_link( $withdrawal_id, 'raw' ) === $result['edit_url'], "Saved $kind reports the verified draft, former URL and editor link" );
	$after = RestTools\metadata_columns( get_post( $withdrawal_id ) );
	unset( $after['post_status'] );
	guard_assert( $before === $after && isset( wp_get_post_revisions( $withdrawal_id )[ $revision ] ) && $attachment === (int) get_post_thumbnail_id( $withdrawal_id ) && $terms === wp_get_object_terms( $withdrawal_id, get_object_taxonomies( $kind ), array( 'fields' => 'ids' ) ), 'Native save retains content, date, slug, revisions, taxonomy and featured media' );
	guard_assert( false === wp_next_scheduled( 'publish_future_post', array( $withdrawal_id ) ) && ( 'page' === $kind || is_sticky( $withdrawal_id ) ), 'No publication event remains and the sticky setting is retained' );
	wp_set_current_user( 0 );
	$query = new WP_REST_Request( 'GET', dirname( $route ) );
	$query->set_param( 'include', array( $withdrawal_id ) );
	guard_assert( rest_do_request( $route )->get_status() >= 400 && 0 === url_to_postid( $url ) && array() === rest_do_request( $query )->get_data(), "The former $kind URL and public REST listings no longer expose the item" );
	guard_assert( ! in_array( $url, array_column( $sitemap->get_url_list( 1, $kind ), 'loc' ), true ), "The native sitemap no longer lists the withdrawn $kind" );
	wp_set_current_user( 1 );
	guard_assert( $upload['url'] === wp_get_attachment_url( $attachment ) && is_file( $upload['file'] ), 'The linked PDF URL and stored file are preserved' );
	guard_assert( is_wp_error( guard_unpublish_apply( $preview ) ) && guard_error( guard_unpublish_preview( $withdrawal_id ), 'publication_status' ), 'Replay and preview of an already-draft item are refused' );
}
update_option( 'wp_page_for_privacy_policy', $privacy_option );

// A reviewed republication restores the same address. References stored elsewhere
// and downloads are independent of the post's publication status.
foreach ( array( 'post', 'page' ) as $kind ) {
	$id = guard_public_item( $kind );
	$url = get_permalink( $id );
	$menu = wp_create_nav_menu( 'Withdrawal links ' . $kind );
	$link = guard_ok( wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'custom', 'menu-item-title' => 'Retained link', 'menu-item-url' => $url, 'menu-item-status' => 'publish' ) ) );
	$withdraw = guard_ok( guard_unpublish_apply( guard_ok( guard_unpublish_preview( $id ) ) ) );
	guard_assert( $withdraw['verified'] && $url === get_post_meta( $link, '_menu_item_url', true ), "Withdrawing a $kind preserves an explicit menu link for separate review" );
	$republish = guard_ok( guard_apply( guard_publish_preview( $id ), 'apply-draft-publish', 'confirm_publish' ) );
	wp_set_current_user( 0 );
	guard_assert( $republish['verified'] && $id === url_to_postid( $url ) && 200 === rest_do_request( RestTools\route( $kind, $id ) )->get_status(), "Separate publication approval restores the same $kind and public URL" );
	wp_set_current_user( 1 );
}
$wp_rewrite->set_permalink_structure( $permalinks );
$wp_rewrite->flush_rules( false );

$withdrawal_id = guard_public_item();
$target = guard_state( $withdrawal_id );
guard_assert( is_wp_error( guard_call( 'preview-unpublish', array( 'site_url' => 'https://other.example' ) + $target ) ), 'The preview rejects another site address' );
guard_assert( is_wp_error( guard_call( 'preview-unpublish', array( 'kind' => 'page' ) + $target ) ), 'The preview rejects the wrong kind for an existing ID' );
guard_assert( is_wp_error( guard_call( 'preview-unpublish', array( 'id' => $attachment ) + $target ) ), 'Media cannot be targeted as an ordinary post' );
guard_assert( is_wp_error( guard_call( 'preview-unpublish', $target + array( 'status' => 'private' ) ) ), 'The unpublish schema rejects arbitrary status arguments' );
guard_assert( is_wp_error( guard_call( 'preview-item-update', guard_state( $withdrawal_id, true ) + array( 'changes' => array( 'status' => 'draft' ) ) ) ), 'Metadata updates still reject status changes' );
foreach ( array( 'pending', 'private', 'trash', 'future' ) as $status ) {
	$target_id = guard_public_item( 'post', array( 'post_status' => $status, 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) );
	$state = guard_call( 'get-publication-workflow', array( 'kind' => 'post', 'id' => $target_id ) );
	$args  = array( 'kind' => 'post', 'id' => $target_id, 'state_hash' => is_array( $state ) ? $state['post']['state_hash'] : str_repeat( 'a', 64 ) );
	guard_assert( is_wp_error( guard_call( 'preview-unpublish', $args ) ) && $status === get_post_status( $target_id ), "Refuse unpublish from $status" );
}

$draft_target = guard_state( guard_public_item( 'page', array( 'post_status' => 'draft' ) ) );
foreach ( array( 'metadata', 'publication', 'schedule' ) as $operation ) {
	$other = match ( $operation ) {
		'metadata'    => guard_title( $withdrawal_id, 'Rename fixture' ),
		'publication' => guard_call( 'preview-page-publication', $draft_target + array( 'date_local' => wp_date( 'Y-m-d\TH:i:s', time() - HOUR_IN_SECONDS ) ) ),
		'schedule'    => guard_call( 'preview-publication-schedule', $draft_target + array( 'date_local' => wp_date( 'Y-m-d\TH:i:s', time() + HOUR_IN_SECONDS ) ) ),
	};
	guard_assert( guard_error( guard_unpublish_apply( $other ), 'token' ), "Reject the active $operation token on the unpublish apply tool" );
}
$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
guard_assert( is_wp_error( guard_call( 'apply-unpublish', array( 'preview_token' => $preview['preview_token'], 'confirm_unpublish' => false ) ) ), 'False confirmation cannot withdraw a public item' );
guard_assert( is_wp_error( guard_call( 'apply-unpublish', array( 'site_url' => 'https://other.example', 'preview_token' => $preview['preview_token'], 'confirm_unpublish' => true ) ) ), 'A valid token cannot be applied to the wrong site' );
guard_assert( guard_error( guard_apply( $preview, 'apply-draft-publish', 'confirm_publish' ), 'token' ), 'An unpublish token cannot approve first publication' );
$owner = wp_insert_user( array( 'user_login' => 'withdrawal-editor', 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
wp_set_current_user( $owner );
guard_assert( is_wp_error( guard_unpublish_apply( $preview ) ), 'A second editor cannot use the original account’s token' );
$own_preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
wp_get_current_user()->add_cap( 'publish_posts', false );
guard_assert( is_wp_error( guard_unpublish_apply( $own_preview ) ) && is_wp_error( guard_unpublish_preview( $withdrawal_id ) ) && 'publish' === get_post_status( $withdrawal_id ), 'An editor who loses the publish capability can neither approve nor stage withdrawal' );
wp_set_current_user( 1 );
$stage = RestTools\stage_name( 1 );
$saved = get_option( $stage );
$saved['expires'] = time() - 1;
update_option( $stage, $saved );
guard_assert( is_wp_error( guard_unpublish_apply( $preview ) ) && 'publish' === get_post_status( $withdrawal_id ), 'An expired approval leaves the post public' );

foreach ( array( 'post_content' => 'Changed wording', 'post_status' => 'pending' ) as $field => $value ) {
	$withdrawal_id = guard_public_item();
	$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
	wp_update_post( array( 'ID' => $withdrawal_id, $field => $value ), true );
	guard_assert( is_wp_error( guard_unpublish_apply( $preview ) ) && $value === get_post( $withdrawal_id )->$field && 'draft' !== get_post_status( $withdrawal_id ), "A later $field change invalidates the review and survives the refusal" );
}

$withdrawal_id = guard_public_item();
$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
$new_address = static fn() => 'https://connector.example/moved';
$move_during_claim = static function ( $result, $hook ) use ( $new_address ) {
	if ( RestTools\EXPIRE_HOOK === $hook ) {
		add_filter( 'option_siteurl', $new_address );
	}
	return $result;
};
add_filter( 'pre_clear_scheduled_hook', $move_during_claim, 10, 2 );
$result = guard_unpublish_apply( $preview );
remove_filter( 'pre_clear_scheduled_hook', $move_during_claim, 10 );
remove_filter( 'option_siteurl', $new_address );
guard_assert( is_wp_error( $result ) && 'publish' === get_post_status( $withdrawal_id ), 'An installation-address change during token claim prevents withdrawal' );

$parent = guard_public_item( 'page' );
$old_front = get_option( 'show_on_front' );
update_option( 'show_on_front', 'page' );
foreach ( array( 'page_on_front', 'page_for_posts' ) as $option ) {
	$old = get_option( $option );
	update_option( $option, $parent );
	guard_assert( guard_error( guard_unpublish_preview( $parent ), 'unpublish_site_page' ), "Protected site role $option is refused" );
	update_option( $option, $old );
}
update_option( 'show_on_front', $old_front );
$review = guard_ok( guard_unpublish_preview( $parent ) );
$intermediate = guard_public_item( 'page', array( 'post_status' => 'draft', 'post_parent' => $parent ) );
$child = guard_public_item( 'page', array( 'post_parent' => $intermediate ) );
guard_assert( guard_error( guard_unpublish_preview( $parent ), 'unpublish_descendant' ) && guard_error( guard_unpublish_apply( $review ), 'unpublish_descendant' ) && 'publish' === get_post_status( $child ) && 'publish' === get_post_status( $parent ), 'A published grandchild through a draft page blocks preview and an earlier approval' );
$privacy = guard_public_item( 'page' );
$review = guard_ok( guard_unpublish_preview( $privacy ) );
update_option( 'wp_page_for_privacy_policy', $privacy );
guard_assert( guard_error( guard_unpublish_apply( $review ), 'stale' ) && 'publish' === get_post_status( $privacy ), 'A new Privacy Policy assignment requires fresh approval' );
update_option( 'wp_page_for_privacy_policy', $privacy_option );

$parent = guard_public_item( 'page' );
$review = guard_ok( guard_unpublish_preview( $parent ) );
$intermediate = guard_public_item( 'page', array( 'post_parent' => $parent, 'post_status' => 'draft' ) );
$due = time() + DAY_IN_SECONDS;
$scheduled = guard_public_item( 'page', array( 'post_parent' => $intermediate, 'post_status' => 'future', 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $due ) ) );
guard_assert( guard_error( guard_unpublish_preview( $parent ), 'unpublish_descendant' ) && guard_error( guard_unpublish_apply( $review ), 'unpublish_descendant' ) && 'publish' === get_post_status( $parent ) && $due === wp_next_scheduled( 'publish_future_post', array( $scheduled ) ), 'A scheduled grandchild blocks withdrawal and keeps its publication event' );

$root = guard_public_item( 'page' );
$branches = array(
	guard_public_item( 'page', array( 'post_status' => 'draft', 'post_parent' => $root ) ),
	guard_public_item( 'page', array( 'post_status' => 'draft', 'post_parent' => $root ) ),
);
foreach ( $branches as $index => $branch ) {
	$review = guard_ok( guard_unpublish_preview( $root ) );
	$leaf   = guard_public_item( 'page', array( 'post_parent' => $branch ) );
	guard_assert( guard_error( guard_unpublish_apply( $review ), 'unpublish_descendant' ) && 'publish' === get_post_status( $root ), 'Fresh hierarchy query finds the new public grandchild in sibling branch ' . ( $index + 1 ) );
	guard_ok( wp_update_post( array( 'ID' => $leaf, 'post_status' => 'draft' ), true ) );
}
$review = guard_ok( guard_unpublish_preview( $root ) );
$result = guard_ok( guard_unpublish_apply( $review ) );
guard_assert( $result['verified'] && 'draft' === get_post_status( $root ), 'The same branching hierarchy permits withdrawal once all grandchildren are drafts' );

$mapped_page_id = guard_public_item( 'page' );
$review = guard_ok( guard_unpublish_preview( $mapped_page_id ) );
$page_type = get_post_type_object( 'page' );
$publish_capability = $page_type->cap->publish_posts;
$change_capability = static function ( $data, $request ) use ( $mapped_page_id, $page_type ) {
	if ( ( $request['ID'] ?? 0 ) === $mapped_page_id ) {
		$page_type->cap->publish_posts = 'fixture_publish_reviewed_pages';
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $change_capability, 10, 2 );
try {
	$result = guard_unpublish_apply( $review );
	guard_assert( 'fixture_publish_reviewed_pages' === $page_type->cap->publish_posts && guard_error( $result, 'post_guard' ) && 'publish' === get_post_status( $mapped_page_id ), 'The final write checks the newly registered page publish capability' );
} finally {
	remove_filter( 'wp_insert_post_data', $change_capability, 10 );
	$page_type->cap->publish_posts = $publish_capability;
}

$published = guard_public_item();
$review = guard_ok( guard_unpublish_preview( $published ) );
foreach ( array( 'https://other.example/article/', get_permalink( $privacy ) ) as $other_url ) {
	$custom_link = static fn( $url, $item ) => $item->ID === $published ? $other_url : $url;
	add_filter( 'post_link', $custom_link, 10, 2 );
	try {
		guard_assert( guard_error( guard_unpublish_preview( $published ), 'unpublish_permalink' ) && guard_error( guard_unpublish_apply( $review ), 'unpublish_permalink' ) && 'publish' === get_post_status( $published ), 'The former public URL must identify this item on the bound site' );
	} finally {
		remove_filter( 'post_link', $custom_link, 10 );
	}
}

$published = guard_public_item();
$wpdb->update( $wpdb->posts, array( 'comment_status' => '', 'ping_status' => '' ), array( 'ID' => $published ) );
clean_post_cache( $published );
$result = guard_unpublish_apply( guard_ok( guard_unpublish_preview( $published ) ) );
$row = get_post( $published );
guard_assert( ! is_wp_error( $result ) && $result['verified'] && 'draft' === $row->post_status && '' === $row->comment_status && '' === $row->ping_status, 'A previously published item retains its empty discussion settings on return to draft' );

$published = guard_public_item();
wp_update_post( array( 'ID' => $published, 'post_content' => 'Earlier wording, saved in revisions.' ) );
$history = array_keys( wp_get_post_revisions( $published ) );
// An import can leave the current published wording ahead of the last native revision.
$wpdb->update( $wpdb->posts, array( 'post_content' => 'Imported current wording.' ), array( 'ID' => $published ) );
clean_post_cache( $published );
$retain_one = static fn( $limit, $item ) => $published === $item->ID ? 1 : $limit;
$cleanup_original = \ChurchWebsiteConnector\settings();
 \ChurchWebsiteConnector\configure( array( 'revision_retention' => false ) + $cleanup_original );
 add_filter( 'wp_revisions_to_keep', $retain_one, 10, 2 );
try {
	$result = guard_ok( guard_unpublish_apply( guard_ok( guard_unpublish_preview( $published ) ) ) );
	guard_assert( $history && $result['verified'] && ! array_diff( $history, array_keys( wp_get_post_revisions( $published ) ) ) && 'Imported current wording.' === get_post_field( 'post_content', $published ), 'A status-only withdrawal keeps earlier revisions even when core creates a revision under a retention limit' );
	wp_update_post( array( 'ID' => $published, 'post_content' => 'Later independent edit.' ) );
	guard_assert( 1 === count( wp_get_post_revisions( $published ) ), 'The normal revision limit applies again on the next content edit' );
} finally {
	remove_filter( 'wp_revisions_to_keep', $retain_one, 10 );
 \ChurchWebsiteConnector\configure( $cleanup_original );
}

$published = guard_public_item();
stick_post( $published );
$review = guard_ok( guard_unpublish_preview( $published ) );
$unstick = static function ( $item ) use ( $published ) {
	if ( $item->ID === $published ) {
		unstick_post( $published );
	}
};
add_action( 'rest_after_insert_post', $unstick );
try {
	$result = guard_ok( guard_unpublish_apply( $review ) );
} finally {
	remove_action( 'rest_after_insert_post', $unstick );
}
guard_assert( $result['saved'] && ! $result['verified'] && 'draft' === get_post_status( $published ) && ! is_sticky( $published ) && is_wp_error( guard_unpublish_apply( $review ) ), 'A sticky setting changed by a save hook requires inspection and consumes the approval' );

$withdrawal_id = guard_public_item();
$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
$override = static function ( $data, $request ) use ( $withdrawal_id ) {
	if ( ( $request['ID'] ?? null ) === $withdrawal_id ) {
		$data['post_status'] = 'private';
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $override, 10, 2 );
$result = guard_unpublish_apply( $preview );
remove_filter( 'wp_insert_post_data', $override, 10 );
guard_assert( guard_error( $result, 'post_guard' ) && 'publish' === get_post_status( $withdrawal_id ), 'A native filter cannot substitute a different status' );

$parent = guard_public_item( 'page' );
$preview = guard_ok( guard_unpublish_preview( $parent ) );
$add_child = static function ( $data, $request ) use ( $parent ) {
	if ( ( $request['ID'] ?? null ) === $parent ) {
		guard_public_item( 'page', array( 'post_parent' => $parent ) );
	}
	return $data;
};
add_filter( 'wp_insert_post_data', $add_child, 10, 2 );
$result = guard_unpublish_apply( $preview );
remove_filter( 'wp_insert_post_data', $add_child, 10 );
guard_assert( guard_error( $result, 'post_guard' ) && 'publish' === get_post_status( $parent ), 'A descendant published during the native save is detected at the write boundary' );

$markup = '<!-- /wp:file --><p>Keep the malformed original.</p>';
$withdrawal_id = guard_public_item( 'post', array( 'post_content' => $markup ) );
$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
guard_assert( ! empty( $preview['post']['file_review_issue'] ), 'A malformed File block is disclosed and can still be reviewed for withdrawal' );
$result = guard_ok( guard_unpublish_apply( $preview ) );
guard_assert( $result['verified'] && 'draft' === get_post_status( $withdrawal_id ) && $markup === get_post_field( 'post_content', $withdrawal_id ), 'Withdrawal preserves malformed markup verbatim' );
$state = guard_state( $withdrawal_id );
guard_assert( is_wp_error( guard_call( 'preview-draft-publish', array( 'id' => $withdrawal_id, 'state_hash' => $state['state_hash'] ) ) ) && is_wp_error( guard_call( 'preview-publication-schedule', $state + array( 'date_local' => $future_local ) ) ) && 'draft' === get_post_status( $withdrawal_id ) && ! wp_next_scheduled( 'publish_future_post', array( $withdrawal_id ) ), 'Malformed file markup still blocks publication and scheduling of the withdrawn draft' );

$renders = 0;
add_shortcode( 'withdrawal_probe', static function () use ( &$renders ) {
	++$renders;
	return 'Rendered output';
} );
$withdrawal_id = guard_public_item( 'post', array( 'post_content' => '[withdrawal_probe]', 'post_excerpt' => '[withdrawal_probe]' ) );
$result = guard_ok( guard_unpublish_apply( guard_ok( guard_unpublish_preview( $withdrawal_id ) ) ) );
remove_shortcode( 'withdrawal_probe' );
guard_assert( $result['verified'] && 0 === $renders, 'Reading, previewing, applying and verifying a withdrawal never executes the stored shortcode' );

$withdrawal_id = guard_public_item();
$preview = guard_ok( guard_unpublish_preview( $withdrawal_id ) );
$deny_read = static function ( $result, $server, $request ) use ( $withdrawal_id ) {
	return 'GET' === $request->get_method() && RestTools\route( 'post', $withdrawal_id ) === $request->get_route()
		? new WP_Error( 'fixture_read_failed', 'Read-back interrupted.', array( 'status' => 503 ) ) : $result;
};
$interrupt = static function ( $post ) use ( $withdrawal_id, $deny_read ) {
	if ( $withdrawal_id === $post->ID ) {
		add_filter( 'rest_pre_dispatch', $deny_read, 10, 3 );
	}
};
add_action( 'rest_after_insert_post', $interrupt );
$result = guard_ok( guard_unpublish_apply( $preview ) );
remove_action( 'rest_after_insert_post', $interrupt );
remove_filter( 'rest_pre_dispatch', $deny_read, 10 );
guard_assert( $result['saved'] && ! $result['verified'] && 'draft' === get_post_status( $withdrawal_id ) && is_wp_error( guard_unpublish_apply( $preview ) ), 'A saved draft with interrupted read-back requires inspection and cannot replay' );
$activity = ChurchWebsiteConnector\Maintenance\recent_changes();
guard_assert( in_array( 'unpublish', wp_list_pluck( $activity, 'operation' ), true ) && in_array( 'saved_needs_review', wp_list_pluck( $activity, 'result' ), true ), 'Activity includes withdrawal and partial verification' );

update_option( 'timezone_string', $original_zone );
file_put_contents( '/reports/publication-guards.json', wp_json_encode( array( 'checks' => count( $checks ), 'cases' => $checks, 'wordpress' => $GLOBALS['wp_version'], 'php' => PHP_VERSION ) ) );
