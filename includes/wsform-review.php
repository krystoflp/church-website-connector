<?php
/**
 * Private, bounded review of saved WS Form decisions.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);
namespace ChurchWebsiteConnector\Integrations\Forms;

use ChurchWebsiteConnector\Integrations as I;

defined( 'ABSPATH' ) || exit;

/**
 * Reject coerced identifiers.
 *
 * @param mixed $id Native row or reference.
 */
function review_id( mixed $id ): int {
	return ( is_int( $id ) || is_string( $id ) ) && (int) $id > 0 && (string) (int) $id === (string) $id ? (int) $id : 0;
}

/** Read published styles without native default creation or cleanup. */
function style_catalogue(): array {
	if ( ! class_exists( '\WS_Form_Style' ) || ! in_array( 'db_read_all', get_class_methods( '\WS_Form_Style' ), true ) || ! \WS_Form_Common::can_user( 'read_form_style' ) ) {
		return array();
	}
	$rows = ( new \WS_Form_Style() )->db_read_all( '', "status = 'publish'", 'id ASC', 101 );
	if ( ! is_array( $rows ) || count( $rows ) > 100 ) {
		return array();
	}
	$styles = array();
	foreach ( $rows as $row ) {
		if ( empty( $row['id'] ) || empty( $row['published_checksum'] ) || ! isset( $row['default'], $row['label'] ) ) {
			return array();
		}
		$key = empty( $row['default'] ) ? (int) $row['id'] : 0;
		if ( isset( $styles[ $key ] ) ) {
			return array();
		}
		$styles[ $key ] = array(
			'style_id' => $key,
			'name'     => sanitize_text_field( $row['label'] ),
			'revision' => I\fingerprint( array( $row['id'], $row['published_checksum'] ) ),
		);
	}
	return $styles;
}

/**
 * Preserve native any-role and any-capability lists for each level.
 *
 * @param array  $meta Object metadata.
 * @param string $prefix Native object type.
 * @param array  $issues Unresolved settings.
 */
function access_rules( array $meta, string $prefix, array &$issues ): array {
	$access = array(
		'status'       => $meta[ 'form' === $prefix ? 'user_limit_logged_in' : $prefix . '_user_status' ] ?? '',
		'roles'        => $meta[ $prefix . '_user_roles' ] ?? array(),
		'capabilities' => $meta[ $prefix . '_user_capabilities' ] ?? array(),
	);
	if ( ! in_array( $access['status'], array( '', 'on', 'out', 'role_capability' ), true ) ) {
		$issues[]         = 'Unknown login restriction';
		$access['status'] = 'unknown';
	}
	foreach ( array( 'roles', 'capabilities' ) as $key ) {
		if ( '' === $access[ $key ] ) {
			$access[ $key ] = array();
		}
		if ( ! is_array( $access[ $key ] ) || ! array_is_list( $access[ $key ] ) || array_filter( $access[ $key ], static fn( $v )=> ! is_string( $v ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $v ) ) ) {
			$issues[]       = 'Invalid access list';
			$access[ $key ] = array();
		}
	}
	if ( 'role_capability' === $access['status'] && ! $access['roles'] && ! $access['capabilities'] ) {
		$issues[] = 'Empty role and capability restriction';
	}
	return $access;
}

/**
 * Selecting a native field adds these defaults even on validity effects.
 * Reject variable expressions, multiple values and unknown properties.
 *
 * @param mixed $node Comparison or effect.
 * @param array $keys Supported properties.
 */
function single_field_node( mixed $node, array $keys ): bool {
	return is_array( $node )
		&& ( ! array_key_exists( 'variable', $node ) || '' === $node['variable'] )
		&& ( ! array_key_exists( 'multiple', $node ) || false === $node['multiple'] )
		&& in_array( $node['object_row_id'] ?? '', array( '', 0, '0' ), true )
		&& ! array_diff( array_keys( $node ), array_merge( $keys, array( 'variable', 'multiple', 'object_row_id' ) ) );
}

/**
 * Return only allowlisted operations and references. Never return rule literals.
 *
 * @param array $form Native snapshot.
 */
function inspect_logic( array $form ): array {
	$meta    = $form['meta'];
	$fields  = nodes( $form, 'field' );
	$issues  = array();
	$rules   = array();
	$actions = array();
	$access  = access_rules( $meta, 'form', $issues );
	foreach ( array(
		'tab'     => 'group',
		'section' => 'section',
		'field'   => 'field',
	) as $kind => $prefix ) {
		foreach ( nodes( $form, $kind ) as $node_id => $node ) {
			$restrictions = access_rules( $node['meta'] ?? array(), $prefix, $issues );
			if ( '' !== $restrictions['status'] ) {
				$access['children'][ $kind ][ $node_id ] = $restrictions;
			}
		}
	}
	foreach ( array( 'action', 'conditional' ) as $key ) {
		$groups = $meta[ $key ]['groups'] ?? null;
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) || ! $groups ) {
			$issues[] = "Unreadable $key groups";
			continue;
		}
		foreach ( $groups as $group ) {
			if ( ! is_array( $group['rows'] ?? null ) || ! array_is_list( $group['rows'] ) ) {
				$issues[] = "Unreadable $key group";
				continue;
			}
			foreach ( $group['rows'] as $row ) {
				$id   = review_id( $row['id'] ?? null );
				$json = $row['data'][1] ?? null;
				$data = is_string( $json ) ? json_decode( $json, true ) : null;
				if ( ! $id || ! is_array( $data ) || ! $data || ! in_array( $group['disabled'] ?? '', array( '', 'on', false, true ), true ) || ! in_array( $row['disabled'] ?? '', array( '', 'on', false, true ), true ) ) {
					$issues[] = "Invalid $key row $id";
					continue;
				}
				$enabled = empty( $group['disabled'] ) && empty( $row['disabled'] );
				if ( 'action' === $key ) {
					$type = $data['id'] ?? '';
					if ( isset( $actions[ $id ] ) || ! in_array( $type, array( 'email', 'message', 'database' ), true ) ) {
						$issues[] = "Duplicate or unsupported action $id";
						$type     = 'external_or_unknown';
					}
					if ( ! is_array( $data['meta'] ?? null ) || ! is_array( $data['events'] ?? array() ) || ! array_is_list( $data['events'] ?? array() ) || array_filter( $data['events'] ?? array(), static fn( $event ) => ! in_array( $event, array( 'submit', 'save' ), true ) ) ) {
						$issues[] = "Invalid action settings $id";
					}
					if ( 'email' === $type && empty( $data['meta']['action_email_to'] ) ) {
						$issues[] = "Missing mail destination $id";
					}
					if ( ! empty( $data['meta']['action_email_to_rr'] ) ) {
						$issues[] = "Round robin action $id";
					}
					$actions[ $id ] = array(
						'events'  => is_array( $data['events'] ?? null ) ? array_values( array_filter( $data['events'], static fn( $event ) => in_array( $event, array( 'submit', 'save' ), true ) ) ) : array(),
						'type'    => $type,
						'enabled' => $enabled,
					);
					if ( 'email' === $type ) {
						$destinations = $data['meta']['action_email_to'] ?? array();
						$reply        = $data['meta']['action_email_reply_to_email'] ?? '';
						foreach ( (array) $destinations as $destination ) {
							$to = $destination['action_email_email'] ?? '';
							if ( ! valid_address( $to, $fields ) || ! is_array( $destinations ) || ! array_is_list( $destinations ) ) {
								$issues[] = "Invalid To for action $id";
							} elseif ( str_starts_with( $to, '#field(' ) ) {
								if ( 1 !== count( $destinations ) ) {
									$issues[] = "Mixed To for action $id";
								}
								$actions[ $id ]['to_field'] = (int) substr( $to, 7 );
							}
						}
						if ( '' !== $reply && ! valid_address( $reply, $fields ) ) {
							$issues[] = "Invalid Reply-To for action $id";
						} elseif ( str_starts_with( $reply, '#field(' ) ) {
							$actions[ $id ]['reply_to_field'] = (int) substr( $reply, 7 );
						}
					}
					continue;
				}
				if ( isset( $rules[ $id ] ) || array_diff( array_keys( $data ), array( 'if', 'then', 'else' ) ) || empty( $data['if'] ) || ! is_array( $data['if'] ) || ! array_is_list( $data['if'] ) ) {
					$issues[] = "Invalid rule $id";
					continue;
				}
				$issue_count = count( $issues );
				$rule        = array(
					'enabled' => $enabled,
					'if'      => array(),
					'then'    => array(),
					'else'    => array(),
				);
				foreach ( $data['if'] as $set ) {
					if ( ! is_array( $set['conditions'] ?? null ) || ! array_is_list( $set['conditions'] ) || ! $set['conditions'] || ! in_array( $set['logic_previous'] ?? '', array( '||', '&&' ), true ) || array_diff( array_keys( $set ), array( 'logic_previous', 'conditions' ) ) ) {
						$issues[] = "Unsupported group in rule $id";
						continue;
					}
					$tests = array();
					foreach ( $set['conditions'] as $test ) {
						$left  = review_id( $test['object_id'] ?? null );
						$right = review_id( $test['value'] ?? null );
						if ( 'field' !== ( $test['object'] ?? null ) || ! isset( $fields[ $left ], $fields[ $right ] ) || (string) $right !== (string) $test['value'] || ! in_array( $test['logic'] ?? '', array( 'field_match', 'field_match_not' ), true ) || ! in_array( $test['logic_previous'] ?? '', array( '||', '&&' ), true ) || ! is_bool( $test['case_sensitive'] ?? null ) || ! single_field_node( $test, array( 'id', 'logic', 'logic_previous', 'object', 'object_id', 'value', 'case_sensitive' ) ) ) {
							$issues[] = "Unsupported comparison or field in rule $id";
							continue;
						}
						$tests[] = array(
							'field'          => $left,
							'compare'        => $test['logic'],
							'other_field'    => $right,
							'case_sensitive' => $test['case_sensitive'],
							'join'           => $test['logic_previous'],
						);
					}
					$rule['if'][] = array(
						'join'       => $set['logic_previous'],
						'conditions' => $tests,
					);
				}
				foreach ( array( 'then', 'else' ) as $branch ) {
					if ( ! is_array( $data[ $branch ] ?? null ) || ! array_is_list( $data[ $branch ] ) ) {
						$issues[] = "Missing $branch in rule $id";
						continue;
					}
					foreach ( $data[ $branch ] as $effect ) {
						$ref = review_id( $effect['object_id'] ?? null );
						$op  = $effect['action'] ?? '';
						if ( ! single_field_node( $effect, array( 'object', 'object_id', 'action', 'id', 'value' ) ) ) {
									$issues[] = "Unknown $branch effect in rule $id";
							continue;
						}
						if ( 'field' === ( $effect['object'] ?? '' ) && isset( $fields[ $ref ] ) && 'set_custom_validity' === $op && is_string( $effect['value'] ?? null ) ) {
							$rule[ $branch ][] = array(
								'field'    => $ref,
								'validity' => '' === $effect['value'] ? 'reset' : 'invalid',
							);
						} elseif ( 'action' === ( $effect['object'] ?? '' ) && isset( $actions[ $ref ] ) && in_array( $op, array( 'action_run', 'action_run_on_submit', 'action_run_on_save', 'action_do_not_run_on_submit', 'action_do_not_run_on_save' ), true ) ) {
											$rule[ $branch ][] = array(
												'action_id' => $ref,
												'operation' => $op,
											) + $actions[ $ref ];
						} else {
							$issues[] = "Unsupported $branch effect or unresolved target in rule $id";
						}
					}
				}
				$rule['complete'] = count( $issues ) === $issue_count;
				$rules[ $id ]     = $rule;
			}
		}
	}
	return array(
		'access'                 => $access,
		'rules'                  => $rules,
		'actions'                => $actions,
		'requires_native_review' => array_values( array_unique( $issues ) ),
	);
}

/**
 * Site-keyed comparison values keep private destinations out of exported baselines.
 *
 * @param array $form Native snapshot.
 */
function review_snapshot( array $form ): array {
	$view     = inspect_logic( $form );
	$meta     = $form['meta'];
	$settings = $meta;
	unset( $settings['tab_index'], $settings['breakpoint'] );
	$parts = array(
		'access'     => $view['access'],
		'validation' => $form['groups'],
		'conditions' => $meta['conditional'] ?? null,
		'routing'    => $meta['action'] ?? null,
		'spam'       => array_intersect_key( $meta, array_flip( SPAM_KEYS ) ),
		'style'      => array( $meta['style_id'] ?? 0, style_catalogue()[ (int) ( $meta['style_id'] ?? 0 ) ] ?? null ),
		'settings'   => $settings,
	);
	foreach ( action_rows( $meta ) as [,, $row, $action] ) {
		if ( 'database' === ( $action['id'] ?? '' ) ) {
			$parts['storage'][] = $row;
		}
		if ( 'email' === ( $action['id'] ?? '' ) ) {
			$parts['recipients'][] = array_intersect_key( (array) ( $action['meta'] ?? array() ), array_flip( array( 'action_email_to', 'action_email_cc', 'action_email_bcc' ) ) );
		}
	}
	foreach ( $parts as $key => $value ) {
		$view['fingerprints'][ $key ] = hash_hmac( 'sha256', I\fingerprint( array( get_current_blog_id(), $form['id'] ?? 0, $key, $value ) ), wp_salt( 'auth' ) );
	}
	return $view;
}

/**
 * Private snapshot and readiness evidence for a single form.
 *
 * @param array $item Authorised form read.
 */
function form_review( array $item ): array {
	$form      = $item['state'];
	$draft     = review_snapshot( $form );
	$published = $item['published_copy'] ?? array();
	$live      = null !== publication_hash( $published ) ? review_snapshot( $published ) : null;
	$audit     = $item['data']['audit'];
	$checks    = array_fill_keys( array( 'backup', 'restore', 'rollback', 'submission', 'receipt', 'visual_accessibility', 'keyboard', 'external_actions' ), 'unverified' );
	foreach ( array( 'spam', 'notification', 'confirmation', 'retention', 'test_destinations' ) as $key ) {
		$checks[ $key ] = match ( $audit[ $key ] ?? 'unknown' ) {
			'verified' => 'passed',
			'warning' => 'warning',
			default => 'unverified',
		};
	}
	$checks['storage']               = array_filter( $draft['actions'], static fn( $action ) => 'database' === $action['type'] && $action['enabled'] ) ? 'passed' : 'warning';
	$checks['validation']            = $draft['requires_native_review'] ? 'blocked' : 'unverified';
	$checks['access_and_conditions'] = $draft['requires_native_review'] || ! empty( $live['requires_native_review'] ) ? 'blocked' : 'passed';
	$checks['publication']           = 'publish' !== $form['status'] ? ( empty( $published ) ? 'warning' : 'blocked' ) : ( ! $live ? 'blocked' : ( $audit['pending'] ? 'warning' : 'passed' ) );
	$checks['autocomplete']          = empty( $audit['autocomplete'] ) ? 'unverified' : ( in_array( 'warning', $audit['autocomplete'], true ) ? 'warning' : 'passed' );
	$checks['fields']                = 'unverified';
	$required                        = array();
	$missing                         = array();
	foreach ( nodes( $form, 'field' ) as $id => $field ) {
		if ( ! empty( $field['meta']['required'] ) ) {
			$required[] = $id;
		}
		if ( ! isset( HINTS[ $field['type'] ] ) ) {
			continue;
		}
		if ( '' === trim( $field['label'] ?? '' ) || ! empty( $field['meta']['label_render_off'] ) ) {
			$missing[] = $id;
		}
		$checks['fields'] = $missing ? 'warning' : 'passed';
	}
	return array(
		'draft'           => $draft,
		'published'       => $live,
		'publication'     => $form['status'],
		'readiness'       => $checks,
		'required_fields' => $required,
		'check_labels'    => $missing,
		'styles'          => array_values( style_catalogue() ),
		'style_id'        => (int) ( $form['meta']['style_id'] ?? 0 ),
	);
}

/**
 * Only toggle one reviewed rule or change a supported comparison.
 *
 * @param array $form Native draft.
 * @param array $request Approved rule settings.
 */
function rule_patch( array $form, array $request ) {
	$rules = inspect_logic( $form );
	$id    = $request['id'] ?? null;
	if ( ! is_int( $id ) || ! isset( $rules['rules'][ $id ] ) || $rules['requires_native_review'] ) {
		return I\error( 'rule', 'Review unsupported rules and action references in WS Form.' );
	}
	$grid = $form['meta']['conditional'];
	foreach ( $grid['groups'] as $g => $group ) {
		foreach ( $group['rows'] as $r => $row ) {
			if ( (int) $row['id'] !== $id ) {
				continue;
			}
			if ( ! empty( $group['disabled'] ) ) {
				break;
			}
			if ( 2 === count( $request ) && is_bool( $request['enabled'] ?? null ) ) {
				$grid['groups'][ $g ]['rows'][ $r ]['disabled'] = $request['enabled'] ? '' : 'on';
			} elseif ( 4 === count( $request ) && in_array( $request['branch'] ?? null, array( 'then', 'else' ), true ) && is_int( $request['effect'] ?? null ) && is_int( $request['action_id'] ?? null ) ) {
				$branch = $request['branch'];
				$index  = $request['effect'];
				$target = $request['action_id'];
				$effect = $rules['rules'][ $id ][ $branch ][ $index ] ?? array();
				if ( empty( $effect['action_id'] ) || empty( $rules['actions'][ $target ]['enabled'] ) || $effect['type'] !== $rules['actions'][ $target ]['type'] ) {
					break;
				}
				$data                                   = json_decode( $row['data'][1], true );
				$data[ $branch ][ $index ]['object_id'] = $target;
				$grid['groups'][ $g ]['rows'][ $r ]['data'][1] = wp_json_encode( $data );
			} elseif ( 4 === count( $request ) && is_int( $request['group'] ?? null ) && is_int( $request['condition'] ?? null ) && in_array( $request['compare'] ?? '', array( 'field_match', 'field_match_not' ), true ) ) {
				$data = json_decode( $row['data'][1], true );
				if ( ! isset( $data['if'][ $request['group'] ]['conditions'][ $request['condition'] ] ) ) {
					break;
				}
				$data['if'][ $request['group'] ]['conditions'][ $request['condition'] ]['logic'] = $request['compare'];
				$grid['groups'][ $g ]['rows'][ $r ]['data'][1]                                   = wp_json_encode( $data );
			} else {
				break;
			}
			return array( 'conditional' => $grid );
		}
	}
	return I\error( 'rule', 'Select one enabled group and a supported rule edit.' );
}

/**
 * Reject unknown scope even if no ordinary editable field has changed.
 *
 * @param array $item Current form state.
 */
function publication_guard( array $item ) {
	if ( ! \WS_Form_Common::can_user( 'edit_form' ) ) {
		return I\error( 'forbidden', 'Publication review requires form editing permission.', 403 );
	}
	$review = form_review( $item );
	if ( ! empty( $item['unexpected_public_copy'] ) || $review['draft']['requires_native_review'] || ! empty( $review['published']['requires_native_review'] ) || 'blocked' === $review['readiness']['publication'] ) {
		return I\error( 'native_review', 'Review unresolved access, conditional or action settings and the published copy in WS Form before publication.', 409 );
	}
	return array(
		'draft'     => $review['draft']['fingerprints'],
		'published' => $review['published']['fingerprints'] ?? null,
	);
}
