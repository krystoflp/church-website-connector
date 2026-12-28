<?php
/**
 * Reviewed WS Form configuration. Only project the supported action properties.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Forms;

use ChurchWebsiteConnector\Integrations as I;

defined( 'ABSPATH' ) || exit;

const HINTS     = array(
	'text'     => array( 'given-name', 'family-name', 'name', 'organization', 'address-line1', 'address-line2', 'postal-code' ),
	'email'    => array( 'email' ),
	'tel'      => array( 'tel' ),
	'textarea' => array( 'street-address' ),
);
const EXTRA     = array( 'autocomplete', 'min_length', 'max_length', 'invalid_feedback_render' );
const MAIL_KEYS = array( 'to', 'cc', 'bcc', 'from_email', 'from_name', 'reply_to_email', 'subject', 'message' );
const SPAM_KEYS = array( 'honeypot', 'random_text', 'spam_threshold' );

/**
 * Describe permitted single-action or spam edits.
 */
function configuration_schema(): array {
	return array(
		'type'        => 'object',
		'description' => 'Use update with configuration only. Supply rule, style_id, spam or one action_id and values. Use literal lists for recipients or a sole #field(id) email field for To. Field routes require draft-only edits. Use confirm_replacement=true to remove existing addresses. Reply-To accepts #field(id) for an email field. Use the active message editor. Expiry applies to new records. The deletion method also affects existing expiry dates.',
		'spam'        => array(
			'honeypot'       => 'boolean',
			'random_text'    => 'boolean',
			'spam_threshold' => 'integer 0–100',
		),
		'rule'        => 'Use id with enabled, or id, group and condition (zero based) with compare field_match or field_match_not. To redirect a branch use id, branch (then or else), zero-based effect and enabled action_id of the same type. Draft only.',
		'style_id'    => 'Published WS Form style ID, or 0 for site default. Draft only.',
		'email'       => MAIL_KEYS,
		'message'     => array( 'message' ),
		'database'    => array(
			'enabled'         => 'boolean',
			'expire'          => 'Empty for off, on for trash, delete for permanent removal',
			'expire_duration' => 'positive integer days',
		),
	);
}

/**
 * Read native field properties missing from the AI schema.
 *
 * @param array $field Native field.
 */
function field_configuration( array $field ): array {
	return isset( HINTS[ $field['type'] ] ) ? array_intersect_key( $field['meta'] ?? array(), array_flip( EXTRA ) ) : array();
}

/**
 * Validate additional settings against the current field type and retained limits.
 *
 * @param array $values Requested metadata.
 * @param array $field Native field.
 * @param array $current Existing limits.
 */
function field_changes( array $values, array $field, array $current ) {
	$extra = array_intersect_key( $values, array_flip( EXTRA ) );
	if ( ! $extra ) {
		return meta( $values );
	}
	$type = $field['type'];
	if ( isset( $values['options'] ) || ! isset( HINTS[ $type ] ) || ( array_key_exists( 'autocomplete', $extra ) && ! in_array( $extra['autocomplete'], array_merge( array( '' ), HINTS[ $type ] ), true ) ) ) {
		return I\error( 'autocomplete', 'Choose a supported autocomplete token for this field type.' );
	}
	foreach ( $extra as $key => $value ) {
		if ( 'invalid_feedback_render' === $key && ! in_array( $value, array( '', 'on' ), true ) ) {
			return I\error( 'feedback', 'Use on or an empty string.' );
		}
		if ( in_array( $key, array( 'min_length', 'max_length' ), true ) && '' !== $value ) {
			if ( ! is_int( $value ) || $value < 1 || $value > 100000 ) {
				return I\error( 'length', 'Choose a positive character limit up to 100000.' );
			}
			$extra[ $key ] = (string) $value;
		}
	}
	$limits = $extra + $current;
	if ( ! empty( $limits['max_length'] ) && (int) ( $limits['min_length'] ?? 0 ) > (int) $limits['max_length'] ) {
		return I\error( 'length', 'The minimum exceeds the maximum.' );
	}
	$other = meta( array_diff_key( $values, $extra ) );
	return is_wp_error( $other ) ? $other : $other + $extra;
}

/**
 * Apply the AI changes and save extra metadata on that same native field.
 *
 * @param \WS_Form_Form_AI $ai Bound form editor.
 * @param int              $id Field ID.
 * @param string           $label Reviewed label.
 * @param array            $meta Native metadata.
 * @throws \RuntimeException If the field is no longer in this form.
 */
function update_field( \WS_Form_Form_AI $ai, int $id, string $label, array $meta ): void {
	$extra = array_intersect_key( $meta, array_flip( EXTRA ) );
	if ( ! $extra ) {
		$ai->field_update( $id, $label, $meta );
		return;
	}
	$model          = new \WS_Form_Field();
	$model->form_id = $ai->id;
	$model->id      = $id;
	$field          = $model->db_read( true );
	if ( ! $field || ! isset( nodes( json_array( model( $ai->id )->db_read( true, true ) ), 'field' )[ $id ] ) ) {
		throw new \RuntimeException( 'The reviewed field is no longer available.' );
	}
	$field->label = $label;
	$ai->breakpoint_widths_apply_array( $meta, $ai->breakpoint_widths_parse( $meta ) );
	foreach ( $meta as $key => $value ) {
		$field->meta->{$key} = $value;
	}
	$model->db_update_from_object( $field, false, false );
	$model->db_checksum();
}

/**
 * Map the active message editor and exposed action keys.
 *
 * @param array $action Decoded action.
 */
function action_keys( array $action ): array {
	$keys = match ( $action['id'] ?? '' ) {
		'database' => array( 'expire', 'expire_duration' ), 'message' => array( 'message' ), 'email' => MAIL_KEYS, default => array(),
	};
	$map = array();
	foreach ( $keys as $key ) {
		$native = 'action_' . $action['id'] . '_' . $key;
		if ( 'email' === $action['id'] && 'message' === $key ) {
			$editor = 'text/plain' === ( $action['meta']['action_email_content_type'] ?? '' ) ? 'textarea' : ( $action['meta']['action_email_message_editor'] ?? '' );
			if ( ! in_array( $editor, array( 'textarea', 'html_editor', 'text_editor' ), true ) ) {
				continue;
			}
			$native .= '_' . $editor;
		}
		$map[ $key ] = $native;
	}
	return $map;
}

/**
 * Walk native grid rows without changing their order.
 *
 * @param array $meta Native metadata.
 */
function action_rows( array $meta ): \Generator {
	foreach ( (array) ( $meta['action']['groups'] ?? array() ) as $g => $group ) {
		foreach ( (array) ( $group['rows'] ?? array() ) as $r => $row ) {
			$action = json_decode( is_string( $row['data'][1] ?? null ) ? $row['data'][1] : '', true );
			yield array( $g, $r, $row, is_array( $action ) ? $action : array(), ! empty( $group['disabled'] ) );
		}
	}
}

/**
 * Describe action branches without exposing condition values.
 *
 * @param array $meta Native metadata.
 */
function routing_rules( array $meta ): array {
	$routes = array();
	foreach ( (array) ( $meta['conditional']['groups'] ?? array() ) as $group ) {
		foreach ( (array) ( $group['rows'] ?? array() ) as $row ) {
			$rule = json_decode( is_string( $row['data'][1] ?? null ) ? $row['data'][1] : '', true );
			foreach ( array( 'then', 'else' ) as $branch ) {
				foreach ( (array) ( $rule[ $branch ] ?? array() ) as $effect ) {
					if ( 'action' === ( $effect['object'] ?? '' ) ) {
						$routes[] = array(
							'rule_id'   => $row['id'],
							'enabled'   => empty( $row['disabled'] ) && empty( $group['disabled'] ),
							'branch'    => $branch,
							'action_id' => $effect['object_id'] ?? null,
							'operation' => $effect['action'] ?? '',
						);
					}
				}
			}
		}
	}
	return $routes;
}

/**
 * Build the private projection without credentials or submission contents.
 *
 * @param array $form Saved form.
 */
function configuration( array $form ): array {
	$meta = $form['meta'];
	$out  = array(
		'actions'           => array(),
		'routes'            => routing_rules( $meta ),
		'spam'              => array(
			'honeypot'       => ! empty( $meta['honeypot'] ),
			'random_text'    => ! empty( $meta['random_text'] ),
			'spam_threshold' => (int) ( $meta['spam_threshold'] ?? 50 ),
		),
		'fields'            => array(),
		'captcha'           => array(),
		'available_captcha' => array_values( array_intersect( array( 'recaptcha', 'hcaptcha', 'turnstile', 'captchafox' ), array_keys( \WS_Form_Config::get_field_types_flat( false ) ) ) ),
		'global_read_only'  => array(
			'spam_purge' => \WS_Form_Common::option_get( 'submit_spam_purge', '' ),
			'spam_days'  => (int) \WS_Form_Common::option_get( 'submit_spam_purge_duration', 30 ),
		),
		'spam_handling'     => 'Save Submission marks scores at or above the threshold as spam. Global purging is separate.',
	);
	foreach ( action_rows( $meta ) as [,, $row, $action, $disabled] ) {
		$info = array(
			'action_id' => (int) $row['id'],
			'type'      => $action['id'] ?? 'unknown',
			'enabled'   => ! $disabled && empty( $row['disabled'] ),
			'events'    => $action['events'] ?? array(),
			'values'    => array(),
		);
		foreach ( action_keys( $action ) as $key => $native ) {
			$value = $action['meta'][ $native ] ?? '';
			if ( in_array( $key, array( 'to', 'cc', 'bcc' ), true ) ) {
				$value = is_array( $value ) ? array_column( $value, 'action_email_email' ) : array();
			}
			$info['values'][ $key ] = $value;
		}
		$out['actions'][] = $info;
	}
	foreach ( nodes( $form, 'field' ) as $id => $field ) {
		if ( isset( HINTS[ $field['type'] ] ) ) {
			$out['fields'][ $id ] = field_configuration( $field );
		}
		if ( preg_match( '/captcha|turnstile/', $field['type'] ) ) {
			$out['captcha'][] = $field['type'];
		}
	}
	return $out;
}

/**
 * Check literal destinations and native email field variables.
 *
 * @param mixed $value Address or variable.
 * @param array $fields Fields keyed by ID.
 */
function valid_address( mixed $value, array $fields ): bool {
	if ( ! is_string( $value ) ) {
		return false;
	}
	if ( preg_match( '/^#field\(([1-9][0-9]*)\)$/D', $value, $matches ) ) {
		return 'email' === ( $fields[ $matches[1] ]['type'] ?? '' );
	}
	return '#blog_admin_email' === $value || (bool) is_email( $value );
}

/**
 * Compare the saved configuration with the visitor snapshot without submitting.
 *
 * @param array $form Saved form.
 * @param array $config Reviewed settings.
 * @param array $published Visitor snapshot.
 */
function audit_configuration( array $form, array $config, array $published ): array {
	$fields = nodes( $form, 'field' );
	$checks = array(
		'delivery'          => 'unknown',
		'intended_embeds'   => 'unknown',
		'publication'       => $form['status'],
		'pending'           => ! $published || publication_hash( $form ) !== publication_hash( $published ),
		'routing_changed'   => ! $published || I\fingerprint( array_intersect_key( $form['meta'], array_flip( array( 'action', 'conditional' ) ) ) ) !== I\fingerprint( array_intersect_key( $published['meta'], array_flip( array( 'action', 'conditional' ) ) ) ),
		'spam'              => ( $config['spam']['honeypot'] || $config['spam']['random_text'] || $config['captcha'] ) ? 'verified' : 'warning',
		'cache'             => 'Check cached copies and CAPTCHA expiry separately.',
		'test_destinations' => 'unknown',
		'autocomplete'      => array(),
		'enabled_actions'   => array(),
		'notification'      => 'unknown',
		'confirmation'      => 'unknown',
		'retention'         => 'unknown',
		'warnings'          => array(),
	);
	foreach ( $config['fields'] as $id => $settings ) {
		$checks['autocomplete'][ $id ] = in_array( $settings['autocomplete'] ?? '', HINTS[ $fields[ $id ]['type'] ], true ) ? 'verified' : 'warning';
	}
	foreach ( $config['actions'] as $action ) {
		if ( ! $action['enabled'] ) {
			continue;
		}
		$id                          = $action['action_id'];
		$checks['enabled_actions'][] = $id;
		if ( 'unknown' === $action['type'] ) {
			$checks['warnings'][] = "Review unreadable action $id in WS Form.";
		}
		$values = $action['values'];
		switch ( $action['type'] ) {
			case 'email':
				$reply                          = $values['reply_to_email'] ?? '';
				$sender                         = $values['from_email'] ?? '';
				$checks['sender_domain'][ $id ] = is_string( $sender ) && is_email( $sender ) ? substr( strrchr( $sender, '@' ), 1 ) : 'unknown';
				if ( 'unknown' === $checks['notification'] ) {
					$checks['notification'] = 'verified';
				}
				if ( ! in_array( 'submit', (array) $action['events'], true ) ) {
					$checks['warnings'][]   = "Missing submit trigger for action $id.";
					$checks['notification'] = 'warning';
				}
				$mappings  = array(
					'To'       => $values['to'] ?? array(),
					'CC'       => $values['cc'] ?? array(),
					'BCC'      => $values['bcc'] ?? array(),
					'From'     => array( $sender ),
					'Reply-To' => '' === $reply ? array() : array( $reply ),
				);
				$addresses = array();
				foreach ( $mappings as $label => $items ) {
					if ( ! is_array( $items ) || ( 'To' === $label && ! $items ) || array_filter( $items, static fn( $address ) => ! valid_address( $address, $fields ) ) ) {
						$checks['warnings'][]   = "Check $label mapping for action $id.";
						$checks['notification'] = 'warning';
					}
					$addresses = array_merge( $addresses, array_filter( (array) $items, 'is_string' ) );
				}
				if ( 'unknown' === $checks['test_destinations'] ) {
					$checks['test_destinations'] = 'verified';
				}
				if ( preg_match( '/(?:test|example\.|\.invalid|\.test\b|localhost)/i', implode( ' ', $addresses ) ) ) {
					$checks['test_destinations'] = 'warning';
					$checks['warnings'][]        = "Possible test destination in action $id.";
				}
				break;
			case 'message':
				$checks['confirmation'] = trim( wp_strip_all_tags( $values['message'] ) ) ? 'verified' : 'warning';
				break;
			case 'database':
				$checks['retention'] = ! empty( $values['expire'] ) && (int) $values['expire_duration'] > 0 ? 'verified' : 'warning';
				if ( 'warning' === $checks['retention'] ) {
					$checks['warnings'][] = 'Storage may be indefinite.';
				}
				break;
		}
	}
	foreach ( $config['routes'] as $route ) {
		if ( $route['enabled'] && ! in_array( (int) $route['action_id'], $checks['enabled_actions'], true ) ) {
			$checks['warnings'][] = 'Check a conditional route to a disabled or missing action.';
		}
	}
	return $checks;
}

/**
 * Rebuild only the selected properties from the native grid.
 *
 * @param array $form Saved form.
 * @param array $request Requested configuration.
 */
function configuration_patch( array $form, array $request ) {
	$meta = $form['meta'];
	if ( array_keys( $request ) === array( 'rule' ) && is_array( $request['rule'] ) ) {
		return rule_patch( $form, $request['rule'] );
	}
	if ( array_keys( $request ) === array( 'style_id' ) ) {
		$id = $request['style_id'];
		if ( ! is_int( $id ) || $id < 0 || ! class_exists( '\WS_Form_Style' ) || ! \WS_Form_Common::can_user( 'read_form_style' ) ) {
			return I\error( 'style', 'Select a published native style with style read permission.' );
		}
		$styles = style_catalogue();
		if ( ! isset( $styles[ $id ] ) ) {
			return I\error( 'style', 'Select an available native style.' );
		}
		return array( 'style_id' => (string) $id );
	}
	if ( array_keys( $request ) === array( 'spam' ) ) {
		$spam = $request['spam'];
		if ( ! is_array( $spam ) || ! $spam || array_diff( array_keys( $spam ), SPAM_KEYS ) ) {
			return I\error( 'spam', 'Choose documented per-form spam settings.' );
		}
		$patch = array();
		foreach ( $spam as $key => $value ) {
			if ( 'spam_threshold' === $key ) {
				if ( ! is_int( $value ) || $value < 0 || $value > 100 ) {
					return I\error( 'threshold', 'Use an integer from 0 to 100.' );
				}
				$patch[ $key ] = (string) $value;
			} elseif ( is_bool( $value ) ) {
				$patch[ $key ] = $value ? 'on' : '';
			} else {
				return I\error( 'spam', 'Use boolean spam switches.' );
			}
		}
		return $patch;
	}
	$values = $request['values'] ?? null;
	if ( ! is_int( $request['action_id'] ?? null ) || $request['action_id'] < 1 || ! is_array( $values ) || ! $values || array_diff( array_keys( $request ), array( 'action_id', 'values', 'confirm_replacement' ) ) ) {
		return I\error( 'action', 'Select one existing action and its values.' );
	}
	$patch  = null;
	$fields = nodes( $form, 'field' );
	foreach ( action_rows( $meta ) as [$g, $r, $row, $action, $disabled] ) {
		if ( (int) $row['id'] !== $request['action_id'] ) {
			continue;
		}
		$keys = action_keys( $action );
		if ( $disabled || null !== $patch || ! $keys || ! is_array( $action['meta'] ?? null ) ) {
			return I\error( 'action', 'Review this action in the native editor.' );
		}
		$grid = $meta['action'];
		foreach ( $values as $key => $value ) {
			if ( 'enabled' === $key && 'database' === $action['id'] && is_bool( $value ) ) {
				$grid['groups'][ $g ]['rows'][ $r ]['disabled'] = $value ? '' : 'on';
				continue;
			}
			if ( ! isset( $keys[ $key ] ) ) {
				return I\error( 'action', 'Choose supported values for this action.' );
			}
			$native = $keys[ $key ];
			if ( in_array( $key, array( 'to', 'cc', 'bcc' ), true ) ) {
				if ( ! is_array( $value ) || ! array_is_list( $value ) || ( 'to' === $key && ! $value ) || ! empty( $action['meta']['action_email_to_rr'] ) ) {
					return I\error( 'recipient', 'Use an address list with at least one To address. Review round robin in WS Form.' );
				}
				$prior = $action['meta'][ $native ] ?? array();
				$prior = is_array( $prior ) ? $prior : array();
				$old   = array_column( $prior, 'action_email_email' );
				if ( array_filter( $value, static fn( $address )=> ! is_string( $address ) ) || count( array_unique( $value ) ) !== count( $value ) ) {
					return I\error( 'recipient', 'Use distinct email addresses.' );
				}
				if ( count( $prior ) !== count( $old ) || ( array_diff( $old, $value ) && true !== ( $request['confirm_replacement'] ?? false ) ) ) {
					return I\error( 'recipient', 'Review all removed destinations and explicitly confirm replacement.' );
				}
				$rows = array();
				foreach ( $value as $address ) {
					$field_to = 'to' === $key && 1 === count( $value ) && str_starts_with( $address, '#field(' ) && valid_address( $address, $fields );
					if ( ! $field_to && ! is_email( $address ) ) {
						return I\error( 'recipient', 'Use literal addresses or a single email field for To.' );
					}
					$index  = array_search( $address, $old, true );
					$rows[] = false === $index ? array(
						'action_email_email' => $address,
						'action_email_name'  => '',
					) : $prior[ $index ];
				}
				$value = $rows ? $rows : '';
			} elseif ( 'expire_duration' === $key ) {
				if ( ! is_int( $value ) || $value < 1 || $value > 36500 ) {
					return I\error( 'duration', 'Choose 1–36500 days.' );
				}
				$value = (string) $value;
			} elseif ( 'expire' === $key ) {
				if ( ! in_array( $value, array( '', 'on', 'delete' ), true ) ) {
					return I\error( 'expire', 'Choose off, trash or permanent deletion.' );
				}
			} elseif ( 'reply_to_email' === $key || 'from_email' === $key ) {
				if ( ! valid_address( $value, $fields ) || ( 'from_email' === $key && str_starts_with( $value, '#field' ) ) ) {
					return I\error( 'address', 'Use a valid sender or email field for Reply-To.' );
				}
			} else {
				if ( ! is_string( $value ) || ! trim( $value ) || strlen( $value ) > 10000 || ( 'message' === $key ? wp_kses_post( $value ) !== $value : sanitize_text_field( $value ) !== $value ) ) {
					return I\error( 'text', 'Use non-empty safe message content and single-line headers.' );
				}
				if ( str_contains( $value, '[' ) || preg_match( '/#field(?!\([1-9][0-9]*\))/i', $value ) ) {
					return I\error( 'reference', 'Use simple field references and no shortcodes.' );
				}
				preg_match_all( '/#field\((\d+)\)/', $value, $matches );
				foreach ( $matches[1] as $field_id ) {
					if ( ! isset( $fields[ $field_id ] ) ) {
						return I\error( 'reference', 'Unknown field in this form.' );
					}
				}
			}
			$action['meta'][ $native ] = $value;
		}
		if ( ! empty( $action['meta']['action_database_expire'] ) && (int) ( $action['meta']['action_database_expire_duration'] ?? 0 ) < 1 ) {
			return I\error( 'duration', 'Set a retention period.' );
		}
		$grid['groups'][ $g ]['rows'][ $r ]['data'][1] = wp_json_encode( $action );
		$patch = array( 'action' => $grid );
	}
	return $patch ?? I\error( 'action', 'Choose an existing action on this form.' );
}

/**
 * Limit the private diff to the selected action or changed spam settings.
 *
 * @param array  $item Current integration item.
 * @param array  $request Requested configuration.
 * @param string $warning Publication effect.
 */
function preview_configuration( array $item, array $request, string $warning ) {
	$form  = $item['state'];
	$patch = configuration_patch( $form, $request );
	if ( is_wp_error( $patch ) ) {
		return $patch;
	}
	if ( isset( $patch['conditional'] ) || isset( $patch['style_id'] ) ) {
		if ( 'publish' === $form['status'] && $item['data']['auto_publish'] ) {
			return I\error( 'draft', 'These changes require a draft-only edit.' );
		}
		$after         = $form;
		$after['meta'] = $patch + $form['meta'];
		$before_view   = review_snapshot( $form );
		$after_view    = review_snapshot( $after );
		if ( isset( $patch['style_id'] ) ) {
			$before_view = array( 'style_id' => (int) ( $form['meta']['style_id'] ?? 0 ) );
			$after_view  = array( 'style_id' => $request['style_id'] );
		}
		return array(
			'changes' => array( 'configuration' => $request ),
			'diff'    => I\diff( $before_view, $after_view ),
			'warning' => $warning . ' Review both branches, appearance and recovery before separate publication.',
		);
	}
	$values = $request['values'] ?? array();
	if ( 'publish' === $form['status'] && $item['data']['auto_publish'] && ( isset( $values['to'] ) || isset( $values['reply_to_email'] ) ) ) {
		return I\error( 'draft', 'Routing changes require a draft-only edit and separate publication.' );
	}
	$before       = configuration( $form );
	$form['meta'] = $patch + $form['meta'];
	$after        = configuration( $form );
	$audit        = audit_configuration( $form, $after, array() );
	if ( isset( $request['action_id'] ) ) {
		foreach ( $before['actions'] as $index => $action ) {
			if ( $action['action_id'] === $request['action_id'] ) {
				$before = array( 'action' => $action );
				$after  = array( 'action' => $after['actions'][ $index ] );
				break;
			}
		}
	}
	$warning .= ' ' . implode( ' ', $audit['warnings'] );
	if ( isset( $request['values']['expire'] ) || isset( $request['values']['enabled'] ) || isset( $request['values']['expire_duration'] ) ) {
		$warning .= ' Storage and duration affect future submissions. Existing expiry dates remain. The saved deletion method may affect already dated entries immediately, including permanent deletion, even before publication.';
	}
	return array(
		'changes' => array( 'configuration' => $request ),
		'diff'    => I\diff( $before, $after ),
		'warning' => $warning,
	);
}

/**
 * Check saved shortcodes. Dynamic embeds require a separate visitor check.
 *
 * @param array $ids Intended post IDs.
 * @param int   $form_id Target form ID.
 */
function embed_checks( array $ids, int $form_id ): array {
	$checks = array();
	foreach ( $ids as $id ) {
		$checks[ $id ] = 'unknown';
		preg_match_all( '/' . get_shortcode_regex( array( 'ws_form' ) ) . '/s', (string) get_post_field( 'post_content', $id, 'raw' ), $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			if ( '[' === $match[1] ) {
				continue;
			}
			$attrs = shortcode_parse_atts( $match[3] );
			if ( ( $attrs['id'] ?? '' ) === (string) $form_id ) {
				$checks[ $id ] = 'verified';
				break;
			}
			$checks[ $id ] = 'warning';
		}
	}
	return $checks;
}
