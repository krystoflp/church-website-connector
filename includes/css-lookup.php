<?php
/**
 * Inspect two saved CSS sources without rendering or updating the theme.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\CssLookup;

use ChurchWebsiteConnector as Connector;

defined( 'ABSPATH' ) || exit;

const LIMIT_BYTES = 262144;

/** Read a regular file in the active child directory only. */
function child_css(): ?string {
	if ( get_stylesheet() === get_template() ) {
		return null;
	}
	$directory = realpath( get_stylesheet_directory() );
	if ( false === $directory ) {
		return null;
	}
	$file = $directory . '/style.css';
	if ( realpath( $file ) !== $file || ! is_file( $file ) || ! is_readable( $file ) ) {
		return null;
	}
	try {
		$stream = new \SplFileObject( $file, 'rb' );
		$size   = $stream->getSize();
		if ( $size > LIMIT_BYTES ) {
			return null;
		}
		$text = $stream->fread( LIMIT_BYTES + 1 );
		return false !== $text && strlen( $text ) === $size ? $text : null;
	} catch ( \RuntimeException ) {
		return null;
	}
}

/** Avoid the Customiser helper's theme-mod cache write and preview filters. */
function published_css(): ?string {
	global $wpdb;
	$slug = sanitize_title( get_stylesheet() );
	if ( '' === $slug ) {
		return null;
	}
	$query = new \WP_Query();
	// Keep the bounded projection private to this uncached query.
	$fields = static function ( string $columns, \WP_Query $current ) use ( $query, $wpdb ): string {
		if ( $query !== $current ) {
			return $columns;
		}
		return "{$wpdb->posts}.ID, LEFT(BINARY {$wpdb->posts}.post_content, " . ( LIMIT_BYTES + 1 ) . ') AS lookup_css';
	};
	add_filter( 'posts_fields', $fields, 10, 2 );
	try {
		$rows = $query->query(
			array(
				'post_type'              => 'custom_css',
				'post_status'            => 'publish',
				'name'                   => $slug,
				'posts_per_page'         => 2,
				'no_found_rows'          => true,
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( '' !== $wpdb->last_error || count( $rows ) > 1 ) {
			return null;
		}
		return $rows ? ( $rows[0]->lookup_css ?? null ) : '';
	} finally {
		remove_filter( 'posts_fields', $fields );
	}
}

/**
 * Mask non-selector text without changing byte offsets. Reject ambiguous escapes.
 *
 * @param string $css Original stylesheet.
 */
function mask_css( string $css ): ?string {
	$mask   = $css;
	$length = strlen( $css );
	for ( $i = 0; $i < $length; ++$i ) {
		$char = $css[ $i ];
		if ( '/' === $char && '*' === ( $css[ $i + 1 ] ?? '' ) ) {
			$end = strpos( $css, '*/', $i + 2 );
			if ( false === $end ) {
				return null;
			}
			++$end;
		} elseif ( '"' === $char || "'" === $char ) {
			$end = $i + 1;
			while ( $end < $length && $css[ $end ] !== $char ) {
				$end += '\\' === $css[ $end ] ? 2 : 1;
			}
			if ( $end >= $length ) {
				return null;
			}
		} elseif ( '\\' === $char ) {
			return null;
		} else {
			continue;
		}
		while ( $i <= $end ) {
			$mask[ $i++ ] = ' ';
		}
		--$i;
	}
	return $mask;
}

/**
 * Match class tokens only in rule selectors. Keep group conditions separate.
 *
 * @param string|null $css Complete source or null on read failure.
 * @param string      $selector Validated single class.
 */
function inspect( ?string $css, string $selector ): array {
	$unknown = array( 'status' => 'unavailable' );
	if ( null === $css || strlen( $css ) > LIMIT_BYTES || ! preg_match( '//u', $css ) || str_contains( $css, "\0" ) ) {
		return $unknown;
	}
	$mask = mask_css( $css );
	if ( null === $mask ) {
		return $unknown;
	}
	$pattern = '~' . preg_quote( $selector, '~' ) . '(?![-_a-zA-Z0-9\x80-\xff])~';
	$rules   = array();
	$groups  = array();
	$pairs   = array();
	$start   = 0;
	$rule    = null;
	$bytes   = 0;
	$length  = strlen( $mask );
	for ( $i = 0; $i < $length; ++$i ) {
		$char = $mask[ $i ];
		if ( '(' === $char || '[' === $char ) {
			if ( count( $pairs ) >= 32 ) {
				return $unknown;
			}
			$pairs[] = '(' === $char ? ')' : ']';
		} elseif ( ')' === $char || ']' === $char ) {
			if ( array_pop( $pairs ) !== $char ) {
				return $unknown;
			}
		} elseif ( $pairs ) {
			continue;
		} elseif ( '{' === $char ) {
			$offset = $start + strspn( $mask, " \t\r\n\f", $start );
			$head   = trim( substr( $mask, $start, $i - $start ) );
			if ( '' === $head || null !== $rule || count( $groups ) >= 16 ) {
				return $unknown;
			}
			if ( '@' === $head[0] ) {
				$groups[] = trim( substr( $css, $offset, $i - $offset ) );
			} else {
				$rule = preg_match( $pattern, $head ) ? $offset : -1;
			}
			$start = $i + 1;
		} elseif ( '}' === $char ) {
			if ( null === $rule ) {
				if ( ! $groups || '' !== trim( substr( $mask, $start, $i - $start ) ) ) {
					return $unknown;
				}
				array_pop( $groups );
			} elseif ( $rule >= 0 ) {
				$body   = substr( $css, $rule, $i - $rule + 1 );
				$bytes += strlen( $body ) + strlen( implode( '', $groups ) );
				if ( $bytes > 16384 || count( $rules ) >= 20 ) {
					return $unknown;
				}
				$rules[] = array(
					'conditions' => $groups,
					'rule'       => $body,
				);
			}
			$rule  = null;
			$start = $i + 1;
		} elseif ( ';' === $char && null === $rule ) {
			$start = $i + 1;
		}
	}
	if ( $pairs || $groups || null !== $rule || '' !== trim( substr( $mask, $start ) ) ) {
		return $unknown;
	}
	return array(
		'status' => $rules ? 'found' : 'absent',
		'rules'  => $rules,
	);
}

/**
 * Report the installed headers independently of any public asset version.
 *
 * @param string $slug WordPress theme directory name.
 */
function theme_headers( string $slug ): ?array {
	$theme = wp_get_theme( $slug );
	if ( ! $theme->exists() ) {
		return null;
	}
	$name    = sanitize_text_field( (string) $theme->get( 'Name' ) );
	$version = sanitize_text_field( (string) $theme->get( 'Version' ) );
	return array(
		'name'    => '' === $name ? null : $name,
		'version' => '' === $version ? null : $version,
	);
}

/**
 * Read one unambiguous ver parameter on the exact child stylesheet link.
 *
 * @param string $html Bounded homepage response.
 */
function link_version( string $html ): ?string {
	$target = wp_parse_url( get_stylesheet_directory_uri() . '/style.css' );
	$host   = wp_parse_url( Connector\bound_site(), PHP_URL_HOST );
	if ( ! is_array( $target ) || ( $target['host'] ?? null ) !== $host || empty( $target['path'] ) ) {
		return null;
	}
	$tags    = new \WP_HTML_Tag_Processor( $html );
	$version = null;
	while ( $tags->next_tag() ) {
		if ( 'BASE' === $tags->get_tag() ) {
			return null;
		}
		if ( 'LINK' !== $tags->get_tag() || 'stylesheet' !== strtolower( trim( (string) $tags->get_attribute( 'rel' ) ) ) ) {
			continue;
		}
		$href = trim( (string) $tags->get_attribute( 'href' ) );
		if ( ! str_starts_with( $href, '/' ) && ! str_starts_with( $href, 'https://' ) ) {
			continue;
		}
		$url = wp_parse_url( $href );
		if ( ! is_array( $url ) || ( $url['host'] ?? $host ) !== $host || isset( $url['user'] ) || 443 !== ( $url['port'] ?? 443 )
			|| rawurldecode( $url['path'] ?? '' ) !== rawurldecode( $target['path'] ) ) {
			continue;
		}
		$value = null;
		foreach ( explode( '&', $url['query'] ?? '' ) as $part ) {
			$pair = explode( '=', $part, 2 );
			if ( 'ver' !== rawurldecode( $pair[0] ) ) {
				continue;
			}
			if ( null !== $value ) {
				return null;
			}
			$value = rawurldecode( $pair[1] ?? '' );
		}
		if ( null === $value || ! preg_match( '/\A[A-Za-z0-9._~-]{1,128}\z/', $value ) || ( null !== $version && $version !== $value ) ) {
			return null;
		}
		$version = $value;
	}
	return $version;
}

/** Fetch only the bound homepage, signed out, without redirects or asset requests. */
function public_version(): ?string {
	$response = wp_safe_remote_get(
		Connector\bound_site() . '/',
		array(
			'timeout'             => 4,
			'redirection'         => 0,
			'limit_response_size' => 524289,
			'headers'             => array( 'Accept-Encoding' => 'identity' ),
			'decompress'          => false,
		)
	);
	if ( 200 !== wp_remote_retrieve_response_code( $response ) || wp_remote_retrieve_header( $response, 'content-encoding' ) ) {
		return null;
	}
	$html = wp_remote_retrieve_body( $response );
	return strlen( $html ) <= 524288 ? link_version( $html ) : null;
}

/** Require an administrator on the bound website. */
function allowed(): bool {
	return true === Connector\status_permission() && Connector\is_bound();
}

/**
 * Check the input again for direct calls.
 *
 * @param array $input Single class selector.
 */
function read( array $input ): array|\WP_Error {
	if ( ! allowed() ) {
		return new \WP_Error( 'css_forbidden', 'A bound administrator connection is required.' );
	}
	$selector = $input['selector'] ?? null;
	if ( 1 !== count( $input ) || ! is_string( $selector ) || ! preg_match( '/^\.[a-zA-Z_][a-zA-Z0-9_-]{0,126}$/D', $selector ) ) {
		return new \WP_Error( 'css_selector', 'Supply one simple class such as .stretch-link.' );
	}
	$child = get_stylesheet() !== get_template();
	return array(
		'child_theme'        => $child ? theme_headers( get_stylesheet() ) : null,
		'parent_theme'       => $child ? theme_headers( get_template() ) : null,
		'stylesheet_version' => $child ? public_version() : null,
		'child_stylesheet'   => inspect( child_css(), $selector ),
		'additional_css'     => inspect( published_css(), $selector ),
	);
}

/** Register a read-only class lookup. */
function register_ability(): void {
	if ( ! function_exists( 'wp_register_ability' ) || ! Connector\is_bound() ) {
		return;
	}

	wp_register_ability(
		'church-connector/lookup-css-selector',
		array(
			'label'               => 'Look up a CSS class',
			'description'         => 'Check a simple class such as .stretch-link in active child style.css and saved published Additional CSS. Include installed child and parent names and versions. With a child theme, read the signed-out bound homepage once for its stylesheet ver. Null or unavailable means inconclusive. Requires an administrator.',
			'category'            => 'church-connector',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'selector' => array(
						'type'      => 'string',
						'maxLength' => 128,
					),
				),
				'required'             => array( 'selector' ),
				'additionalProperties' => false,
			),
			'permission_callback' => __NAMESPACE__ . '\\allowed',
			'execute_callback'    => __NAMESPACE__ . '\\read',
			'meta'                => array(
				'show_in_rest' => false,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array(
					'readonly'    => true,
					'destructive' => false,
				),
			),
		)
	);
}

add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_ability' );
