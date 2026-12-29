<?php
/**
 * Independent draft workflow for legacy dynamic image and title grids.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\CardMigration;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\LegacyBlocks;
use ChurchWebsiteConnector\MigrationEditor;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/dependency-versions.php';

/** Keep the latest review per administrator and blog. */
function key_name(): string {
	return 'churchweb_cards_' . get_current_user_id();
}

/** Return only review information to the current administrator. */
function status(): array {
	$job = get_transient( key_name() );
	if ( ! is_array( $job ) || $job['expires'] <= time() || Connector\current_identity() !== $job['site'] ) {
		return array(
			'status'  => 'inactive',
			'message' => 'No active review. Reassess expired work.',
		);
	}
	if ( 'exception accepted' === $job['status'] && ! decision_recorded( $job ) ) {
		$job['status']  = 'blocked';
		$job['message'] = 'Decision record unavailable. Resume and reassess before continuing.';
	}
	if ( isset( $job['body'], $job['original'] ) ) {
		$hold = RestTools\option_bytes( difference_key( $job ) );
		if ( false === $hold ) {
			$job['status']  = 'blocked';
			$job['message'] = 'Cannot check previous differences. Retry after storage recovers.';
		} elseif ( null !== $hold ) {
			$rows = $job['diagnostics'] ?? array();
			if ( ! in_array( 'differences', array_column( $rows, 'category' ), true ) ) {
				$rows               = array_slice( $rows, 0, 11 );
				$rows[]             = array(
					'side'      => 'both',
					'directive' => 'none',
					'category'  => 'differences',
				);
				$job['diagnostics'] = $rows;
			}
			if ( in_array( $job['status'], array( 'review required', 'awaiting approval', 'exception proposed', 'exception accepted' ), true ) ) {
				$job['status'] = 'blocked';
			}
			$job['message'] = 'Unresolved differences. Repeat the full comparison before transfer. ' . ( 'blocked' === $job['status'] ? '' : $job['message'] );
		}
	}
	return array_intersect_key( $job, array_flip( array( 'status', 'message', 'page', 'draft', 'section', 'sections', 'context_ids', 'expires', 'comparison', 'code', 'diagnostics', 'checks' ) ) );
}

/** Display plain text only on the ChurchWeb settings page. */
function notice(): void {
	operator_notice();
	$row = status();
	if ( 'inactive' !== $row['status'] ) {
		echo '<p><strong>Block migration</strong> ' . esc_html( sprintf( 'Page %d, draft %d, section %s — %s. %s', $row['page'], $row['draft'], $row['section'], $row['status'], $row['message'] ) ) . '</p>';
	}
}

/**
 * Require an administrator and the existing bound editorial connection.
 *
 * @param array $input Tool arguments.
 */
function allowed( array $input ): bool {
	return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' ) && Connector\is_bound()
		&& Connector\bound_site() === ( $input['site_url'] ?? null ) && true === PostTools\permission();
}

/**
 * Retain a bounded review without saving draft content.
 *
 * @param array  $job Review context.
 * @param string $state Review stage.
 * @param string $message Next action.
 */
function remember( array $job, string $state, string $message ): bool {
	$job['status']  = $state;
	$job['message'] = $message;
	return set_transient( key_name(), $job, max( 1, $job['expires'] - time() ) ) || get_transient( key_name() ) === $job;
}

/**
 * Build a fixed conversion map. Only a whole, single card section is eligible.
 *
 * @param array $root Parsed container.
 */
function mapping( array $root ): array {
	$grid = $root['innerBlocks'][0] ?? null;
	if ( 'generateblocks/container' !== $root['blockName'] || 1 !== count( $root['innerBlocks'] )
		|| 'generateblocks/grid' !== ( $grid['blockName'] ?? '' ) || empty( $grid['innerBlocks'] ) || count( $grid['innerBlocks'] ) > 20 ) {
		return array();
	}
	$map = array();
	foreach ( $grid['innerBlocks'] as $card ) {
		$title = $card['innerBlocks'][0] ?? null;
		$a     = $card['attrs'];
		$b     = $title['attrs'] ?? array();
		$id    = $a['postId'] ?? 0;
		if ( 'generateblocks/container' !== $card['blockName'] || 1 !== count( $card['innerBlocks'] )
			|| 'generateblocks/headline' !== ( $title['blockName'] ?? '' ) || $title['innerBlocks']
			|| empty( $a['useDynamicData'] ) || empty( $b['useDynamicData'] ) || ! is_int( $id ) || $id < 1 || ( $b['postId'] ?? null ) !== $id
			|| 'post-type' !== ( $a['dynamicSource'] ?? '' ) || 'post-type' !== ( $b['dynamicSource'] ?? '' )
			|| 'featured-image' !== ( $a['dynamicContentType'] ?? '' ) || 'single-post' !== ( $a['dynamicLinkType'] ?? '' )
			|| 'post-title' !== ( $b['dynamicContentType'] ?? '' ) ) {
			return array();
		}
		$map[] = array( LegacyBlocks\identifier( $card ), LegacyBlocks\identifier( $title ), $id );
	}
	return array(
		'root'  => LegacyBlocks\identifier( $root ),
		'grid'  => LegacyBlocks\identifier( $grid ),
		'cards' => $map,
	);
}

/**
 * Generate the markup from the source hierarchy. Only scoped styling comes from the editor.
 *
 * @param array $map Original IDs and destinations.
 * @param array $styles Editor style records by ID.
 */
function convert( array $map, array $styles ): string {
	$node    = static function ( string $id, string $tag, string $body, int $post = 0 ) use ( $styles ): string {
		$text  = 'h2' === $tag;
		$type  = $text ? 'text' : 'element';
		$attrs = array(
			'uniqueId' => $id,
			'tagName'  => $tag,
			'styles'   => (object) ( $styles[ $id ]['styles'] ?? array() ),
			'css'      => $styles[ $id ]['css'] ?? '',
		);
		$html  = array();
		$extra = '';
		if ( 'a' === $tag ) {
			$html['style'] = '--inline-bg-image: url({{featured_image id:' . $post . '}})';
			$html['href']  = '{{post_permalink id:' . $post . '}}';
			$extra         = ' style="' . $html['style'] . '" href="' . $html['href'] . '"';
		}
		if ( ! str_starts_with( $id, 'col-' ) ) {
			$attrs['htmlAttributes'] = (object) $html;
			$attrs['metadata']       = (object) ( $styles[ $id ]['metadata'] ?? array() );
		}
		$class   = ( $text ? 'gb-text ' : '' ) . 'gb-' . $type . '-' . $id;
		$content = '<' . $tag . ' class="' . $class . '"' . $extra . '>' . $body . '</' . $tag . '>';
		return get_comment_delimited_block_content( 'generateblocks/' . $type, $attrs, "\n" . $content . "\n" );
	};
	$columns = array();
	foreach ( $map['cards'] as list( $card, $title, $post ) ) {
		$heading   = $node( $title, 'h2', '{{post_title id:' . $post . '}}' );
		$columns[] = $node( 'col-' . $card, 'div', $node( $card, 'a', $heading, $post ) );
	}
	return $node( $map['root'], 'div', $node( $map['grid'], 'div', implode( "\n\n", $columns ) ) );
}

/**
 * Re-read the original and all explicit source dependencies.
 *
 * @param int $id Published page.
 */
function original( int $id ): array|\WP_Error {
	$page = get_post( $id );
	if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status || $page->post_password
		|| ! MigrationEditor\idle( $page ) || ! current_user_can( 'edit_post', $id ) || ! wp_revisions_enabled( $page ) || strlen( $page->post_content ) > 65536 ) {
		return RestTools\error( 'migration_original', 'Check page permissions, locks, autosaves, revisions, protection and size.' );
	}
	$read = LegacyBlocks\inspect(
		array(
			'site_url' => Connector\bound_site(),
			'kind'     => 'page',
			'id'       => $id,
			'block'    => 1,
		)
	);
	if ( is_wp_error( $read ) ) {
		return $read;
	}
	$root = parse_blocks( $read['source'] )[0];
	$map  = mapping( $root );
	if ( ! $map || trim( $page->post_content ) !== $read['source'] || $read['section']['blockers'] ) {
		return RestTools\error( 'migration_layout', 'Only an unlocked whole-page dynamic card grid is supported. Review this section in the installed editor.' );
	}
	$blocks  = PostDetails\locations( $page->post_content );
	$sources = LegacyBlocks\source_state( $blocks, $blocks[1] );
	if ( is_wp_error( $sources ) ) {
		return $sources;
	}
	return array(
		'map'     => $map,
		'read'    => $read,
		'sources' => $sources,
		'stamp'   => hash( 'sha256', wp_json_encode( array( $read, $sources, Connector\VERSION, get_stylesheet(), wp_get_theme()->get( 'Version' ) ) ) ),
	);
}

/**
 * Start from a fresh page assessment or explicitly select an identical independent draft.
 *
 * @param array $input Authorised target.
 * @param array $job Review state.
 * @param array $origin Original assessment.
 */
function start( array $input, array &$job, array $origin ): array|\WP_Error {
	$page = get_post( $job['page'] );
	if ( empty( $input['approved'] ) || ( $input['state_hash'] ?? null ) !== $origin['read']['post']['state_hash'] || ! current_user_can( 'edit_pages' ) ) {
		return MigrationEditor\stale();
	}
	$id = $input['draft_id'] ?? 0;
	if ( ! $id ) {
		$prior = get_transient( key_name() );
		if ( isset( $prior['original'], $prior['draft'] ) && $prior['original'] === $origin['stamp'] && get_post( $prior['draft'] ) ) {
			$job['draft'] = $prior['draft'];
			return RestTools\error( 'migration_duplicate', 'Review the existing working draft before requesting another copy.', 409 );
		}
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_status'  => 'draft',
					'post_type'    => 'page',
					'post_content' => $page->post_content,
					'post_title'   => $page->post_title,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
	}
	$job['draft'] = $id;
	$draft        = get_post( $id );
	if ( ! $draft || ! MigrationEditor\available( $draft ) || 'page' !== $draft->post_type || $draft->post_content !== $page->post_content
		|| get_post_meta( $id, '_dp_original', true ) || get_post_meta( $id, '_dp_is_rewrite_republish_copy', true ) ) {
		return RestTools\error( 'migration_copy', 'Check the independent draft, exact source, autosaves and locks. No conversion saved.' );
	}
	$target     = array(
		'site_url' => Connector\bound_site(),
		'kind'     => 'page',
		'id'       => $id,
		'block'    => 1,
	);
	$assessment = LegacyBlocks\inspect( $target );
	if ( is_wp_error( $assessment ) ) {
		return $assessment;
	}
	$job['original'] = $origin['stamp'];
	$job['state']    = $assessment['post']['state_hash'];
	$job['section']  = $origin['map']['root'];
	$job['session']  = bin2hex( random_bytes( 32 ) );
	if ( ! remember( $job, 'validating', 'Run the matching private editor and return its style records and digest.' ) ) {
		return MigrationEditor\stale();
	}
	return array(
		'assessment'    => $assessment,
		'mapping'       => $origin['map'],
		'session'       => $job['session'],
		'expires'       => $job['expires'],
		'theme'         => get_template(),
		'theme_version' => wp_get_theme( get_template() )->get( 'Version' ),
		'connector'     => Connector\VERSION,
	);
}

/**
 * Accept only a reproducible editor result and issue an ordinary draft preview.
 *
 * @param array $input Style and validation evidence.
 * @param array $job Review state.
 * @param array $origin Published source.
 */
function stage( array $input, array &$job, array $origin ): array|\WP_Error {
	$styles = json_decode( $input['styles'] ?? '', true, 12 );
	$state  = PostTools\snapshot( $job['draft'], 'page', true );
	if ( ! is_array( $styles ) || count( $styles ) !== 2 + 3 * count( $origin['map']['cards'] )
		|| ! array_all( $styles, static fn( $item ) => is_array( $item ) && is_array( $item['styles'] ?? null ) && is_string( $item['css'] ?? null ) )
		|| is_wp_error( $state ) || $state['review']['state_hash'] !== $job['state'] || ! MigrationEditor\available( $state['post'] ) ) {
		return MigrationEditor\stale();
	}
	$markup = convert( $origin['map'], $styles );
	$edit   = array(
		'block'            => 1,
		'section_id'       => $job['section'],
		'markup'           => $markup,
		'editor_wordpress' => get_bloginfo( 'version' ),
		'editor_sha256'    => $input['editor_sha256'] ?? '',
	);
	$plan   = LegacyBlocks\plan( $state, $edit );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$edit['editor_receipt'] = bin2hex( random_bytes( 32 ) );
	$job['body']            = hash( 'sha256', $plan['body']['content'] );
	$job['receipt']         = $edit['editor_receipt'];
	$binding                = MigrationEditor\binding( $state, $plan['review']['change']['section'], $origin['sources'] );
	if ( ! set_transient(
		MigrationEditor\key_name(),
		array(
			'edit'    => $edit,
			'binding' => $binding,
			'expires' => $job['expires'],
			'origin'  => $job['original'],
			'page'    => $job['page'],
		),
		900
	)
		|| ! remember( $job, 'draft approval', 'Review the preview before applying it once to the draft.' ) ) {
		return MigrationEditor\stale();
	}
	return LegacyBlocks\preview(
		$edit + array(
			'site_url'   => Connector\bound_site(),
			'kind'       => 'page',
			'id'         => $job['draft'],
			'state_hash' => $job['state'],
		)
	);
}

/**
 * Check the publisher's original and the exact saved draft at every review boundary.
 *
 * @param array $job Review context.
 */
function current( array $job ): bool {
	if ( isset( $job['sections'] ) ) {
		$marker = get_post_meta( $job['draft'], '_churchweb_card_review', true );
		if ( ( $marker['receipt'] ?? null ) !== $job['receipt'] || get_current_user_id() !== $job['actor'] ) {
			return false;
		}
	}
	$origin = isset( $job['sections'] ) ? Connector\SectionMigration\original( $job ) : original( $job['page'] );
	if ( isset( $job['sections'] ) && ( is_wp_error( $origin ) || ( $job['results'] ?? null ) !== $origin['results'] ) ) {
		return false;
	}
	$draft = get_post( $job['draft'] );
	if ( isset( $job['saved_hash'] ) ) {
		$state = PostTools\snapshot( $job['draft'], 'page', true );
		if ( is_wp_error( $state ) || $job['saved_hash'] !== $state['review']['state_hash'] ) {
			return false;
		}
	}
	return ( $job['link'] ?? 'independent' ) === relationship( $job['page'], $job['draft'] )
		&& ! is_wp_error( $origin ) && $job['original'] === $origin['stamp'] && $draft && MigrationEditor\available( $draft )
		&& isset( $job['body'] ) && hash( 'sha256', $draft->post_content ) === $job['body'];
}

/**
 * Bind publication to the reviewed pair, even after the transient expires.
 *
 * @param \WP_Post $page Original.
 * @param \WP_Post $draft Source draft.
 * @param string   $digest Compared evidence.
 * @param string   $pair Automatic comparison identifier, empty for manual review.
 */
function reviewed( \WP_Post $page, \WP_Post $draft, string $digest, string $pair = '' ): bool {
	if ( ! MigrationEditor\idle( $page ) || ! MigrationEditor\idle( $draft ) ) {
		return false;
	}
	$link = relationship( $page->ID, $draft->ID );
	if ( is_wp_error( $link ) ) {
		return false;
	}
	$marker = get_post_meta( $draft->ID, '_churchweb_card_review', true );
	$job    = get_transient( key_name() );
	if ( ! empty( $job['remove'] ) && ! approved_removal( $job, $page ) ) {
		return false;
	}
	if ( ( $job['automatic_pair'] ?? '' ) !== $pair ) {
		return false;
	}
	if ( '' !== $pair ) {
		return 'awaiting approval' === status()['status'] && $page->ID === $job['page'] && $draft->ID === $job['draft']
			&& get_current_user_id() === $job['actor'] && $digest === $job['comparison'] && $pair === $job['pair_id']
			&& isset( $marker['receipt'] ) && $marker['receipt'] === $job['receipt'] && current( $job );
	}
	if ( ! $marker ) {
		if ( ( $job['draft'] ?? null ) !== $draft->ID || ! isset( $job['body'] ) ) {
			if ( 'independent' !== $link ) {
				return false;
			}
			// A manual review of an unrelated layout has no automatic comparison stamp.
			$origin = original( $page->ID );
			if ( is_wp_error( $origin ) ) {
				return true;
			}
			$pair = array(
				'site'     => Connector\current_identity(),
				'page'     => $page->ID,
				'draft'    => $draft->ID,
				'original' => $origin['stamp'],
				'body'     => hash( 'sha256', $draft->post_content ),
			);
			return null === RestTools\option_bytes( difference_key( $pair ) );
		}
		return 'awaiting approval' === status()['status'] && $job['page'] === $page->ID && $job['comparison'] === $digest && current( $job );
	}
	return 'awaiting approval' === ( status()['status'] ?? '' ) && ( $marker['receipt'] ?? '' ) === $job['receipt']
		&& $page->ID === $job['page'] && $draft->ID === $job['draft'] && $digest === $job['comparison'] && current( $job );
}

/**
 * Check a saved automatic draft before issuing a one-use rendering grant.
 *
 * @param array $job Review state.
 * @param bool  $paired Whether to issue an automated attempt identifier.
 */
function render_grant( array &$job, bool $paired = false ): array|\WP_Error {
	if ( ! current( $job ) || ! is_ssl() || ! str_starts_with( get_permalink( $job['page'] ), home_url( '/' ) ) ) {
		return RestTools\error( 'migration_render_state', 'Check the saved pages, dependencies and secure same-site permalink before rendering.', 409 );
	}
	$state = PostTools\snapshot( $job['draft'], 'page', true );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$job['saved_hash'] = $state['review']['state_hash'];
	$token             = bin2hex( random_bytes( 32 ) );
	$key               = 'churchweb_view_' . hash( 'sha256', $token );
	$job['render']     = $key;
	$job['review_key'] = key_name();
	$job['actor']      = get_current_user_id();
	$job['deadline']   = min( time() + 90, $job['expires'] );
	$job['difference'] = RestTools\option_bytes( difference_key( $job ) );
	if ( false === $job['difference'] ) {
		return RestTools\error( 'migration_storage', 'Cannot check previous differences. Retry after storage recovers.', 409 );
	}
	unset( $job['comparison'], $job['evidence'], $job['pair_id'], $job['diagnostics'] );
	if ( $paired ) {
		$job['pair_id'] = bin2hex( random_bytes( 32 ) );
	}
	$job['before'] = hash( 'sha256', get_post( $job['page'] )->post_content );
	if ( ! remember( $job, 'comparing', 'Render grant issued. No completed comparison has been received.' )
		|| ! set_transient( $key, array_diff_key( $job, array_flip( array( 'session', 'receipt' ) ) ), 90 ) ) {
		return MigrationEditor\stale();
	}
	return array(
		'url'          => get_permalink( $job['page'] ),
		'render_token' => $token,
		'body_sha256'  => $job['body'],
		'expires'      => $job['deadline'],
	);
}

/** Only the selected public page can render the exact conversion in this POST. */
function render(): void {
	$token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_CHURCHWEB_RENDER'] ?? '' ) );
	unset( $_SERVER['HTTP_X_CHURCHWEB_RENDER'] );
	$key   = 'churchweb_view_' . hash( 'sha256', $token );
	$grant = get_transient( $key );
	nocache_headers();
	header( 'Cache-Control: private, no-store, max-age=0' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( 'Referrer-Policy: no-referrer' );
	if ( ! is_ssl() || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) || ! $grant || ! delete_transient( $key )
		|| ( $grant['link'] ?? 'independent' ) !== relationship( $grant['page'], $grant['draft'] )
		|| $grant['deadline'] <= time() || ! Connector\is_bound() || Connector\current_identity() !== $grant['site']
		|| ! Connector\feature_enabled( 'rest_tools' ) || ! Connector\feature_enabled( 'generatepress_bridge' )
		|| ! user_can( $grant['actor'], 'manage_options' ) || ! user_can( $grant['actor'], 'unfiltered_html' )
		|| ! user_can( $grant['actor'], 'edit_post', $grant['draft'] ) || ! user_can( $grant['actor'], 'edit_post', $grant['page'] )
		|| ! hash_equals( $key, get_transient( $grant['review_key'] )['render'] ?? '' ) ) {
		wp_die( 'Expired preview.', '', array( 'response' => 403 ) );
	}
	add_filter(
		'the_posts',
		static function ( $posts, $query ) use ( $grant ) {
			if ( ! $query->is_main_query() ) {
				return $posts;
			}
			$draft = get_post( $grant['draft'] );
			if ( ! $query->is_page() || 1 !== count( $posts ) || $posts[0]->ID !== $grant['page']
			|| 'publish' !== $posts[0]->post_status || $posts[0]->post_password || ! $draft || 'draft' !== $draft->post_status
			|| $draft->post_password || hash( 'sha256', $draft->post_content ) !== $grant['body']
			|| hash( 'sha256', $posts[0]->post_content ) !== $grant['before'] ) {
				wp_die( 'Read both pages again.', '', array( 'response' => 409 ) );
			}
			$posts[0]               = clone $posts[0];
			$posts[0]->post_content = $draft->post_content;
			header( 'X-ChurchWeb-Preview: ' . $grant['body'] );
			header( 'X-ChurchWeb-Evidence: ' . hash_hmac( 'sha256', $grant['render'], wp_salt() ) );
			return $posts;
		},
		5,
		2
	);
}

/**
 * Mark only a user-approved draft write for continued review.
 *
 * @param int   $id Draft ID.
 * @param array $changes Approved preview.
 * @param array $created Exact new marker, if any.
 */
function mark( int $id, array $changes, array &$created ): bool {
	$job = get_transient( key_name() );
	if ( ! isset( $job['receipt'] ) || ! hash_equals( $job['receipt'], $changes['editor_receipt'] ?? '' ) ) {
		return ! get_post_meta( $id, '_churchweb_card_review', true );
	}
	$marker          = array_intersect_key( $job, array_flip( array( 'body', 'original', 'receipt', 'page', 'draft', 'section', 'site', 'sections', 'remove', 'link', 'context_ids' ) ) );
	$marker['actor'] = get_current_user_id();
	if ( ! add_post_meta( $id, '_churchweb_card_review', $marker, true ) || get_post_meta( $id, '_churchweb_card_review', false ) !== array( $marker ) ) {
		return false;
	}
	$created = $marker;
	return true;
}

/**
 * Recover only a verified no-write under the existing draft and review locks.
 *
 * @param \WP_Post $before Approved untouched draft.
 * @param array    $marker Marker created by this attempt.
 */
function refused( \WP_Post $before, array $marker ): void {
	$id     = $before->ID;
	$stored = RestTools\stored_post( $id );
	$job    = get_transient( key_name() );
	if ( ! $stored || get_object_vars( $before ) !== get_object_vars( $stored ) || 'draft' !== $stored->post_status
		|| $id !== $marker['draft'] || get_current_user_id() !== $marker['actor'] || Connector\current_identity() !== $marker['site']
		|| ( $job['receipt'] ?? null ) !== $marker['receipt'] || hash( 'sha256', $stored->post_content ) === $marker['body']
		|| get_post_meta( $id, '_churchweb_card_review', false ) !== array( $marker ) ) {
		return;
	}
	if ( delete_post_meta( $id, '_churchweb_card_review', $marker ) ) {
		delete_transient( key_name() );
	}
}

/**
 * Read an existing editor conversion without creating, marking or saving a draft.
 * Rebuild every byte from the original and verified replacement styling.
 *
 * @param array $input Fresh original and draft hashes.
 */
function existing( array $input ): array|\WP_Error {
	$id     = $input['draft_id'] ?? 0;
	$origin = original( $input['id'] );
	if ( is_wp_error( $origin ) ) {
		return $origin;
	}
	if ( ! $id || ( $input['state_hash'] ?? null ) !== $origin['read']['post']['state_hash'] ) {
		return RestTools\error( 'migration_original_changed', 'Read the original again and select the saved conversion.', 409 );
	}
	$state = PostTools\snapshot( $id, 'page', true );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	if ( ( $input['draft_hash'] ?? null ) !== $state['review']['state_hash'] ) {
		return RestTools\error( 'migration_draft_changed', 'Read the changed draft again before resuming.', 409 );
	}
	$link = relationship( $input['id'], $id );
	if ( is_wp_error( $link ) ) {
		return $link;
	}
	if ( metadata_exists( 'post', $id, '_churchweb_card_review' ) ) {
		return RestTools\error( 'migration_existing_review', 'Check the existing review and its administrator before resuming.', 409 );
	}
	if ( ! MigrationEditor\available( $state['post'] ) ) {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return RestTools\error( 'migration_permission', 'Use an administrator with draft editing permission.', 403 );
		}
		require_once ABSPATH . 'wp-admin/includes/post.php';
		if ( wp_check_post_lock( $id ) ) {
			return RestTools\error( 'migration_locked', 'Wait for the current editor to close the draft.', 409 );
		}
		if ( 'draft' === $state['post']->post_status && ! $state['post']->post_password ) {
			return RestTools\error( 'migration_autosave', 'Resolve the newer autosave in the editor and read both pages again.', 409 );
		}
		return RestTools\error( 'migration_unavailable', 'Select an unprotected ordinary draft page.', 409 );
	}
	$body   = $state['post']->post_content;
	$blocks = PostDetails\locations( $body );
	if ( strlen( $body ) > 65536 || is_wp_error( $blocks ) || count( $blocks ) !== 2 + 3 * count( $origin['map']['cards'] ) ) {
		return RestTools\error( 'migration_structure', 'Check the converted block count, markup and size against the original grid.', 409 );
	}
	$styles = array();
	foreach ( $blocks as $block ) {
		$styles[ LegacyBlocks\identifier( $block ) ] = $block['attrs'];
	}
	$settings = Connector\BlockFields\editor_settings( $state['post'] );
	if ( trim( $body ) !== convert( $origin['map'], $styles )
		|| ! LegacyBlocks\equivalent( parse_blocks( $origin['read']['source'] )[0], parse_blocks( trim( $body ) )[0], '', $settings['allowedBlockTypes'] ?? false ) ) {
		return RestTools\error( 'migration_pair', 'This saved draft does not match the original dynamic grid. Stop and review.', 409 );
	}
	return array(
		'saved_hash' => $input['draft_hash'],
		'link'       => $link,
		'body'       => hash( 'sha256', $body ),
		'original'   => $origin['stamp'],
		'page'       => $input['id'],
		'draft'      => $id,
		'section'    => $origin['map']['root'],
		'site'       => Connector\current_identity(),
		'actor'      => get_current_user_id(),
	);
}

/**
 * Restart comparison after expiry without carrying over a decision.
 *
 * @param array $input Explicit pair.
 */
function resume( array $input ): array|\WP_Error {
	$id  = $input['draft_id'] ?? 0;
	$job = get_post_meta( $id, '_churchweb_card_review', true );
	if ( $job && ( ! is_array( $job ) || ( $job['actor'] ?? null ) !== get_current_user_id() || ( $job['page'] ?? null ) !== $input['id'] ) ) {
		return RestTools\error( 'migration_existing_review', 'Use the original administrator and page for this reviewed draft.', 409 );
	}
	if ( ! $job && $id && ! empty( $input['approved'] ) ) {
		$job = existing( $input );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
	}
	// Refresh only the query baseline on explicit resume. Never carry forward approval.
	if ( isset( $job['sections'] ) && ! empty( $input['approved'] ) && $id === $job['draft'] && Connector\current_identity() === $job['site'] ) {
		$origin = Connector\SectionMigration\original( $job );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		// Permit a fresh comparison of an otherwise identical 2.15.0 removal. Keep its difference hold.
		if ( ! empty( $job['remove'] ) && $job['original'] === $origin['prior_stamp'] ) {
			$job['prior_stamp'] = $job['original'];
			$job['original']    = $origin['stamp'];
		}
		$job['results'] = $origin['results'];
	}
	if ( empty( $input['approved'] ) || ! is_array( $job ) || get_current_user_id() !== $job['actor'] || Connector\current_identity() !== $job['site']
		|| $job['draft'] !== $id || $job['page'] !== $input['id'] || ! current( $job ) ) {
		return RestTools\error( 'migration_saved_state', 'Confirm approval and recheck the saved draft, original and dependencies before resuming.', 409 );
	}
	if ( isset( $job['sections'] ) ) {
		$page  = PostTools\snapshot( $job['page'], 'page', true );
		$draft = PostTools\snapshot( $id, 'page', true );
		if ( is_wp_error( $page ) || is_wp_error( $draft ) || ( $input['state_hash'] ?? null ) !== $page['review']['state_hash']
			|| ( $input['draft_hash'] ?? null ) !== $draft['review']['state_hash'] ) {
			return MigrationEditor\stale();
		}
		$job['saved_hash'] = $input['draft_hash'];
	}
	// A separate client can reopen an unchanged incomplete run to review the risks.
	$prior = get_transient( key_name() );
	if ( isset( $prior['diagnostics'] ) && 'inactive' !== status()['status'] && $prior['draft'] === $id && $prior['page'] === $job['page']
		&& $prior['original'] === $job['original'] && $prior['body'] === $job['body'] && current( $prior ) ) {
		$job['diagnostics'] = $prior['diagnostics'];
	}
	$job['session'] = bin2hex( random_bytes( 32 ) );
	$job['expires'] = time() + 900;
	return remember( $job, 'draft approval', 'Saved draft identified. Repeat the protected comparison.' ) ? array(
		'session' => $job['session'],
		'expires' => $job['expires'],
	) : MigrationEditor\stale();
}

/**
 * Run a single scoped operation. No operation publishes.
 *
 * @param array $input Authenticated operation.
 */
function execute( $input ): array|\WP_Error {
	if ( ! allowed( $input ) ) {
		return RestTools\error( 'migration_permission', 'Use the bound administrator connection with full markup permission.', 403 );
	}
	if ( in_array( $input['operation'], array( 'status', 'validate', 'evidence' ), true ) ) {
		return operation( $input );
	}
	// Serialize mutations with the operator and transfer paths before reading the session.
	$lock = RestTools\lock_item( 'card_review', get_current_user_id() );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		return operation( $input );
	} finally {
		RestTools\conditional_delete( $lock[0], $lock[1] );
	}
}

/**
 * Dispatch an authorised request against the current administrator's review.
 *
 * @param array $input Authenticated operation.
 */
function operation( array $input ): array|\WP_Error {
	$op = $input['operation'];
	if ( ! in_array( $op, array( 'status', 'discard', 'cancel' ), true ) && ! Connector\DependencyVersions\conversion_ready() ) {
		return RestTools\error( 'migration_blocks', 'Check GenerateBlocks ' . Connector\DependencyVersions\BLOCKS . ' or later and its registered blocks before conversion.', 409 );
	}
	if ( 'status' === $op ) {
		$error = get_transient( key_name() . '_error' );
		$row   = status();
		if ( ( $error['page'] ?? null ) === $input['id'] ) {
			if ( isset( $row['page'] ) && $row['page'] !== $input['id'] ) {
				$row = array(
					'page'    => $input['id'],
					'status'  => 'inactive',
					'message' => 'No active review for this page. Check the last failure.',
				);
			}
			return $row + array( 'last_failure' => $error );
		}
		return isset( $row['page'] ) && $row['page'] !== $input['id'] ? MigrationEditor\stale() : $row;
	}
	$job = get_transient( key_name() );
	if ( 'sections' === $op ) {
		return Connector\SectionMigration\begin( $input );
	}
	if ( 'resume' === $op ) {
		$result = resume( $input );
		if ( is_wp_error( $result ) ) {
			report_failure( $result, $input );
		} else {
			delete_transient( key_name() . '_error' );
		}
		return $result;
	}
	if ( 'start' === $op ) {
		if ( 'inactive' !== status()['status'] && ( $job['page'] !== $input['id'] || ( isset( $job['body'] ) && ( $input['draft_id'] ?? 0 ) !== $job['draft'] ) ) ) {
			$error = RestTools\error( 'migration_busy', 'Finish the active review or wait for expiry before starting a different page.', 409 );
			report_failure( $error, $input );
			return $error;
		}
		$job    = array(
			'page'    => $input['id'],
			'draft'   => 0,
			'section' => '1',
			'site'    => Connector\current_identity(),
			'expires' => time() + 900,
		);
		$origin = original( $job['page'] );
		$result = is_wp_error( $origin ) ? $origin : start( $input, $job, $origin );
	} elseif ( ! isset( $job['session'] ) || 'inactive' === status()['status'] || $job['page'] !== $input['id']
		|| ! hash_equals( $job['session'], $input['session'] ?? '' ) ) {
		$error = RestTools\error( 'migration_session', 'Review expired or session mismatch. Read both pages and resume with fresh evidence.', 409 );
		if ( 'incomplete' !== $op ) {
			report_failure( $error, $input );
		}
		return $error;
	} elseif ( 'stage_sections' === $op && isset( $job['sections'] ) && 'validating' === $job['status'] ) {
		return Connector\SectionMigration\stage( $job, $input );
	} elseif ( isset( $job['sections'] ) && in_array( $op, array( 'stage', 'render', 'evidence' ), true ) ) {
		return MigrationEditor\stale();
	} elseif ( 'accept_removal' === $op ) {
		return accept_removal( $job, $input );
	} elseif ( 'incomplete' === $op ) {
		return incomplete( $job, $input );
	} elseif ( 'assess_exception' === $op || 'accept_exception' === $op ) {
		return exception_operation( $job, $input );
	} elseif ( in_array( $job['status'], array( 'incomplete', 'exception proposed', 'exception accepted' ), true ) && 'validate' !== $op ) {
		return RestTools\error( 'migration_restart', 'Use a fresh resume to restart the comparison. No evidence was accepted.', 409 );
	} elseif ( 'pair' === $op && in_array( $job['status'], array( 'draft approval', 'comparing', 'review required' ), true ) ) {
		$origin = isset( $job['sections'] ) ? Connector\SectionMigration\original( $job ) : original( $job['page'] );
		if ( is_wp_error( $origin ) || ! current( $job ) || $origin['stamp'] !== $job['original'] ) {
			return RestTools\error( 'migration_pair_changed', 'Read both pages and dependencies before comparing.', 409 );
		}
		unset( $job['operator'] );
		$grant = render_grant( $job, true );
		return is_wp_error( $grant ) ? $grant : $grant + array(
			'pair_id'               => $job['pair_id'],
			'analytics_diagnostics' => true,
			'mapping'               => $origin['map'],
			'original'              => $job['original'],
			'draft'                 => $job['draft'],
			'page'                  => $job['page'],
			'source_gap'            => isset( $job['sections'] ) ? null : parse_blocks( $origin['read']['source'] )[0]['innerBlocks'][0]['attrs']['verticalGap'] ?? null,
			'destinations'          => array_map( static fn( $card ) => get_permalink( $card[2] ), $origin['map']['cards'] ?? array() ),
		);
	} elseif ( 'validate' === $op ) {
		if ( ! isset( $job['body'] ) || ! current( $job ) ) {
			return RestTools\error( 'migration_pair_changed', 'Read the saved pair and dependencies again.', 409 );
		}
		return status() + array(
			'original'    => $job['original'],
			'body_sha256' => $job['body'],
		);
	} elseif ( in_array( $op, array( 'trial', 'repair' ), true ) && ! empty( $input['approved'] ) && isset( $job['saved_hash'], $job['render'] )
		&& hash_equals( hash_hmac( 'sha256', $job['render'], wp_salt() ), $input['render_proof'] ?? '' ) ) {
		$state = PostTools\snapshot( $job['draft'], 'page', true );
		$plan  = is_wp_error( $state ) ? $state : gap_plan( $state, array( 'pair_hash' => hash( 'sha256', $job['session'] ) ) );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$change = $plan['review']['change'];
		if ( 'trial' === $op ) {
			return Connector\SectionMigration\versions() + array(
				'change' => $change,
				'source' => $plan['body']['content'],
				'draft'  => $job['draft'],
				'prior'  => $job['body'],
			);
		}
		if ( ( isset( $job['sections'] ) || isset( $input['editor_sha256'] ) ) && ( $input['editor_sha256'] ?? null ) !== $change['body_sha256'] ) {
			return MigrationEditor\stale();
		}
		return PostTools\preview(
			'restore_card_gap',
			array(
				'site_url'   => Connector\bound_site(),
				'kind'       => 'page',
				'id'         => $job['draft'],
				'state_hash' => $job['saved_hash'],
				'pair_hash'  => hash( 'sha256', $job['session'] ),
			),
			array( 'pair_hash' ),
			true
		);
	} elseif ( 'evidence' === $op ) {
		if ( in_array( $job['status'], array( 'review required', 'awaiting approval' ), true ) && ! empty( $job['evidence'] ) && current( $job ) ) {
			return $job['evidence'];
		}
		return RestTools\error( 'migration_evidence', 'No current operator comparison. Repeat the paired captures.', 409 );
	} elseif ( 'stage' === $op && 'validating' === $job['status'] ) {
		$origin = original( $job['page'] );
		$result = ! is_wp_error( $origin ) && $origin['stamp'] === $job['original'] ? stage( $input, $job, $origin ) : MigrationEditor\stale();
	} elseif ( 'render' === $op && in_array( $job['status'], array( 'draft approval', 'comparing', 'review required' ), true ) ) {
		unset( $job['operator'] );
		$result = render_grant( $job );
	} elseif ( 'compare' === $op && empty( $job['remove'] ) && 'comparing' === $job['status'] && empty( $job['operator'] ) && current( $job ) && ! get_transient( $job['render'] )
		&& hash_equals( hash_hmac( 'sha256', $job['render'], wp_salt() ), $input['render_proof'] ?? '' ) && isset( $input['comparison_sha256'] ) && ! empty( $input['matched'] ) ) {
		$job['comparison'] = $input['comparison_sha256'];
		$result            = remember_match( $job, 'Review screenshots, accessibility, behaviour and recovery.' ) ? status() : MigrationEditor\stale();
	} elseif ( 'auto_review' === $op ) {
		$checks = $input['checks'] ?? array();
		if ( 'review required' !== status()['status'] || ! isset( $job['pair_id'], $job['receipt'] ) || ! empty( $job['operator'] )
			|| ! empty( $job['remove'] ) || ! empty( $input['diagnostics'] ) || ! empty( $input['accept_risks'] )
			|| ( $input['pair_id'] ?? null ) !== $job['pair_id'] || ( $input['draft_id'] ?? null ) !== $job['draft']
			|| ( $input['comparison_sha256'] ?? null ) !== $job['comparison'] || true !== ( $input['approved'] ?? null )
			|| true !== ( $input['editor_verified'] ?? null ) || true !== ( $input['recovery'] ?? null )
			|| ! is_array( $checks ) || count( $checks ) !== count( CHECK_RISKS ) || array_diff_key( CHECK_RISKS, $checks )
			|| array_diff( $checks, array( 'passed' ) ) || ! Connector\PageBody\can_publish() || ! current( $job ) ) {
			return RestTools\error( 'migration_automatic', 'Check migration authority, saved pair, evidence and recovery. Hold transfer.', 409 );
		}
		$job['automatic_pair'] = $job['pair_id'];
		$job['checks']         = $checks;
		return remember( $job, 'awaiting approval', 'Automatic review complete. Preview and apply only this authorised match.' ) ? status() : MigrationEditor\stale();
	} elseif ( 'review' === $op && 'review required' === status()['status'] && current( $job ) && ( $input['comparison_sha256'] ?? '' ) === $job['comparison'] && ! empty( $input['approved'] ) ) {
		$result = remember( $job, 'awaiting approval', 'Use a separate approved page transfer. Keep the recovery revision.' ) ? status() : MigrationEditor\stale();
	} else {
		$result = RestTools\error( 'migration_blocked', 'Editor validation, rendering, comparison or review incomplete. Reassess this draft.', 409 );
	}
	if ( is_wp_error( $result ) ) {
		$job['code'] = $result->get_error_code();
		if ( 'start' === $op && 'inactive' !== status()['status'] ) {
			report_failure( $result, $input );
		} else {
			remember( $job, 'blocked', $result->get_error_message() );
		}
	} else {
		delete_transient( key_name() . '_error' );
	}
	return $result;
}

/**
 * Restore one explicit pixel gap. Reconstruct both serializations without client CSS.
 *
 * @param array $state Draft snapshot.
 * @param array $input Preview binding.
 */
function gap_plan( array $state, array $input ): array|\WP_Error {
	$job   = get_transient( key_name() );
	$post  = $state['post'];
	$error = RestTools\error( 'migration_gap', 'No unique local draft setting can be restored safely. Review the layout.', 409 );
	if ( 'comparing' !== status()['status'] || ! isset( $job['session'], $job['saved_hash'], $job['render'] )
		|| get_transient( $job['render'] ) || ! empty( $job['operator'] )
		|| ! allowed( array( 'site_url' => Connector\bound_site() ) ) || $job['draft'] !== $post->ID
		|| hash( 'sha256', $job['session'] ) !== ( $input['pair_hash'] ?? '' )
		|| ! current( $job ) || ! wp_revisions_enabled( $post ) ) {
		return $error;
	}
	if ( isset( $job['sections'] ) ) {
		$change = section_spacing( $job, $state, $error );
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$content = $change['content'];
		unset( $change['content'] );
		$review           = $state['review'];
		$review['change'] = $change + array( 'body_sha256' => hash( 'sha256', $content ) );
	} else {
		$source = original( $job['page'] );
		$blocks = PostDetails\locations( $post->post_content );
		if ( is_wp_error( $source ) || $job['original'] !== $source['stamp'] || is_wp_error( $blocks ) ) {
			return $error;
		}
		$map    = $source['map'];
		$gap    = parse_blocks( $source['read']['source'] )[0]['innerBlocks'][0]['attrs']['verticalGap'] ?? null;
		$styles = array();
		foreach ( $blocks as $block ) {
			$styles[ LegacyBlocks\identifier( $block ) ] = $block['attrs'];
		}
		$grid = $map['grid'];
		$old  = $styles[ $grid ]['styles']['rowGap'] ?? null;
		if ( ! is_int( $gap ) || $gap < 0 || $gap > 200 || ! is_string( $old ) || ! preg_match( '/^\d{1,3}px$/D', $old )
			|| $gap . 'px' === $old || convert( $map, $styles ) !== $post->post_content ) {
			return $error;
		}
		$css   = $styles[ $grid ]['css'];
		$match = '/(?<=[;{])row-gap:' . preg_quote( $old, '/' ) . '(?=[;}])/';
		if ( ! str_starts_with( $css, '.gb-element-' . $grid . '{' ) || 1 !== substr_count( $css, '{' ) || 1 !== preg_match_all( $match, $css ) ) {
			return $error;
		}
		$styles[ $grid ]['styles']['rowGap'] = $gap . 'px';
		$styles[ $grid ]['css']              = preg_replace( $match, 'row-gap:' . $gap . 'px', $css );
		$content                             = convert( $map, $styles );
		$review                              = $state['review'];
		$review['change']                    = array(
			'grid'        => $grid,
			'before'      => $old,
			'after'       => $gap . 'px',
			'body_sha256' => hash( 'sha256', $content ),
		);
		$review['change']['selector']        = '.gb-element-' . $grid;
		$review['change']['property']        = 'row-gap';
	}
	return array(
		'review'         => $review,
		'body'           => array( 'content' => $content ),
		'expected'       => array( 'post_content' => $content ),
		'related_fields' => $state['related_fields'],
		'verify_files'   => true,
		'pair_hash'      => $input['pair_hash'],
	);
}

/**
 * Rebind an existing automatic marker only after verified read-back.
 *
 * @param array $plan Exact repair.
 * @param array $review Verified result.
 */
function finish_gap( array $plan, array $review ): array|\WP_Error {
	$job = get_transient( key_name() );
	if ( ! isset( $job['session'] ) || hash( 'sha256', $job['session'] ) !== $plan['pair_hash'] ) {
		return MigrationEditor\stale();
	}
	delete_transient( key_name() );
	if ( isset( $job['receipt'] ) ) {
		$marker = get_post_meta( $job['draft'], '_churchweb_card_review', true );
		if ( ( $marker['receipt'] ?? null ) !== $job['receipt'] || $marker['body'] !== $job['body']
			|| ! update_post_meta(
				$job['draft'],
				'_churchweb_card_review',
				array_merge(
					$marker,
					array(
						'body'    => hash( 'sha256', $plan['body']['content'] ),
						'receipt' => bin2hex( random_bytes( 32 ) ),
					)
				),
				$marker
			) ) {
			return MigrationEditor\stale();
		}
	}
	return $review;
}

/**
 * Restore one existing local native declaration from the selected legacy root.
 *
 * @param array     $job Protected pair.
 * @param array     $state Locked draft snapshot.
 * @param \WP_Error $error Unsupported or ambiguous correction.
 */
function section_spacing( array $job, array $state, \WP_Error $error ): array|\WP_Error {
	$origin = Connector\SectionMigration\original( $job );
	$body   = $state['post']->post_content;
	$blocks = PostDetails\locations( $body );
	if ( is_wp_error( $origin ) || is_wp_error( $blocks ) || ! empty( $job['context_ids'] ) ) {
		return $error;
	}
	if ( ! empty( $job['remove'] ) ) {
		$change = heading_space( $job, $origin );
		return $change && $body === $change['prior'] ? array_diff_key( $change, array( 'prior' => true ) ) : $error;
	}
	$changes = array();
	foreach ( $origin['rows'] as $row ) {
		$id     = $row['section']['section_id'];
		$source = parse_blocks( $row['source'] )[0]['attrs']['styles'] ?? array();
		foreach ( $blocks as $block ) {
			if ( LegacyBlocks\identifier( $block ) !== $id || ! in_array( $block['name'], array( 'generateblocks/text', 'generateblocks/element' ), true ) ) {
				continue;
			}
			$attrs = $block['attrs'];
			$css   = $attrs['css'] ?? '';
			$class = 'gb-' . substr( $block['name'], 15 ) . '-' . $id;
			if ( ! is_string( $css ) || ! str_starts_with( $css, '.' . $class . '{' ) || 1 !== substr_count( $css, '{' ) || ! empty( $attrs['globalClasses'] ) ) {
				continue;
			}
			foreach ( array( 'marginTop', 'marginBottom', 'paddingTop', 'paddingBottom', 'fontSize', 'lineHeight', 'rowGap' ) as $key ) {
				$old = $attrs['styles'][ $key ] ?? null;
				$new = $source[ $key ] ?? null;
				if ( $old === $new || ! is_string( $old ) || ! is_string( $new ) || ! preg_match( '/^\d{1,3}px$/D', $old ) || ! preg_match( '/^\d{1,3}px$/D', $new ) ) {
					continue;
				}
				$property = strtolower( preg_replace( '/[A-Z]/', '-$0', $key ) );
				$match    = '/(?<=[;{])' . $property . ':' . $old . '(?=[;}])/';
				$part     = substr( $body, $block['start'], $block['inner'] - $block['start'] );
				$needle   = '"' . $key . '":"' . $old . '"';
				if ( 1 !== preg_match_all( $match, $css ) || 1 !== substr_count( $part, $needle ) || 1 !== substr_count( $part, $css ) ) {
					return $error;
				}
				$next      = str_replace( array( $needle, $css ), array( '"' . $key . '":"' . $new . '"', preg_replace( $match, $property . ':' . $new, $css ) ), $part );
				$changes[] = array(
					'content'  => substr_replace( $body, $next, $block['start'], strlen( $part ) ),
					'selector' => '.' . $class,
					'property' => $property,
					'before'   => $old,
					'after'    => $new,
				);
			}
		}
	}
	return 1 === count( $changes ) ? $changes[0] : $error;
}

/**
 * Reconstruct exactly one neutral leading margin. The client must prove the actual collapsed displacement.
 *
 * @param array $job Protected section selection.
 * @param array $origin Revalidated original page.
 */
function heading_space( array $job, array $origin ): ?array {
	if ( empty( $job['remove'] ) || $job['remove'] !== $job['sections'] || ! empty( $job['context_ids'] ) || count( $origin['rows'] ) !== count( $job['remove'] ) ) {
		return null;
	}
	$source = $origin['state']['post']->post_content;
	$pos    = 0;
	$prior  = '';
	foreach ( $origin['rows'] as $row ) {
		$gap = substr( $source, $pos, $row['start'] - $pos );
		if ( '' !== trim( $gap ) || 'empty' !== $row['section']['assessment']['route'] || 'headline' !== $row['section']['assessment']['family'] ) {
			return null;
		}
		$prior .= $gap;
		$pos    = $row['end'];
	}
	$prior .= substr( $source, $pos );
	$id     = $origin['rows'][0]['section']['section_id'];
	if ( ! preg_match( '/^[a-f0-9]{8}$/D', $id ) || str_contains( $prior, $id ) || '' === trim( $prior ) ) {
		return null;
	}
	$class  = 'gb-element-' . $id;
	$attrs  = array(
		'uniqueId'       => $id,
		'tagName'        => 'div',
		'styles'         => array( 'marginBottom' => '20px' ),
		'css'            => '.' . $class . '{margin-bottom:20px}',
		'htmlAttributes' => new \stdClass(),
		'metadata'       => new \stdClass(),
	);
	$markup = get_comment_delimited_block_content( 'generateblocks/element', $attrs, "\n<div class=\"$class\"></div>\n" );
	return array(
		'content'       => substr_replace( $prior, $markup, $origin['rows'][0]['start'], 0 ),
		'prior'         => $prior,
		'selector'      => '.' . $class,
		'property'      => 'margin-bottom',
		'before'        => '0px',
		'after'         => '20px',
		'heading_space' => true,
	);
}
