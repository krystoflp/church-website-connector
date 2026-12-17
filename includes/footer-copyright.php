<?php
/**
 * Reviewed classic GeneratePress footer credits.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\FooterCopyright;

use ChurchWebsiteConnector as Connector;
use ChurchWebsiteConnector\DesignTools;
use ChurchWebsiteConnector\Elements;
use ChurchWebsiteConnector\PostTools;
use ChurchWebsiteConnector\RestTools as Review;
use ChurchWebsiteConnector\ScopedAbilities;

defined( 'ABSPATH' ) || exit;

const FIELD   = 'generate_copyright';
const KIND    = 'footer_copyright';
const HISTORY = 'church_connector_footer_recovery';

/**
 * Require site administration and theme customisation access.
 * Recheck mutable capabilities after hooks and token consumption.
 *
 * @phpstan-impure
 */
function permission(): true|\WP_Error {
	$access = PostTools\permission();
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	return Connector\is_bound() && current_user_can( 'manage_options' ) && current_user_can( 'edit_theme_options' ) && current_user_can( 'customize' )
		? true : Review\error( 'footer_permission', 'Use a bound site administrator with Customiser access.', 403 );
}

/**
 * Accept text and simple links without running shortcodes.
 *
 * @param string $source Exact raw credit.
 */
function describe( string $source ): ?array {
	if ( wp_check_invalid_utf8( $source ) !== $source || strlen( $source ) > 4096 || wp_kses_post( $source ) !== $source || preg_match( '/[\[\]\x00-\x08\x0b-\x1f]/', $source ) ) {
		return null;
	}
	$links = array();
	$plain = preg_replace_callback(
		'~<a href=(["\'])([^"\'<>\s]+)\1>([^<>]+)</a>~i',
		static function ( $parts ) use ( &$links ) {
			$url = html_entity_decode( $parts[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! preg_match( '~^(?:https?://[^/]+|/(?!/))~i', $url ) || preg_match( '/[\x00-\x20\x7f]/', $url )
				|| ( ! str_starts_with( $url, '/' ) && ( ! wp_parse_url( $url, PHP_URL_HOST ) || null !== wp_parse_url( $url, PHP_URL_USER ) ) ) || str_contains( $url, '\\' )
				|| str_contains( $url, '%copy%' ) || str_contains( $url, '%current_year%' )
				|| esc_url_raw( $url, array( 'https', 'http' ) ) !== $url || ! trim( $parts[3] ) ) {
				return '<invalid>';
			}
			$links[] = array(
				'label' => $parts[3],
				'href'  => $url,
			);
			return $parts[3];
		},
		$source
	);
	if ( null === $plain || str_contains( $plain, '<' ) || str_contains( $plain, '>' ) ) {
		return null;
	}
	preg_match_all( '/%[a-z_]+%/i', $plain, $tokens );
	if ( array_diff( $tokens[0], array( '%copy%', '%current_year%' ) ) ) {
		return null;
	}
	return array(
		'source'       => $source,
		'example_text' => html_entity_decode( str_replace( array( '%copy%', '%current_year%' ), array( '©', gmdate( 'Y' ) ), $plain ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
		'placeholders' => $tokens[0],
		'links'        => $links,
	);
}

/** Flag conditional replacements without claiming that their rules match every URL. */
function overrides(): array {
	global $wp_filter;
	$found = array();
	foreach ( $wp_filter[ FIELD ]->callbacks ?? array() as $callbacks ) {
		if ( array_diff_key( $callbacks, array( 'generate_apply_custom_copyright' => true ) ) ) {
			$found[] = 'An additional copyright filter may replace the credit.';
			break;
		}
	}
	if ( false === has_action( 'generate_footer', 'generate_construct_footer' ) || false === has_action( 'generate_credits', 'generate_add_footer_info' ) ) {
		$found[] = 'The standard footer or credit callback is missing.';
	}
	if ( post_type_exists( 'gp_elements' ) ) {
		$items = get_posts(
			array(
				'post_type'   => 'gp_elements',
				'post_status' => 'publish',
				'numberposts' => 100,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
		foreach ( $items as $post ) {
			$id = $post->ID;
			if ( 'site-footer' === get_post_meta( $id, '_generate_block_type', true )
				|| in_array( get_post_meta( $id, '_generate_hook', true ), array( 'generate_credits', 'generate_footer' ), true )
				|| get_post_meta( $id, '_generate_disable_footer', true ) || get_post_meta( $id, '_generate_hook_disable_site_footer', true ) ) {
				$found[] = current_user_can( 'edit_post', $id ) ? Elements\describe( $post ) : 'A restricted Element may affect this footer.';
			}
		}
		if ( count( $items ) >= 100 ) {
			$found[] = 'Element inspection incomplete.';
		}
	}
	if ( get_posts(
		array(
			'post_type'   => 'customize_changeset',
			'post_status' => array( 'draft', 'pending', 'future', 'auto-draft' ),
			'numberposts' => 1,
			'fields'      => 'ids',
			's'           => FIELD,
		)
	) ) {
		$found[] = 'Review the outstanding Customiser changeset first.';
	}
	return $found;
}

/** The physical row and other theme settings stay private. */
function snapshot(): array|\WP_Error {
	$access = permission();
	if ( is_wp_error( $access ) ) {
		return $access;
	}
	$theme   = wp_get_theme();
	$style   = get_stylesheet();
	$name    = 'theme_mods_' . $style;
	$context = array(
		'site_url'        => Connector\bound_site(),
		'stylesheet'      => $style,
		'parent'          => get_template(),
		'theme_version'   => ( $theme->parent() ? $theme->parent() : $theme )->get( 'Version' ),
		'premium_version' => defined( 'GP_PREMIUM_VERSION' ) ? GP_PREMIUM_VERSION : null,
		'module_active'   => function_exists( 'generate_apply_custom_copyright' ) && false !== has_filter( FIELD, 'generate_apply_custom_copyright' ),
		'can_update'      => false,
	);
	if ( 'generatepress' !== $context['parent'] || ! $context['module_active'] || ! str_starts_with( (string) $context['theme_version'], '3.6.' )
		|| ! str_starts_with( (string) $context['premium_version'], '2.5.' ) || get_option( 'stylesheet' ) !== $style ) {
		return array( 'public' => $context + array( 'reason' => 'Requires classic GeneratePress 3.6.x with the GP Premium 2.5.x Copyright module.' ) );
	}
	$bytes = Review\option_bytes( $name );
	$mods  = get_option( $name );
	if ( ! is_array( $mods ) || maybe_serialize( $mods ) !== $bytes || get_theme_mods() !== $mods ) {
		return Review\error( 'footer_storage', 'Theme settings are missing, filtered or stale. Check the Customiser.', 409 );
	}
	$source = array_key_exists( FIELD, $mods ) ? $mods[ FIELD ] : null;
	if ( ( array_key_exists( FIELD, $mods ) && ! is_string( $source ) ) || get_theme_mod( FIELD, false ) !== ( $source ?? false ) ) {
		return Review\error( 'footer_filtered', 'A filter or unsupported value controls this credit.', 409 );
	}
	$summary                       = describe( $source ?? '' );
	$context['current']            = array(
		'source'       => $source,
		'uses_default' => ! $source,
	) + ( $summary ?? array() );
	$context['possible_overrides'] = overrides();
	$context['verification']       = 'Stored setting only. Check signed-out pages for child-theme, filter and page-specific overrides.';
	$context['can_update']         = null !== $summary && ! $context['possible_overrides'];
	if ( ! $context['can_update'] ) {
		$context['reason'] = $summary ? 'Review possible overrides in the Customiser or Elements.' : 'Unsupported markup or shortcodes. Use the Customiser.';
	}
	$context['state_hash']  = DesignTools\fingerprint( array( Connector\current_identity(), $context, hash( 'sha256', $bytes ) ) );
	$last                   = get_option( HISTORY, array() )[0] ?? null;
	$restore                = is_array( $last ) && Connector\current_identity() === ( $last['site'] ?? null ) && ( $last['style'] ?? null ) === $style && hash( 'sha256', $bytes ) === ( $last['after'] ?? null ) && array_key_exists( 'before', $last );
	$context['can_restore'] = $restore && $context['can_update'];
	return array(
		'public' => $context,
		'name'   => $name,
		'mods'   => $mods,
		'bytes'  => $bytes,
		'last'   => $last,
	);
}

/**
 * Read only the public projection of the theme state.
 *
 * @param mixed $input Bound site request.
 */
function read( $input ): array|\WP_Error {
	$check = PostTools\check( $input, array() );
	$state = is_wp_error( $check ) ? $check : snapshot();
	return is_wp_error( $state ) ? $state : $state['public'];
}

/**
 * Build the same comparison at preview and approval.
 *
 * @param array $state Private snapshot.
 * @param array $request Requested change.
 */
function plan( array $state, array $request ): array|\WP_Error {
	$item = $state['public'];
	if ( ! $item['can_update'] || ( $request['state_hash'] ?? null ) !== $item['state_hash'] ) {
		return Review\error( 'footer_stale', 'Review the current footer and any overrides before editing.', 409 );
	}
	$action = $request['operation'] ?? '';
	$value  = match ( $action ) {
		'update' => $request['source'] ?? false,
		'reset' => null,
		'restore' => $item['can_restore'] ? $state['last']['before'] : false,
		default => false,
	};
	if ( ( 'update' !== $action && array_key_exists( 'source', $request ) ) || ( null !== $value && ! is_string( $value ) )
		|| $value === $item['current']['source'] || ( 'update' === $action && ! trim( (string) $value ) ) ) {
		return Review\error( 'footer_value', 'Supply changed text for update, or select reset or an available restore without source.' );
	}
	$after = describe( $value ?? '' );
	if ( ! $after || ( 'update' === $action && ( ! trim( $after['example_text'] ) || ( $item['current']['placeholders'] && $item['current']['placeholders'] !== $after['placeholders'] ) ) ) ) {
		return Review\error( 'footer_markup', 'Keep existing placeholders in order. Use plain text and simple HTTP(S) or root-relative links only. No shortcodes.' );
	}
	$after['source']       = $value;
	$after['uses_default'] = ! $value;
	return array(
		'site_url'   => $item['site_url'],
		'operation'  => $action,
		'state_hash' => $item['state_hash'],
		'before'     => $item['current'],
		'after'      => $after,
		'impact'     => 'Site-wide. Review exact source, destinations and separators. Reset restores the theme default. Examples do not run shortcodes.',
	);
}

/**
 * Retain a site-bound, single-use comparison.
 *
 * @param mixed $input Proposed footer edit.
 */
function preview( $input ): array|\WP_Error {
	$check = PostTools\check( $input, array( 'state_hash', 'operation', 'source' ) );
	$state = is_wp_error( $check ) ? $check : snapshot();
	if ( is_wp_error( $state ) ) {
		return $state;
	}
	$plan = plan( $state, $input );
	if ( is_wp_error( $plan ) ) {
		return $plan;
	}
	$saved = Review\save_preview(
		array(
			'kind'       => KIND,
			'id'         => get_current_blog_id(),
			'operation'  => $plan['operation'],
			'changes'    => array( FIELD => $plan['after']['source'] ),
			'state_hash' => $plan['state_hash'],
			'review'     => DesignTools\fingerprint( $plan ),
		)
	);
	return is_wp_error( $saved ) ? $saved : $saved + $plan;
}

/**
 * Preserve native hooks and condition the core write on the exact shared row.
 *
 * @param array       $state Reviewed snapshot.
 * @param string|null $value Approved text or removal.
 */
function write( array $state, ?string $value ): ?string {
	global $wpdb;
	$mods = $state['mods'];
	if ( null === $value ) {
		unset( $mods[ FIELD ] );
	} else {
		$mods[ FIELD ] = $value;
	}
	$name     = $state['name'];
	$expected = maybe_serialize( $mods );
	$changed  = false;
	$actor    = get_current_user_id();
	$stack    = $GLOBALS['wp_current_filter'] ?? array();
	$stack[]  = 'query';
	$guard    = static function ( $sql ) use ( $wpdb, $name, $expected, $state, $actor, $stack, &$changed ) {
		if ( ! is_string( $sql ) || ! preg_match( '/^\s*(?:UPDATE|INSERT|DELETE|REPLACE)\s/i', $sql ) ) {
			return $sql;
		}
		// Leave nested writes by independent WordPress hooks alone. Guard the
		// direct theme save, including an unexpected fallback to add_option().
		if ( $GLOBALS['wp_current_filter'] !== $stack || ! str_contains( $sql, $wpdb->options ) ) {
			return $sql;
		}
		if ( get_current_user_id() !== $actor || get_stylesheet() !== $state['public']['stylesheet'] || true !== permission() ) {
			return '';
		}
		$prefix = $wpdb->remove_placeholder_escape( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = %s", $expected ) );
		$where  = $wpdb->remove_placeholder_escape( $wpdb->prepare( ' WHERE `option_name` = %s', $name ) );
		if ( $changed || ! str_starts_with( $sql, $prefix ) || ! str_ends_with( $sql, $where ) || ! in_array( substr( $sql, strlen( $prefix ), -strlen( $where ) ), array( '', ", `autoload` = 'auto'", ", `autoload` = 'auto-on'", ", `autoload` = 'auto-off'" ), true ) ) {
			return '';
		}
		$changed = true;
		return $sql . $wpdb->remove_placeholder_escape( $wpdb->prepare( ' AND HEX(option_value) = HEX(%s)', $state['bytes'] ) );
	};
	add_filter( 'query', $guard, PHP_INT_MAX );
	try {
		if ( null === $value && $mods ) {
			remove_theme_mod( FIELD );
		} elseif ( null === $value ) {
			// Removing the last key through core also deletes a legacy option. Keep the empty map.
			update_option( $name, array() );
		} else {
			set_theme_mod( FIELD, $value );
		}
	} finally {
		remove_filter( 'query', $guard, PHP_INT_MAX );
	}
	return $changed && Review\option_bytes( $name ) === $expected && get_option( $name ) === $mods ? hash( 'sha256', $expected ) : null;
}

/**
 * Claim a footer review and recheck it after claim.
 *
 * @param mixed $input Review token and approval.
 * @param bool  $apply Whether to save.
 */
function finish( $input, bool $apply ): array|\WP_Error {
	$check = PostTools\check( $input, $apply ? array( 'preview_token', 'approved' ) : array( 'preview_token' ) );
	if ( is_wp_error( $check ) || true !== permission() || ( $apply && true !== ( $input['approved'] ?? null ) ) ) {
		return Review\error( 'footer_approval', 'Check the site, account and explicit approval.', 403 );
	}
	$saved = Review\load_preview( $input['preview_token'] ?? null );
	if ( is_wp_error( $saved ) || KIND !== $saved['kind'] || get_current_blog_id() !== $saved['id'] ) {
		return Review\error( 'footer_token', 'Use a current footer preview for this account and website.', 409 );
	}
	$lock = Review\lock_item( KIND, $saved['id'] );
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	try {
		if ( ! Review\consume_preview( $saved ) ) {
			return Review\error( 'footer_token', 'The preview was replaced or consumed.', 409 );
		}
		if ( ! $apply ) {
			return array( 'discarded' => true );
		}
		$state = snapshot();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$request = array(
			'operation'  => $saved['operation'],
			'state_hash' => $saved['state_hash'],
		);
		if ( 'update' === $saved['operation'] ) {
			$request['source'] = $saved['changes'][ FIELD ] ?? false;
		}
		$plan = plan( $state, $request );
		if ( is_wp_error( $plan ) || DesignTools\fingerprint( $plan ) !== $saved['review'] || $saved['expires'] <= time()
			|| get_current_user_id() !== $saved['owner'] || ! Review\preview_site_matches( $saved ) || true !== permission() ) {
			return Review\error( 'footer_stale', 'The approved change is stale. Read the footer again.', 409 );
		}
		$digest = write( $state, $plan['after']['source'] );
		if ( null === $digest ) {
			return Review\error( 'footer_conflict', 'Could not verify the exact save. Read the footer again before retrying.', 409 );
		}
		$recovery = Review\append_audit(
			HISTORY,
			array(
				'site'   => $saved['site'],
				'style'  => $state['public']['stylesheet'],
				'before' => $plan['before']['source'],
				'after'  => $digest,
			),
			1
		);
		Review\audit( $saved, 'saved' );
		return array(
			'saved'             => true,
			'recovery_recorded' => $recovery,
			'public_verified'   => false,
			'next'              => 'Read the footer in a fresh request. Refresh affected page caches and check signed-out pages and links. The Connector did not request a purge.',
		) + $plan;
	} finally {
		Review\conditional_delete( $lock[0], $lock[1] );
	}
}

/**
 * Save the approved credit.
 *
 * @param mixed $input Approval request.
 */
function apply( $input ): array|\WP_Error {
	return finish( $input, true );
}

/**
 * Retire the pending credit change.
 *
 * @param mixed $input Discard request.
 */
function discard( $input ): array|\WP_Error {
	return finish( $input, false );
}

/** Offer only the four scoped operations through the enabled bridge. */
function register(): void {
	if ( ! Connector\feature_enabled( 'rest_tools' ) || ! Connector\feature_enabled( 'generatepress_bridge' ) ) {
		return;
	}
	$hash  = array(
		'type'    => 'string',
		'pattern' => '^[a-f0-9]{64}$',
	);
	$token = array( 'preview_token' => $hash );
	$tools = array(
		'get-footer-copyright'            => array( 'Read footer copyright', 'Inspect the classic GeneratePress credit, state hash, links and possible overrides. Verify public HTML separately.', 'read', array() ),
		'preview-footer-copyright-update' => array(
			'Preview footer copyright',
			'Review the site-wide change. For update supply complete source retaining placeholders and unrelated links. Reset returns to theme defaults. Restore recovers the last saved value. Show the exact diff for approval.',
			'preview',
			array(
				'state_hash' => $hash,
				'operation'  => array(
					'type' => 'string',
					'enum' => array( 'update', 'reset', 'restore' ),
				),
			),
			array(
				'source' => array(
					'type'      => 'string',
					'maxLength' => 4096,
				),
			),
		),
		'apply-footer-copyright-update'   => array(
			'Apply footer copyright',
			'Apply the exact approved footer preview once, then reread and verify public pages.',
			'apply',
			$token + array(
				'approved' => array(
					'type' => 'boolean',
					'enum' => array( true ),
				),
			),
		),
		'discard-footer-copyright-update' => array( 'Discard footer copyright preview', 'Cancel your pending footer review.', 'discard', $token ),
	);
	ScopedAbilities\register( $tools, __NAMESPACE__, __NAMESPACE__ . '\\permission' );
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register' );
