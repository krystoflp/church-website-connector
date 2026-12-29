<?php
/**
 * Temporary editor handoff. Never save content or issue an approval here.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\MigrationEditor;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\LegacyBlocks;
use ChurchWebsiteConnector\PostDetails;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/dependency-versions.php';

/** Only the most recent section for this user on this blog. */
function key_name(): string {
	return 'churchweb_editor_' . get_current_user_id();
}

/**
 * Check the current account and draft, including in MCP requests outside admin.
 *
 * @param \WP_Post $post Saved target.
 */
function available( \WP_Post $post ): bool {
	if ( ! Connector\DependencyVersions\conversion_ready() || 'draft' !== $post->post_status || $post->post_password || ! in_array( $post->post_type, array( 'page', 'post' ), true )
		|| ! Connector\is_bound() || true !== PostTools\permission() || ! current_user_can( 'edit_post', $post->ID ) || ! current_user_can( 'unfiltered_html' ) ) {
		return false;
	}
	return idle( $post );
}

/**
 * Apply the same editing conflict checks to either side of a transfer.
 *
 * @param \WP_Post $post Current page or draft.
 */
function idle( \WP_Post $post ): bool {
	return ! in_array( true, editing_conflicts( $post ), true );
}

/**
 * Distinguish a concurrent editor from unsaved newer work.
 *
 * @param \WP_Post $post Current page or draft.
 */
function editing_conflicts( \WP_Post $post ): array {
	require_once ABSPATH . 'wp-admin/includes/post.php';
	$autosave = wp_get_post_autosave( $post->ID );
	return array(
		'locked'         => (bool) wp_check_post_lock( $post->ID ),
		'newer_autosave' => $autosave && $autosave->post_modified_gmt > $post->post_modified_gmt,
	);
}

/**
 * Bind both the editor request and the retained result to fresh server evidence.
 *
 * @param array  $state Current snapshot.
 * @param array  $section Selected root.
 * @param string $sources Hash of linked content.
 */
function binding( array $state, array $section, string $sources ): string {
	return hash(
		'sha256',
		wp_json_encode(
			array(
				Connector\current_identity(),
				get_current_blog_id(),
				get_current_user_id(),
				Connector\VERSION,
				get_bloginfo( 'version' ),
				defined( 'GENERATEBLOCKS_VERSION' ) ? GENERATEBLOCKS_VERSION : null,
				defined( 'GENERATEBLOCKS_PRO_VERSION' ) ? GENERATEBLOCKS_PRO_VERSION : null,
				$state['review']['kind'],
				$state['review']['id'],
				$state['review']['state_hash'],
				hash( 'sha256', $state['post']->post_content ),
				$section,
				$sources,
			)
		)
	);
}

/**
 * Refuse editor tabs loaded before a plugin, core or site change.
 *
 * @param int $id Target ID.
 */
function editor_action( int $id ): string {
	return 'churchweb_prepare_' . $id . wp_json_encode(
		array(
			Connector\current_identity(),
			Connector\VERSION,
			get_bloginfo( 'version' ),
			defined( 'GENERATEBLOCKS_VERSION' ) ? GENERATEBLOCKS_VERSION : null,
			defined( 'GENERATEBLOCKS_PRO_VERSION' ) ? GENERATEBLOCKS_PRO_VERSION : null,
		)
	);
}

/** Only add the sidebar to a saved draft containing a legacy section. */
function enqueue(): void {
	$post = $GLOBALS['post'] ?? null;
	if ( ! $post instanceof \WP_Post || 'post' !== get_current_screen()?->base || ! str_contains( $post->post_content, 'wp:generateblocks/' ) || ! available( $post ) ) {
		return;
	}
	$blocks   = PostDetails\locations( $post->post_content );
	$sections = is_wp_error( $blocks ) ? array() : LegacyBlocks\analyse( $blocks )['sections'];
	if ( ! $sections ) {
		return;
	}
	$config = array(
		'id'       => $post->ID,
		'kind'     => $post->post_type,
		'nonce'    => wp_create_nonce( editor_action( $post->ID ) ),
		'content'  => hash( 'sha256', $post->post_content ),
		'sections' => $sections,
	);
	$assets = plugins_url( 'assets/', dirname( __DIR__ ) . '/church-website-connector.php' );
	wp_enqueue_script( 'churchweb-validate', $assets . 'validate-draft-blocks.js', array( 'wp-blocks' ), Connector\VERSION, true );
	wp_enqueue_script( 'churchweb-convert', $assets . 'migrate-generateblocks.js', array( 'churchweb-validate' ), Connector\VERSION, true );
	wp_enqueue_script( 'churchweb-editor', $assets . 'editor-migration.js', array( 'churchweb-convert', 'wp-editor', 'wp-plugins', 'wp-element', 'wp-data', 'wp-components', 'wp-util' ), Connector\VERSION, true );
	wp_add_inline_script( 'churchweb-editor', 'window.churchWebDraft = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
}

/** Refuse stale, superseded or inaccessible handoffs. */
function stale(): \WP_Error {
	return RestTools\error( 'migration_expired', 'No matching current editor result. Check the account, permissions, locks and draft, then reopen it and prepare the section again.', 409 );
}

/**
 * Compare the exact retained candidate during preview and again at apply.
 *
 * @param array  $state Fresh draft.
 * @param array  $input Preview fields.
 * @param array  $section Current selection.
 * @param string $sources Current dependencies.
 */
function matches( array $state, array $input, array $section, string $sources ): bool {
	$saved = get_transient( key_name() );
	if ( isset( $saved['origin'] ) ) {
		$origin = Connector\CardMigration\original( $saved['page'] );
		if ( is_wp_error( $origin ) || $saved['origin'] !== $origin['stamp'] || 'draft approval' !== Connector\CardMigration\status()['status'] ) {
			return false;
		}
	}
	return isset( $saved['edit'] ) && $saved['expires'] > time() && available( $state['post'] )
		&& binding( $state, $section, $sources ) === $saved['binding']
		&& ! array_diff_key( $saved['edit'], $input )
		&& array_all( $saved['edit'], static fn( $value, $field ) => $input[ $field ] === $value );
}

/**
 * Read a single retained edit. Re-run the complete migration plan without staging it.
 *
 * @param array $input Exact draft and root.
 */
function result( $input ): array|\WP_Error {
	$saved = get_transient( key_name() );
	if ( ! isset( $saved['edit'] ) || $saved['expires'] <= time() || $input['block'] !== $saved['edit']['block'] || $input['section_id'] !== $saved['edit']['section_id'] ) {
		return stale();
	}
	$state = Connector\Editorial\state( $input, array( 'block', 'section_id', 'state_hash' ) );
	if ( is_wp_error( $state ) || $input['state_hash'] !== $state['review']['state_hash'] ) {
		return stale();
	}
	$plan = LegacyBlocks\plan( $state, $saved['edit'] );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	return array(
		'site_url'               => Connector\bound_site(),
		'post'                   => $state['review'],
		'section'                => $plan['review']['change']['section'],
		'edit'                   => $saved['edit'],
		'expires_gmt'            => gmdate( 'c', $saved['expires'] ),
		'visual_review_required' => true,
	);
}

/**
 * Issue a session-bound challenge or check a single editor-produced section.
 *
 * @param int   $id Draft ID.
 * @param array $data Decoded editor request.
 */
function prepare( int $id, array $data ): array|\WP_Error {
	$post = get_post( $id );
	if ( ! $id || ! $post || ! available( $post ) || ( $data['content'] ?? null ) !== hash( 'sha256', $post->post_content ) ) {
		return stale();
	}
	$target     = array(
		'site_url' => Connector\bound_site(),
		'kind'     => $post->post_type,
		'id'       => $id,
		'block'    => $data['block'] ?? null,
	);
	$assessment = LegacyBlocks\inspect( $target );
	if ( is_wp_error( $assessment ) ) {
		return $assessment;
	}
	$section = $assessment['section'];
	if ( $section['blockers'] ) {
		return stale();
	}
	$blocks = PostDetails\locations( $post->post_content );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$sources = LegacyBlocks\source_state( $blocks, $blocks[ $section['block'] ] );
	if ( is_wp_error( $sources ) ) {
		return $sources;
	}
	$state = PostTools\snapshot( $id, $post->post_type, true );
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$stamp = binding( $state, $section, $sources );
	if ( ! isset( $data['edit'] ) ) {
		$challenge = bin2hex( random_bytes( 32 ) );
		if ( ! set_transient(
			key_name(),
			array(
				'challenge' => $challenge,
				'expires'   => time() + 300,
			),
			300
		) ) {
			return stale();
		}
		return array(
			'assessment' => $assessment,
			'challenge'  => wp_create_nonce( $stamp . $challenge ),
		);
	}
	$pending = get_transient( key_name() );
	if ( ! isset( $pending['challenge'] ) || $pending['expires'] <= time() ) {
		return stale();
	}
	$edit   = $data['edit'];
	$fields = array( 'block', 'section_id', 'editor_sha256', 'editor_wordpress', 'markup' );
	if ( ! is_string( $data['challenge'] ?? null ) || ! wp_verify_nonce( $data['challenge'], $stamp . $pending['challenge'] )
		|| ! is_array( $edit ) || count( $edit ) !== count( $fields ) || array_diff( $fields, array_keys( $edit ) )
		|| $section['block'] !== $edit['block'] || $section['section_id'] !== $edit['section_id'] ) {
		return stale();
	}
	$plan = LegacyBlocks\plan( $state, $edit );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	if ( $sources !== $plan['review']['change']['dynamic_source_hash'] ) {
		return stale();
	}
	$edit['editor_receipt'] = bin2hex( random_bytes( 32 ) );
	$ttl                    = 15 * MINUTE_IN_SECONDS;
	$expires                = time() + $ttl;
	if ( ! set_transient(
		key_name(),
		array(
			'binding' => $stamp,
			'edit'    => $edit,
			'expires' => $expires,
		),
		$ttl
	) ) {
		return stale();
	}
	return array( 'expires' => gmdate( 'c', $expires ) );
}

/** Signed-in editor requests only. Preserve exact markup until structural validation. */
function handle(): void {
	$id = absint( $_POST['id'] ?? 0 );
	check_ajax_referer( editor_action( $id ), 'nonce' );
	// Preserve markup. Require a UTF-8 JSON object without raw control bytes before validating each field.
	$raw      = isset( $_POST['payload'] ) && is_string( $_POST['payload'] )
		? filter_var( wp_unslash( $_POST['payload'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A\{[^\x00-\x1F]*\}\z/u' ) ) )
		: false;
	$data     = is_string( $raw ) && strlen( $raw ) <= 4 * 65536 ? json_decode( $raw, true, 8 ) : null;
	$response = is_array( $data ) ? prepare( $id, $data ) : stale();
	if ( is_wp_error( $response ) ) {
		wp_send_json_error( $response->get_error_message() );
	}
	wp_send_json_success( $response );
}

add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\enqueue' );
add_action( 'wp_ajax_churchweb_prepare', __NAMESPACE__ . '\\handle' );
