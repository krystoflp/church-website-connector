<?php
/**
 * WS Form Pro design operations behind the connector's authenticated REST/preview API.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Forms;

use ChurchWebsiteConnector\Integrations as I;

defined( 'ABSPATH' ) || exit;
const SETTINGS = array( 'label_render_off', 'submit_on_enter', 'invalid_field_focus' );

require_once __DIR__ . '/wsform-configuration.php';
require_once __DIR__ . '/wsform-review.php';
require_once __DIR__ . '/enum-ws-form-node-kind.php';
require_once __DIR__ . '/enum-ws-form-operation.php';

function definition(): array {
	return array(
		'label'      => 'WS Form Pro',
		'constant'   => 'WS_FORM_VERSION',
		'minimum'    => '1.12.20',
		'before'     => '1.13',
		'tested'     => '1.12.20 and 1.12.27 Pro',
		'interfaces' => array( '\\WS_Form_Common::can_user', '\\WS_Form_Action::update_form', '\\WS_Form_Config::get_meta_keys', '\\WS_Form_Common::build_data_grid_meta' ),
		'operations' => array_column( Operation::cases(), 'value' ),
	);
}

function model( int $id = 0 ): \WS_Form_Form {
	$model     = new \WS_Form_Form();
	$model->id = $id;
	return $model;
}

function ai( int $id = 0 ): \WS_Form_Form_AI {
	if ( ! class_exists( '\\WS_Form_Form_AI' ) && defined( 'WS_FORM_PLUGIN_DIR_PATH' ) ) {
		require_once WS_FORM_PLUGIN_DIR_PATH . 'includes/core/class-ws-form-form-ai.php';
	}
	$ai     = new \WS_Form_Form_AI();
	$ai->id = $id;
	return $ai;
}

function permission( string $operation = 'read' ) {
	$caps = match ( $operation ) {
		'create' => array( 'read_form', 'create_form', 'edit_form' ), 'publish', 'unpublish' => array( 'read_form', 'publish_form' ), 'read' => array( 'read_form' ), default => array( 'read_form', 'edit_form' ) };
	foreach ( $caps as $cap ) {
		if ( ! \WS_Form_Common::can_user( $cap ) ) {
			return I\error( 'forbidden', 'WS Form does not grant the required ' . $cap . ' permission to this account.', 403 );
		}
	}
	return true;
}

function schema(): array {
	$toggle = array( 'type' => 'boolean' );
	return array(
		'field_updates' => array(
			'autocomplete'            => HINTS,
			'min_length'              => 'positive integer or empty',
			'max_length'              => 'positive integer or empty',
			'invalid_feedback_render' => 'on or empty',
			'counter'                 => 'Use #character_count in help.',
		),
		'update'        => array(
			'configuration' => configuration_schema(),
			'label'         => array(
				'type'      => 'string',
				'minLength' => 1,
				'maxLength' => 300,
			),
			'design'        => array(
				'type'        => 'object',
				'description' => 'The id, label and groups/sections/fields design returned by get-integration-item. Existing item IDs, types and structure must be preserved; use the dedicated structural operations to add/remove items. Actions and conditionals are not accepted.',
			),
			'settings'      => array(
				'type'                 => 'object',
				'properties'           => array_fill_keys( SETTINGS, $toggle ),
				'additionalProperties' => false,
			),
		),
		'create'        => array(
			'no_email' => array(
				'type'        => 'boolean',
				'description' => 'Omit Send Email at creation. Submissions are still stored.',
			),
			'design'   => array(
				'type'        => 'object',
				'description' => 'A labelled draft with up to 20 tabs, 100 sections and 100 requested fields, subject to the native limit. Give each tab, section and field a label. Omit existing IDs, actions and conditionals. WS Form appends its standard consent checkbox and Submit button.',
			),
		),
		'structure'     => array(
			'id'        => 'ID of the existing field, section or tab',
			'parent_id' => 'Existing section ID for add_field; existing tab ID for add_section',
			'label'     => 'Label text',
			'type'      => 'Native field type for add_field',
			'meta'      => 'Only native WS Form AI editable field properties; use field_meta below',
			'before_id' => 'Optional existing sibling to insert before',
		),
		'field_meta'    => I\status( 'ws-form' )['compatible'] ? field_meta_schema() : array(),
		'settings'      => array_fill_keys( SETTINGS, $toggle ),
		'submissions'   => 'Unavailable. No submission, export, resend, credential, licence, or global WS Form option endpoint is exposed.',
	);
}

function field_meta_schema(): array {
	$out = array();
	foreach ( ai()->get_field_meta_keys_editable() as $key => $spec ) {
		$type = match ( $spec['type'] ?? 'string' ) {
			'boolean' => 'boolean', 'integer' => 'integer', 'float' => 'number', 'array' => 'array', 'object' => 'object', default => 'string' };
		$out[ $key ] = array(
			'type'        => $type,
			'description' => $spec['description'] ?? '',
		);
		if ( 'required' === $key ) {
			$out[ $key ]['enum'] = array( '', 'on' );
		}
		if ( 'string' === $type ) {
			$out[ $key ]['maxLength'] = 10000;
		}
	}
	$out['widths'] = array( 'type' => array( 'object', 'array' ) );
	return $out;
}

function json_array( mixed $data ): array {
	return json_decode( (string) wp_json_encode( $data ), true, 20, JSON_THROW_ON_ERROR );
}

function design( int $id ): array {
	$value = json_array( ai( $id )->form_get() );
	// WS Form 1.12.27 adds spam settings outside the editable layout.
	unset( $value['actions'], $value['conditionals'], $value['spam'] );
	return $value;
}

/** Include native actions and conditionals, excluding the editor's own view preferences. */
function publication_hash( array $form ): ?string {
	if ( ! isset( $form['label'], $form['groups'], $form['meta'] ) || ! is_array( $form['groups'] ) || ! is_array( $form['meta'] ) ) {
		return null;
	}
	$meta = $form['meta'];
	unset( $meta['tab_index'], $meta['breakpoint'] );
	return I\fingerprint( array( $form['label'], $form['groups'], $meta ) );
}

function read( array $target ) {
	$ok = permission();
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	if ( 0 === $target['id'] ) {
		return array(
			'data'  => array(
				'new_item' => true,
				'status'   => 'draft',
			),
			'state' => array( 'create', I\status( 'ws-form' )['installed_version'], creation_defaults(), creation_field_limit() ),
		);
	}
	$raw       = model( $target['id'] )->db_read( true, true );
	$raw_array = json_array( $raw );
	if ( (int) ( $raw_array['id'] ?? 0 ) !== $target['id'] || ( $raw_array['status'] ?? '' ) === 'trash' ) {
		return I\error( 'missing', 'Choose an existing form outside Trash.', 404 );
	}
	$settings = array();
	foreach ( SETTINGS as $key ) {
		$settings[ $key ] = in_array( $raw_array['meta'][ $key ] ?? '', array( true, 1, '1', 'on' ), true );
	}
	$state = $raw_array;
	foreach ( array_keys( $state ) as $key ) {
		if ( str_starts_with( $key, 'count_' ) ) {
			unset( $state[ $key ] );
		}
	}
	$auto_publish = (bool) \WS_Form_Common::option_get( 'publish_auto', false );
	// WS Form applies this option only to forms that are already published.
	if ( 'publish' === $raw_array['status'] ) {
		$state['auto_publish'] = $auto_publish;
		if ( $auto_publish ) {
			$published                   = model( $target['id'] )->db_read_published();
			$public                      = $published ? json_array( $published ) : array();
			$state['public_design_hash'] = publication_hash( $public );
			$pending                     = null === $state['public_design_hash'] || publication_hash( $raw_array ) !== $state['public_design_hash'];
			if ( $pending && null !== $state['public_design_hash'] ) {
				$areas = array(
					'label'  => 'form title',
					'groups' => 'tabs, sections or fields',
					'meta'   => 'form settings, actions or conditional rules',
				);
				foreach ( $areas as $key => $description ) {
					$draft_value  = $raw_array[ $key ] ?? null;
					$public_value = $public[ $key ];
					if ( 'meta' === $key && is_array( $draft_value ) ) {
						unset( $draft_value['tab_index'], $draft_value['breakpoint'], $public_value['tab_index'], $public_value['breakpoint'] );
					}
					if ( I\fingerprint( $draft_value ) !== I\fingerprint( $public_value ) ) {
						$differences[] = $description;
					}
				}
			}
		}
	}
	$public_copy = $public ?? array();
	if ( ! isset( $public ) ) {
		$snapshot    = model( $target['id'] )->db_read_published();
		$public_copy = $snapshot ? json_array( $snapshot ) : array();
	}
	$state['public_design_hash'] = publication_hash( $public_copy );
	$state['style_catalogue']    = I\fingerprint( style_catalogue() );
	$config                      = configuration( $raw_array );
	return array(
		'published_copy'         => $public_copy,
		'unexpected_public_copy' => 'publish' !== $raw_array['status'] && ! empty( $public_copy ),
		'data'                   => array(
			'configuration'         => $config,
			'audit'                 => audit_configuration( $raw_array, $config, $public_copy ),
			'breakpoints'           => ai()->breakpoint_widths_legend(),
			'label'                 => $raw_array['label'],
			'status'                => $raw_array['status'],
			'design'                => design( $target['id'] ),
			'settings'              => $settings,
			'auto_publish'          => $auto_publish,
			'auto_publish_conflict' => $pending ?? false,
		),
		'state'                  => $state,
		'raw'                    => $raw,
		'pending_areas'          => $differences ?? array(),
	);
}

/** Emit structural nodes in their native order, with explicit parents for paged reviews. */
function design_nodes( array $design ): \Generator {
	foreach ( $design['groups'] as $tab ) {
		$sections = $tab['sections'];
		unset( $tab['sections'] );
		yield array( 'tab', $design['id'], $tab );
		foreach ( $sections as $section ) {
			$fields = $section['fields'];
			unset( $section['fields'] );
			yield array( 'section', $tab['id'], $section );
			foreach ( $fields as $field ) {
				yield array( 'field', $section['id'], $field );
			}
		}
	}
}

function design_page( array $data, int $requested ): array|\WP_Error {
	$design = $data['design'];
	unset( $data['design'] );
	$data['design_page'] = $requested;
	$data['message']     = 'Nodes are ordered as [kind, parent ID, node]. If a node spans pages, join its numbered json_part strings before decoding. Read next_design_page with this state_hash.';
	$page                = 1;
	$bytes               = 0;
	$nodes               = array();
	// Keep room for the envelope and for escaping a JSON fragment as a response string.
	$budget = intdiv( I\MAX_JSON, 2 );
	foreach ( design_nodes( $design ) as $node ) {
		$json  = wp_json_encode( $node );
		$parts = strlen( $json ) > $budget ? str_split( $json, intdiv( $budget, 4 ) ) : array();
		if ( $parts ) {
			$entries = array();
			foreach ( $parts as $index => $part ) {
				$entries[] = array(
					'kind'      => $node[0],
					'id'        => $node[2]['id'],
					'part'      => $index + 1,
					'parts'     => count( $parts ),
					'json_part' => $part,
				);
			}
		} else {
			$entries = array( $node );
		}
		foreach ( $entries as $entry ) {
			$length = strlen( wp_json_encode( $entry ) ) + 1;
			if ( $bytes && $bytes + $length > $budget ) {
				if ( $requested === $page ) {
					$data['design_nodes']     = $nodes;
					$data['next_design_page'] = $page + 1;
					return $data;
				}
				++$page;
				$bytes = 0;
			}
			$bytes += $length;
			if ( $requested === $page ) {
				$nodes[] = $entry;
			}
		}
	}
	if ( $page !== $requested ) {
		return I\error( 'design_page', 'That form design page does not exist.' );
	}
	$data['design_nodes']     = $nodes;
	$data['next_design_page'] = null;
	return $data;
}

function listing( int $page, int $limit ) {
	$ok = permission();
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	$rows = model()->db_read_all( '', "status <> 'trash'", 'id ASC', (string) $limit, (string) ( ( $page - 1 ) * $limit ), false, false, 'id,label,status' );
	$out  = array();
	foreach ( $rows as $row ) {
		$out[] = array(
			'id'     => (int) $row['id'],
			'label'  => $row['label'],
			'status' => $row['status'],
		);
	}
	return $out;
}

function meta( $values, bool $creating = false ) {
	if ( ! is_array( $values ) || ( array() !== $values && array_is_list( $values ) ) || ! I\bounded_json( $values ) ) {
		return I\error( 'meta', 'Use a bounded object of editable field properties.' );
	}
	$schema = field_meta_schema();
	$widths = $values['widths'] ?? null;
	unset( $values['widths'], $schema['widths'] );
	if ( null !== $widths ) {
		ai()->breakpoint_widths_parse( array( 'widths' => $widths ) );
	}
	foreach ( $values as $key => &$value ) {
		if ( ( $schema[ $key ]['type'] ?? '' ) === 'boolean' && in_array( $value, array( 'on', '' ), true ) ) {
			$value = 'on' === $value;
		}
	} unset( $value );
	if ( $creating ) {
		foreach ( ai()->get_field_meta_keys() as $key => $spec ) {
			if ( ! isset( $schema[ $key ] ) && in_array( $key, array( 'required', 'placeholder', 'help', 'default_value', 'options' ), true ) ) {
				$schema[ $key ] = array(
					'type' => match ( $spec['type'] ?? 'string' ) {
						'boolean' => 'boolean', 'integer' => 'integer', 'array' => 'array', 'object' => 'object', default => 'string' },
				);
			}
		}
	}
	if ( array() === $values ) {
		return null === $widths ? array() : array( 'widths' => $widths );
	}
	$valid = I\validate_fields( $values, $schema );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	$normalised = ai()->field_meta_sanitize( $values, ! $creating );
	if ( null !== $widths ) {
		$normalised['widths'] = $widths;
	}
	return $normalised;
}

function validate_design( $value, bool $creating, ?array $original = null ) {
	if ( ! is_array( $value ) || array_diff( array_keys( $value ), array( 'id', 'label', 'groups' ) ) || ! is_string( $value['label'] ?? null ) || '' === $value['label'] || strlen( $value['label'] ) > 300 || ! is_array( $value['groups'] ?? null ) || ! array_is_list( $value['groups'] ) || count( $value['groups'] ) < 1 || count( $value['groups'] ) > 20 ) {
		return I\error( 'design', 'Use the documented form label and groups design, without actions, conditionals or arbitrary metadata.' );
	}
	if ( $creating && ! empty( $value['id'] ) ) {
		return I\error( 'design', 'A new form must not refer to an existing form ID.' );
	}
	$value['label'] = sanitize_text_field( $value['label'] );
	if ( $creating && '' === $value['label'] ) {
		return I\error( 'design', 'Give the new form a label.' );
	}
	// Whole-design updates must preserve the original structure, including native controls.
	$field_limit   = $creating ? creation_field_limit() : count( nodes( $original ?? array( 'groups' => array() ), 'field' ) );
	$section_limit = $creating ? 100 : count( nodes( $original ?? array( 'groups' => array() ), 'section' ) );
	$sections      = 0;
	$fields        = 0;
	$ids           = array();
	foreach ( $value['groups'] as &$group ) {
		if ( ! is_array( $group ) || array_diff( array_keys( $group ), array( 'id', 'label', 'sections' ) ) || ! is_string( $group['label'] ?? null ) || strlen( $group['label'] ) > 300 || ! is_array( $group['sections'] ?? null ) || ! array_is_list( $group['sections'] ) || ! $group['sections'] ) {
			return I\error( 'design', 'Use a labelled tab containing sections.' );
		}
		$group['label'] = sanitize_text_field( $group['label'] );
		$valid          = node_id( $group, $creating, 'tab', $ids );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		foreach ( $group['sections'] as &$section ) {
			if ( ++$sections > $section_limit ) {
				return I\error( 'design', sprintf( 'This design supports up to %d sections.', $section_limit ) );
			}
			if ( ! is_array( $section ) || array_diff( array_keys( $section ), array( 'id', 'label', 'fields', 'meta' ) )
				|| ! is_string( $section['label'] ?? null ) || strlen( $section['label'] ) > 300
				|| ! is_array( $section['fields'] ?? null ) || ! array_is_list( $section['fields'] ) || ! $section['fields']
				|| ( isset( $section['meta'] ) && ( ! is_array( $section['meta'] ) || array_diff( array_keys( $section['meta'] ), array( 'widths' ) ) ) ) ) {
				return I\error( 'design', 'Use labelled sections with fields and optional native breakpoint widths.' );
			}
			$section['label'] = sanitize_text_field( $section['label'] );
			if ( isset( $section['meta']['widths'] ) ) {
				ai()->breakpoint_widths_parse( $section['meta'] );
			}
			$valid = node_id( $section, $creating, 'section', $ids );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			foreach ( $section['fields'] as &$field ) {
				if ( ++$fields > $field_limit ) {
					return I\error( 'design', sprintf( 'This design supports up to %d fields on this installation.', $field_limit ) );
				}
				if ( ! is_array( $field ) || array_diff( array_keys( $field ), array( 'id', 'label', 'type', 'meta' ) )
					|| ! is_string( $field['label'] ?? null ) || strlen( $field['label'] ) > 300
					|| ! is_string( $field['type'] ?? null ) || ( $creating && ! in_array( $field['type'], ai()->get_field_type_ids(), true ) ) ) {
					return I\error( 'design', 'Use labelled fields with native field types.' );
				}
				$field['label'] = sanitize_text_field( $field['label'] );
				$valid          = node_id( $field, $creating, 'field', $ids );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				if ( isset( $field['meta'] ) ) {
					$normalised = meta( $field['meta'], $creating );
					if ( is_wp_error( $normalised ) ) {
						return $normalised;
					}
					$field['meta'] = $normalised;
				}
			} unset( $field );
		} unset( $section );
	} unset( $group );
	if ( $creating ) {
		unset( $value['id'] );
	} elseif ( null === $original || ! ai( (int) $original['id'] )->form_json_compare_structure( wp_json_encode( $original ), wp_json_encode( $value ) ) || ( $value['id'] ?? null ) !== $original['id'] ) {
		return I\error( 'structure', 'Keep the current form, tab, section and field IDs/types. Use a structural operation to add or remove an item.' );
	}
		return $value;
}

function node_id( array &$node, bool $creating, string $kind, array &$seen ) {
	if ( $creating && '' === $node['label'] ) {
		return I\error( 'design', 'Give each new tab, section and field a label.' );
	}
	$id = $node['id'] ?? 0;
	if ( ! is_int( $id ) || $id < 0 || ( $creating ? 0 !== $id : $id < 1 ) ) {
		return I\error( 'id', 'Use existing integer IDs when updating and no existing IDs when creating a form.' );
	}
	if ( $creating ) {
		unset( $node['id'] );
	} else {
		$key = $kind . ':' . $id;
		if ( isset( $seen[ $key ] ) ) {
			return I\error( 'id', 'Do not repeat a design item ID.' );
		}
		$seen[ $key ] = true;
	}
		return true;
}

function nodes( array $design, string $kind ): array {
	$out = array();
	foreach ( $design['groups'] as $group ) {
		if ( 'tab' === $kind ) {
			$out[ $group['id'] ] = $group;
		}
		foreach ( $group['sections'] as $section ) {
			if ( 'section' === $kind ) {
				$out[ $section['id'] ] = $section;
			}
			foreach ( $section['fields'] as $field ) {
				if ( 'field' === $kind ) {
					$out[ $field['id'] ] = $field;
				}
			}
		}
	}
	return $out;
}

/** Only explicit publication may release an earlier draft. */
function edit_publication_conflict( array $item, string $operation ): bool {
	return ! empty( $item['data']['auto_publish_conflict'] ) && ! in_array( $operation, array( 'publish', 'unpublish' ), true );
}

function unpublished_changes_error( array $item, int $id ): \WP_Error {
	$url     = admin_url( 'admin.php?page=ws-form-edit&id=' . $id );
	$areas   = $item['pending_areas'] ?? array();
	$summary = $areas ? 'Unpublished changes affect the ' . implode( ' and the ', $areas ) . '.' : 'The current public design could not be matched to the draft.';
	$message = $summary . ' Review the existing changes before publishing them. Open this form in WS Form at ' . $url;
	return new \WP_Error(
		'church_connector_integration_unpublished_changes',
		$message,
		array(
			'status'        => 409,
			'pending_areas' => $areas,
			'edit_url'      => $url,
		)
	);
}

/** Native choice rows also contain IDs and settings absent from the AI value/label list. */
function choice_grids( array $item ): array {
	$grids = array();
	foreach ( $item['raw']->groups ?? array() as $tab ) {
		foreach ( $tab->sections as $section ) {
			foreach ( $section->fields as $field ) {
				if ( ! empty( $field->meta->data_source_id ) ) {
					$grids[ $field->id ]['data_source_id'] = $field->meta->data_source_id;
				}
				foreach ( (array) ( $field->meta ?? array() ) as $key => $value ) {
					if ( str_starts_with( $key, 'data_grid' ) && isset( $value->groups, $value->columns ) ) {
						$grids[ $field->id ][ $key ] = $value;
					}
				}
			}
		}
	}
	return $grids;
}

function review_choice_edits( array $design, array $original, array $grids ): array|\WP_Error {
	$fields = nodes( $original, 'field' );
	foreach ( $design['groups'] as &$tab ) {
		foreach ( $tab['sections'] as &$section ) {
			foreach ( $section['fields'] as &$field ) {
				if ( ! isset( $field['meta']['options'] ) ) {
					continue;
				}
				$id = $field['id'];
				if ( I\canonical( $field['meta']['options'] ) === I\canonical( $fields[ $id ]['meta']['options'] ?? null ) ) {
					unset( $field['meta']['options'] );
					continue;
				}
				$allowed = choice_update_supported( $grids[ $id ] ?? array() );
				if ( is_wp_error( $allowed ) ) {
					return $allowed;
				}
			}
			unset( $field );
		}
		unset( $section );
	}
	unset( $tab );
	return $design;
}

/** The native option writer rebuilds a simple grid with consecutive IDs and two columns at most. */
function choice_update_supported( array $grids ): true|\WP_Error {
	if ( ! empty( $grids['data_source_id'] ) ) {
		return I\error( 'choice_grid', 'This field gets its options from a native data source. Review its options in WS Form.', 409 );
	}
	foreach ( $grids as $grid ) {
		$simple = 1 === count( $grid->groups ) && count( $grid->columns ) >= 1 && count( $grid->columns ) <= 2;
		foreach ( $grid->groups[0]->rows ?? array() as $index => $row ) {
			if ( $index + 1 !== (int) $row->id || array_diff( array_keys( (array) $row ), array( 'id', 'data' ) ) ) {
				$simple = false;
				break;
			}
		}
		if ( ! $simple ) {
			return I\error( 'choice_grid', 'These options have native row IDs or settings that the simplified editor cannot preserve. Review option changes in WS Form.', 409 );
		}
	}
	return true;
}

/**
 * Validate the form and structural IDs even when a helper is called directly.
 *
 * @param array $target    Internal form target.
 * @param mixed $operation Public operation name.
 * @param array $changes   Submitted or approved changes.
 */
function form_operation( array $target, mixed $operation, array $changes ): ?Operation {
	$op = Operation::parse( $operation );
	if ( null === $op || ! I\valid_target( $target ) || 'ws-form' !== $target['provider']
		|| ( Operation::Create === $op ) !== ( 0 === $target['id'] ) || ! $op->valid_node_ids( $changes ) ) {
		return null;
	}
	return $op;
}

function prepare( array $target, array $item, mixed $operation, array $changes ) {
	$op = form_operation( $target, $operation, $changes );
	if ( null === $op ) {
		return I\error( 'operation', 'Choose a supported WS Form operation.' );
	}
	$ok = permission( $operation );
	if ( is_wp_error( $ok ) ) {
		return $ok;
	}
	if ( ! empty( $item['data']['auto_publish'] ) && ( $item['data']['status'] ?? '' ) === 'publish' && ! \WS_Form_Common::can_user( 'publish_form' ) ) {
		return I\error( 'forbidden', 'Changing this automatically published form also requires publish_form permission.', 403 );
	}
	if ( edit_publication_conflict( $item, $operation ) ) {
		return unpublished_changes_error( $item, $target['id'] );
	}
	if ( Operation::Create === $op ) {
		$silent = $changes['no_email'] ?? false;
		if ( ! isset( $changes['design'] ) || array_diff( array_keys( $changes ), array( 'design', 'no_email' ) ) || ! is_bool( $silent ) || ( array_key_exists( 'no_email', $changes ) && null === $changes['no_email'] ) ) {
			return I\error( 'fields', 'Create a form using a design and optional no_email boolean.' );
		}
		$clean = validate_design( $changes['design'], true );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		return array(
			'changes' => array(
				'design'   => $clean,
				'no_email' => $silent,
			),
			'diff'    => array(
				'design'  => array(
					'before' => null,
					'after'  => creation_layout( $clean ),
				),
				'actions' => array(
					'before' => null,
					'after'  => creation_actions( $silent ),
				),
				'routes'  => array(
					'before' => null,
					'after'  => array(),
				),
			),
			'warning' => 'Creates a draft including the standard WS Form consent checkbox and Submit button shown in the design. Save Submission stores entries. Publishing requires a separate approval.',
		);
	}
	if ( Operation::Publish === $op || Operation::Unpublish === $op ) {
		if ( $changes ) {
			return I\error( 'fields', 'Publishing operations do not accept design changes.' );
		}
		$publication = array(
			'before' => array(
				'status'     => $item['data']['status'],
				'state_hash' => I\fingerprint( $item['state'] ),
			),
			'after'  => 'Remove the published form; retain its draft design',
		);
		$warning     = 'Unpublishing removes the visitor-facing form and keeps its draft.';
		if ( Operation::Publish === $op ) {
			$guard = publication_guard( $item );
			if ( is_wp_error( $guard ) ) {
				return $guard; }
			$publication['snapshot'] = $guard;
			$publication['after']    = 'Publish the current draft design';
			$publication['review']   = array(
				'form_id'           => $target['id'],
				'form_label'        => $item['data']['label'],
				'edit_url'          => admin_url( 'admin.php?page=ws-form-edit&id=' . $target['id'] ),
				'connector_shows'   => array( 'Form title, tabs, sections and fields', 'Selected form settings: label_render_off, submit_on_enter, invalid_field_focus' ),
				'review_in_ws_form' => array( 'Unsupported actions or notification destinations', 'Unsupported conditional rules', 'Other native form and field settings outside the private review' ),
			);

			$warning  = 'This publishes the entire saved draft. Show the form name, ID and editor link. Use get-integration-item for its layout and supported settings. Use private_review for actions, notification destinations and conditional rules. Check unsupported and other native settings in that editor before approving publication.';
			$warning .= ' ' . implode( ' ', $item['data']['audit']['warnings'] ?? array() );
		}
		return array(
			'changes' => array(),
			'diff'    => array( 'publication' => $publication ),
			'warning' => $warning,
		);
	}
	$publication = 'publish' === $item['data']['status'] && $item['data']['auto_publish']
		? 'Applying this edit immediately publishes the reviewed change to the current public form.'
		: 'Applying this edit saves the draft design only.';
	if ( Operation::Update === $op ) {
		if ( array_keys( $changes ) === array( 'configuration' ) && is_array( $changes['configuration'] ) ) {
			return preview_configuration( $item, $changes['configuration'], $publication );
		}
		if ( ! $changes || array_diff( array_keys( $changes ), array( 'label', 'design', 'settings' ) ) ) {
			return I\error( 'fields', 'Update label, design or the documented form settings.' );
		}
		$clean = array();
		if ( isset( $changes['label'] ) ) {
			$valid = I\validate_fields( array( 'label' => $changes['label'] ), schema()['update'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$clean['label'] = sanitize_text_field( $changes['label'] );
		}
		if ( isset( $changes['design'] ) ) {
			$valid = validate_design( $changes['design'], false, $item['data']['design'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			if ( isset( $clean['label'] ) && $valid['label'] !== $clean['label'] ) {
				return I\error( 'label', 'The top-level label and design label must agree.' );
			}
			$clean['design'] = $valid;
		}
		if ( isset( $clean['design'] ) ) {
			$checked = review_choice_edits( $clean['design'], $item['data']['design'], choice_grids( $item ) );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		if ( isset( $changes['settings'] ) ) {
			if ( ! is_array( $changes['settings'] ) ) {
				return I\error( 'settings', 'Use a settings object.' );
			}
			$valid = I\validate_fields( $changes['settings'], schema()['settings'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$clean['settings'] = array_replace( $item['data']['settings'], $valid );
		}
		return array(
			'changes' => $clean,
			'diff'    => I\diff( $item['data'], $clean ),
			'warning' => $publication,
		);
	}
	$node    = $op->node_kind();
	$kind    = $node->value;
	$action  = $op->verb();
	$schema  = array(
		'id'        => array(
			'type'    => 'integer',
			'minimum' => 1,
		),
		'parent_id' => array(
			'type'    => 'integer',
			'minimum' => 1,
		),
		'before_id' => array(
			'type'    => 'integer',
			'minimum' => 0,
		),
		'label'     => array(
			'type'      => 'string',
			'minLength' => 1,
			'maxLength' => 300,
		),
		'type'      => array(
			'type' => 'string',
			'enum' => ai()->get_field_type_ids(),
		),
		'meta'      => array( 'type' => 'object' ),
	);
	$allowed = 'add' === $action ? ( 'tab' === $kind ? array( 'label', 'before_id' ) : array( 'parent_id', 'label', 'before_id', ...( 'field' === $kind ? array( 'type', 'meta' ) : array() ) ) ) : ( 'delete' === $action ? array( 'id' ) : array( 'id', 'label', ...( 'field' === $kind ? array( 'meta' ) : array() ) ) );
	$valid   = I\validate_fields( $changes, array_intersect_key( $schema, array_flip( $allowed ) ) );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	if ( 'add' === $action && ( ! isset( $valid['label'] ) || ( 'tab' !== $kind && ! isset( $valid['parent_id'] ) ) || ( 'field' === $kind && ! isset( $valid['type'] ) ) ) ) {
		return I\error( 'fields', 'The structural addition requires its label, parent and field type where applicable.' );
	}
	if ( isset( $valid['label'] ) ) {
		$valid['label'] = sanitize_text_field( $valid['label'] );
	}
	$all = nodes( $item['data']['design'], $kind );
	if ( 'add' !== $action && ! isset( $all[ $valid['id'] ?? 0 ] ) ) {
		return I\error( 'parent', 'The target item must belong to this form.' );
	}
	if ( 'add' === $action && 'tab' !== $kind && ! isset( nodes( $item['data']['design'], 'field' === $kind ? 'section' : 'tab' )[ $valid['parent_id'] ] ) ) {
		return I\error( 'parent', 'Choose a parent that belongs to this form.' );
	}
	if ( ! empty( $valid['before_id'] ) ) {
		$siblings = $node->siblings( $item['data']['design'], $valid['parent_id'] ?? 0 );
		if ( ! in_array( $valid['before_id'], array_column( $siblings, 'id' ), true ) ) {
			return I\error( 'parent', 'The insertion sibling must belong to the same parent.' );
		}
	}
	if ( 'update' === $action && ! isset( $valid['label'] ) && empty( $valid['meta'] ) ) {
		return I\error( 'fields', 'Supply a label or editable field metadata for this update.' );
	}
	if ( isset( $valid['meta'] ) ) {
		$clean_meta = Operation::UpdateField === $op ? field_changes( $valid['meta'], $all[ $valid['id'] ], $item['data']['configuration']['fields'][ $valid['id'] ] ?? array() ) : meta( $valid['meta'], 'add' === $action );
		if ( is_wp_error( $clean_meta ) ) {
			return $clean_meta;
		}
		$valid['meta'] = $clean_meta;
	}
	if ( Operation::UpdateField === $op && isset( $valid['meta']['options'] ) ) {
		if ( I\canonical( $valid['meta']['options'] ) === I\canonical( $all[ $valid['id'] ]['meta']['options'] ?? null ) ) {
			unset( $valid['meta']['options'] );
		} else {
			$allowed = choice_update_supported( choice_grids( $item )[ $valid['id'] ] ?? array() );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		}
	}

	return array(
		'changes' => $valid,
		'diff'    => array(
			$operation => array(
				'before' => 'add' === $action ? null : array_merge_recursive( $all[ $valid['id'] ], Operation::UpdateField === $op ? array( 'meta' => $item['data']['configuration']['fields'][ $valid['id'] ] ?? array() ) : array() ),
				'after'  => 'delete' === $action ? null : $valid,
			),
		),
		'warning' => 'delete' === $action ? $publication . ' Removing this item may also change WS Form actions or conditional rules that refer to it.' : $publication,
	);
}

/**
 * Veto an unreviewed visitor snapshot at the native database write.
 *
 * @param object $form Native WS Form model being published.
 * @param array  $item Approved draft state and previous publication details.
 * @return true|\WP_Error Native completion or a refusal including any recovery failure.
 * @throws \Throwable When the provider fails independently of the snapshot veto.
 */
function publish_reviewed( $form, array $item ): true|\WP_Error {
	global $wpdb;
	$expected = publication_hash( $item['state'] );
	$stack    = array();
	$pending  = null;
	$attempt  = null;
	$capture  = static function ( $form_data ) use ( &$stack, $form ) {
		// Keep the actual object that WS Form serializes. It ignores filter return values.
		$stack[] = is_object( $form_data ) && (int) ( $form_data->id ?? 0 ) === (int) $form->id ? array( $form_data, $form_data->date_publish ?? null ) : array( null, null );
		return $form_data;
	};
	$ready    = static function ( $value ) use ( &$stack, &$pending, &$attempt ) {
		list( $pending, $attempt ) = array_pop( $stack );
		return $value;
	};
	$prefix   = 'UPDATE `' . $wpdb->prefix . 'wsf_form` SET `published` = ';
	$suffix   = ' WHERE `id` = ' . (int) $form->id;
	$stopped  = false;
	$veto     = static function ( $query ) use ( &$pending, &$stopped, $expected, $prefix, $suffix ) {
		if ( ! is_string( $query ) || ! str_starts_with( $query, $prefix ) || ! str_ends_with( $query, $suffix ) ) {
			return $query;
		}
		// An empty query makes wpdb return false and lets the vendor handle its failed write
		// after WordPress has left the filter. No unreviewed version or post-publication event.
		try {
			$verified = $pending && null !== $expected && publication_hash( json_array( $pending ) ) === $expected;
		} catch ( \Throwable ) {
			// A snapshot supplied by an extension could not be serialised. Veto the native write.
			$verified = false;
		}
		if ( $verified ) {
			return $query;
		}
		$stopped = true;
		return '';
	};
	add_filter( 'wsf_form_publish', $capture, PHP_INT_MIN );
	add_filter( 'wsf_form_publish', $ready, PHP_INT_MAX );
	add_filter( 'query', $veto, PHP_INT_MAX );
	try {
		$form->db_publish();
	} catch ( \Throwable $exception ) {
		if ( ! $stopped ) {
			throw $exception;
		}
	} finally {
		remove_filter( 'query', $veto, PHP_INT_MAX );
		remove_filter( 'wsf_form_publish', $capture, PHP_INT_MIN );
		remove_filter( 'wsf_form_publish', $ready, PHP_INT_MAX );
	}
	if ( ! $stopped ) {
		return true;
	}
	// Native publication sets its date/status before snapshot validation. Undo that update
	// only if the same attempt and prior visitor copy are still current.
	$where = array(
		'id'                 => $form->id,
		'status'             => 'publish',
		'date_publish'       => $attempt,
		'published_checksum' => $item['state']['published_checksum'] ?? '',
	);
	if ( 'draft' === $item['data']['status'] ) {
		$where['published'] = '';
	}
	$restored = $wpdb->update(
		$wpdb->prefix . 'wsf_form',
		array(
			'status'       => $item['data']['status'],
			'date_publish' => $item['state']['date_publish'] ?? null,
		),
		$where
	);
	if ( false === $restored ) {
		return I\error( 'readback', 'WS Form refused the unreviewed publication. Its prior publication status could not be restored. Inspect the form.', 502 );
	}
	return I\error( 'stale', 'The native form changed during publication. Review its current design before publishing.', 409 );
}

function write( array $target, array $item, mixed $operation, array $changes ) {
	$op = form_operation( $target, $operation, $changes );
	if ( null === $op || ( Operation::Create === $op && ! is_array( $changes['design'] ?? null ) )
		|| ( $changes && ( Operation::Publish === $op || Operation::Unpublish === $op ) ) ) {
		return I\error( 'operation', 'Choose a supported WS Form operation and target.' );
	}
	$check = permission( $operation );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	if ( ! empty( $item['data']['auto_publish'] ) && ( $item['data']['status'] ?? '' ) === 'publish' && ! \WS_Form_Common::can_user( 'publish_form' ) ) {
		return I\error( 'forbidden', 'Automatic publication requires publish_form permission.', 403 );
	}
	if ( Operation::Create === $op ) {
		return create_form( $target, $changes['design'], $changes['no_email'] );
	}
	// Claiming an approval runs hooks, including the native editor's first publication.
	$current = I\read( $target );
	if ( is_wp_error( $current ) ) {
		return $current;
	}
	if ( edit_publication_conflict( $current, $operation ) ) {
		return unpublished_changes_error( $current, $target['id'] );
	}
	if ( $current['state_hash'] !== $item['state_hash'] ) {
		return I\error( 'stale', 'The form or its publication setting changed during approval. Preview the edit again.', 409 );
	}

	if ( Operation::Unpublish !== $op && 'publish' === $item['data']['status'] && $item['data']['auto_publish'] ) {
		$guard = publication_guard( $current );
		if ( is_wp_error( $guard ) ) {
			return $guard; }
	}
	$id      = $target['id'];
	$form    = model( $id );
	$success = array(
		'id'                      => $id,
		'native_result_read_back' => true,
	);
	if ( Operation::Unpublish === $op ) {
		$form->db_draft();
		if ( 'draft' !== $form->db_read()->status || false !== $form->db_read_published() ) {
			return I\error( 'readback', 'WS Form did not unpublish the form.', 502 );
		}
		return $success;
	}
	$expected = $item;
	if ( Operation::Publish !== $op ) {
		$expected = save_reviewed_edit( $target, $item, $operation, $changes );
		if ( is_wp_error( $expected ) ) {
			return $expected;
		}
		if ( $expected['data']['status'] !== $item['data']['status'] ||
			$expected['state']['published_checksum'] !== $item['state']['published_checksum'] ||
			( 'publish' === $item['data']['status'] && $expected['data']['auto_publish'] !== $item['data']['auto_publish'] ) ) {
			return I\error( 'readback', 'The publication status or visitor copy changed while WS Form saved the edit. Inspect the form.', 502 );
		}
		if ( 'publish' !== $item['data']['status'] || ! $item['data']['auto_publish'] ) {
			return $success;
		}
		if ( $expected['state']['public_design_hash'] !== $item['state']['public_design_hash'] ) {
			return I\error( 'readback', 'The visitor copy changed while WS Form saved the edit. Inspect the form.', 502 );
		}
		if ( ! review_saved_scope( $item, $expected, $operation, $changes ) ) {
			return I\error( 'readback', 'Other native design values changed while WS Form saved the draft. Review those changes before publishing.', 502 );
		}
	}
	$guard = publication_guard( $expected );
	if ( is_wp_error( $guard ) ) {
		return $guard; }
	$result = publish_reviewed( $form, $expected );
	if ( is_wp_error( $result ) ) {
		if ( Operation::Publish !== $op ) {
			return I\error( 'readback', 'WS Form saved the draft edit but refused its automatic publication. Inspect the draft and the visitor copy.', 502 );
		}
		return $result;
	}
	$published = $form->db_read_published();
	$hash      = publication_hash( $expected['state'] );
	if ( 'publish' !== $form->db_read()->status || ! $published || null === $hash || publication_hash( json_array( $published ) ) !== $hash ) {
		return I\error( 'readback', 'WS Form’s visitor-facing copy differs from the reviewed design. Inspect the published form.', 502 );
	}
	return $success;
}

/** Compare untouched native values, including data hidden from the simplified editor. */
function review_saved_scope( array $before, array $after, mixed $operation, array $changes ): bool {
	$op    = Operation::parse( $operation );
	$edits = array();
	if ( Operation::Update === $op && isset( $changes['configuration'] ) ) {
		$patch = configuration_patch( $before['state'], $changes['configuration'] );
		if ( is_wp_error( $patch ) ) {
			return false;}
		$before['state']['meta'] = $patch + $before['state']['meta'];
	}
	if ( Operation::Update === $op ) {
		$edits['form'][ $before['state']['id'] ] = array(
			'label' => ( $changes['label'] ?? $changes['design']['label'] ?? $before['data']['label'] ) !== $before['data']['label'],
			'meta'  => $changes['settings'] ?? array(),
		);
		if ( isset( $changes['design'] ) ) {
			foreach ( array( 'tab', 'section', 'field' ) as $kind ) {
				$original = nodes( $before['data']['design'], $kind );
				foreach ( nodes( $changes['design'], $kind ) as $id => $node ) {
					$edits[ $kind ][ $id ] = array(
						'label' => $original[ $id ]['label'] !== $node['label'],
						'meta'  => array_filter(
							$node['meta'] ?? array(),
							static fn( $key ) => I\canonical( $original[ $id ]['meta'][ $key ] ?? null ) !== I\canonical( $node['meta'][ $key ] ),
							ARRAY_FILTER_USE_KEY
						),
					);
				}
			}
		}
	} else {
		$node = $op?->node_kind();
		if ( null === $node || ! $op->valid_node_ids( $changes ) ) {
			return false;
		}
		$verb = $op->verb();
		$kind = $node->value;
		$id   = $changes['id'] ?? null;
		if ( 'add' === $verb ) {
			$new = array_diff_key( nodes( $after['data']['design'], $kind ), nodes( $before['data']['design'], $kind ) );
			if ( 1 !== count( $new ) ) {
				return false;
			}
			$id       = array_key_first( $new );
			$siblings = $node->siblings( $after['data']['design'], $changes['parent_id'] ?? 0 );
			$ids      = array_column( $siblings, 'id' );
			$index    = array_search( $id, $ids, true );
			if ( false === $index || ( $ids[ $index + 1 ] ?? 0 ) !== ( $changes['before_id'] ?? 0 ) ) {
				return false;
			}
		}
		$edits[ $kind ][ $id ] = array(
			'omit'  => 'update' !== $verb,
			'label' => isset( $changes['label'] ),
			'meta'  => $changes['meta'] ?? array(),
		);
	}

	$stable = static function ( array $state ) use ( $edits ): string {
		$form = array_intersect_key( $state, array_flip( array( 'id', 'label', 'groups', 'meta' ) ) );
		unset( $form['meta']['tab_index'], $form['meta']['breakpoint'] );
		return I\fingerprint( untouched_node( $form, 'form', $edits ) );
	};
	return $stable( $before['state'] ) === $stable( $after['state'] );
}

/** Keep native order and parentage while excluding only the approved node and metadata changes. */
function untouched_node( array $node, string $kind, array $edits ): ?array {
	$allowed = $edits[ $kind ][ $node['id'] ] ?? array();
	if ( ! empty( $allowed['omit'] ) ) {
		return null;
	}
	// Native saves renumber siblings and update field timestamps. Array order retains placement.
	unset( $node['sort_index'], $node['date_updated'] );
	if ( ! empty( $allowed['label'] ) ) {
		unset( $node['label'] );
	}
	foreach ( $allowed['meta'] ?? array() as $key => $value ) {
		if ( 'widths' === $key ) {
			foreach ( ai()->breakpoint_widths_parse( array( 'widths' => $value ) ) ?? array() as $breakpoint => $width ) {
				unset( $node['meta'][ 'breakpoint_size_' . $breakpoint ] );
			}
		} elseif ( 'options' === $key && isset( $node['type'] ) ) {
			// The native grid writer rebuilds its columns and resets two mappings.
			$grid               = new \WS_Form_Data_Grid();
			$grid->field_object = (object) array( 'type' => $node['type'] );
			unset( $node['meta'][ $grid->get_meta_key() ], $node['meta'][ $grid->get_column_mapping_meta_key( 'label' ) ], $node['meta'][ $grid->get_column_mapping_meta_key( 'parse_variable' ) ] );
		}
		unset( $node['meta'][ $key ] );
	}
	$children = array(
		'form'    => array( 'groups', 'tab' ),
		'tab'     => array( 'sections', 'section' ),
		'section' => array( 'fields', 'field' ),
	);
	if ( isset( $children[ $kind ] ) ) {
		list( $key, $child_kind ) = $children[ $kind ];
		$result                   = array();
		foreach ( $node[ $key ] as $child ) {
			$value = untouched_node( $child, $child_kind, $edits );
			if ( null !== $value ) {
				$result[] = $value;
			}
		}
		$node[ $key ] = $result;
	}
	return $node;
}

/** Save and verify a native draft before releasing any visitor-facing copy. */
function save_reviewed_edit( array $target, array $item, string $operation, array $changes ) {
	$id = $target['id'];
	// The native editor checks publish_auto at each checksum. Save and verify
	// all parts of one approved edit before a single guarded publication.
	$defer = static function ( $value, $key ) use ( $id ) {
		if ( 'publish_auto' === $key && $value ) {
			// WS Form does not pass the form ID to its option filter. Scope this
			// override to the target checksum, preserving other forms and option reads.
			$trace = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 6 );
			foreach ( $trace as $index => $call ) {
				if ( 'option_get' === $call['function'] && 'WS_Form_Common' === ( $call['class'] ?? '' ) ) {
					$caller = $trace[ $index + 1 ] ?? array();
					if ( 'db_checksum' === ( $caller['function'] ?? '' ) && ( $caller['object'] ?? null ) instanceof \WS_Form_Form && (int) $caller['object']->id === $id ) {
						return false;
					}
					break;
				}
			}
		}
		return $value;
	};
	add_filter( 'wsf_option_get', $defer, PHP_INT_MAX, 2 );
	try {
		return write_draft( $target, $item, $operation, $changes );
	} finally {
		remove_filter( 'wsf_option_get', $defer, PHP_INT_MAX );
	}
}

function write_draft( array $target, array $item, mixed $operation, array $changes ) {
	$op = form_operation( $target, $operation, $changes );
	if ( null === $op || Operation::Create === $op || Operation::Publish === $op || Operation::Unpublish === $op ) {
		return I\error( 'operation', 'Choose a supported WS Form draft edit.' );
	}
	$node = $op->node_kind();
	$id   = $target['id'];
	$ai   = ai( $id );
	$form = model( $id );
	if ( Operation::Update === $op ) {
		if ( isset( $changes['design'] ) ) {
			$preserved = choice_grids( $item );
			$design    = review_choice_edits( $changes['design'], $item['data']['design'], $preserved );
			if ( is_wp_error( $design ) ) {
				return $design;
			}
			foreach ( nodes( $design, 'field' ) as $field ) {
				if ( isset( $field['meta']['options'] ) ) {
					unset( $preserved[ $field['id'] ] );
				}
			}
			$ai->form_update_json( wp_json_encode( $design ) );
		}
		if ( isset( $changes['label'] ) || isset( $changes['settings'] ) || isset( $changes['configuration'] ) ) {
			$raw = $form->db_read( true, false );
			if ( isset( $changes['configuration'] ) ) {
				$patch = configuration_patch( $item['state'], $changes['configuration'] );
				if ( is_wp_error( $patch ) ) {
					return $patch;}
				foreach ( $patch as $key => $value ) {
					$raw->meta->{$key} = is_array( $value ) ? json_decode( wp_json_encode( $value ) ) : $value;}
			}
			if ( isset( $changes['label'] ) ) {
				$raw->label = $changes['label'];
			}
			// Preserve all untouched form metadata and action settings server-side.
			foreach ( $changes['settings'] ?? array() as $key => $value ) {
				$raw->meta->{$key} = $value ? 'on' : '';
			}
			$form->db_update_from_object( $raw, false, false, false );
			$form->db_checksum();
		}
	} else {
		$label   = $changes['label'] ?? ( 'update' === $op->verb() ? ( nodes( $item['data']['design'], $node->value )[ $changes['id'] ]['label'] ?? '' ) : '' );
		$meta    = $changes['meta'] ?? array();
		$node_id = $changes['id'] ?? 0;
		$before  = $changes['before_id'] ?? 0;
		match ( $op ) {
			Operation::AddField => add_field( $ai, $changes['parent_id'], $label, $changes['type'], $meta, $before ),
			Operation::UpdateField => update_field( $ai, $node_id, $label, $meta ),
			Operation::AddSection => $ai->section_add( $changes['parent_id'], $label, $before ),
			Operation::UpdateSection => $ai->section_update( $node_id, $label ),
			Operation::DeleteSection => $ai->section_delete( $node_id ),
			Operation::AddTab => $ai->tab_add( $label, $before ),
			Operation::UpdateTab => $ai->tab_update( $node_id, $label ),
			Operation::DeleteTab => $ai->tab_delete( $node_id ),
			Operation::DeleteField => delete_field( $id, $node_id ),
		};
	}
	$after = read( array_replace( $target, array( 'id' => $id ) ) );
	if ( is_wp_error( $after ) ) {
		return $after;
	}
	if ( isset( $changes['label'] ) && Operation::Update === $op && $after['data']['label'] !== $changes['label'] ) {
		return I\error( 'readback', 'The form label did not match the approved value.', 502 );
	}
	if ( Operation::Update === $op ) {
		if ( isset( $preserved ) && I\fingerprint( $preserved ) !== I\fingerprint( array_intersect_key( choice_grids( $after ), $preserved ) ) ) {
			return I\error( 'readback', 'Other native option rows changed while WS Form saved the design. Inspect the saved form.', 502 );
		}
		foreach ( $changes['settings'] ?? array() as $key => $value ) {
			if ( $after['data']['settings'][ $key ] !== $value ) {
				return I\error( 'readback', 'An approved form setting was not saved.', 502 );
			}
		}
		if ( isset( $changes['design'] ) && ! design_matches( $changes['design'], $after['data']['design'] ) ) {
			return I\error( 'readback', 'The saved design differs from the approved design. Inspect before retrying.', 502 );
		}
	}
	if ( ( isset( $changes['configuration'] ) || Operation::UpdateField === $op ) && ! review_saved_scope( $item, $after, $operation, $changes ) ) {
		return I\error( 'readback', 'The saved configuration or layout differed from the review. Inspect the draft before retrying.', 502 );
	}
	if ( null !== $node ) {
		$action       = $op->verb();
		$kind         = $node->value;
		$actual       = array();
		$before_nodes = nodes( $item['data']['design'], $kind );
		$after_nodes  = nodes( $after['data']['design'], $kind );
		if ( 'delete' === $action && isset( $after_nodes[ $changes['id'] ] ) ) {
			return I\error( 'readback', 'The form design item was not removed.', 502 );
		}
		if ( 'update' === $action ) {
			$actual = $after_nodes[ $changes['id'] ] ?? array();
		} elseif ( 'add' === $action ) {
			$new = array_diff_key( $after_nodes, $before_nodes );
			if ( count( $new ) !== 1 ) {
				return I\error( 'readback', 'WS Form did not return one new design item.', 502 );
			}
			$actual = array_first( $new );
		}
		if ( 'delete' !== $action ) {
			foreach ( array( 'label', 'type' ) as $key ) {
				if ( isset( $changes[ $key ] ) && ( $actual[ $key ] ?? null ) !== $changes[ $key ] ) {
						return I\error( 'readback', 'A design item did not match the approved value.', 502 );
				}
			}
			if ( isset( $changes['meta'] ) && ! meta_matches( $changes['meta'], ( $actual['meta'] ?? array() ) + ( $after['data']['configuration']['fields'][ $actual['id'] ] ?? array() ) ) ) {
				return I\error( 'readback', 'An approved field property was not saved.', 502 );
			}
		}
	}
	return $after;
}

function creation_field_limit(): int {
	$ai = ai();
	return max( 0, min( 100, (int) apply_filters( 'wsf_create_from_json_max_fields', $ai::CREATE_FROM_JSON_MAX_FIELDS ) ) );
}

function creation_defaults(): array {
	$submit = ( new \WS_Form_Field() )->db_field_type_config( 'submit' );
	return array(
		'label'  => __( 'Section', 'ws-form' ),
		'fields' => array(
			array(
				'type'  => 'checkbox',
				'label' => __( 'GDPR', 'ws-form' ),
			),
			array(
				'type'  => 'submit',
				'label' => $submit['label_default'] ?? __( 'Field', 'ws-form' ),
			),
		),
	);
}

/** Include the native consent and submit fields in the preview and the saved-layout check. */
function creation_layout( array $design ): array {
	$group    = array_key_last( $design['groups'] );
	$defaults = creation_defaults();
	if ( 0 === $group && 1 === count( $design['groups'][0]['sections'] ) ) {
		$design['groups'][0]['sections'][0]['fields'] = array_merge( $design['groups'][0]['sections'][0]['fields'], $defaults['fields'] );
	} else {
		$design['groups'][ $group ]['sections'][] = $defaults;
	}
	return $design;
}

/**
 * Read the status again after native import and editor callbacks.
 *
 * @param \WS_Form_Form $form Native model for the new form.
 * @phpstan-impure
 */
function still_draft( \WS_Form_Form $form ): bool {
	return 'draft' === ( $form->db_read()->status ?? '' );
}

/**
 * Use the native layout builder because the JSON importer always adds email.
 *
 * @param int   $id Allocated form.
 * @param array $design Reviewed import.
 */
function silent_layout( int $id, array $design ): void {
	$ai     = ai( $id );
	$fields = array();
	$layout = array();
	$source = json_decode( wp_json_encode( $design ) );
	foreach ( $source->groups as $g => $group ) {
		$key                               = 'group_' . $g;
		$layout['group_meta_data'][ $key ] = array( 'label' => $group->label );
		foreach ( $group->sections as $s => $section ) {
			$settings = array(
				'label' => $section->label,
				'ai_id' => $s + 1,
			);
			$width    = $ai->breakpoint_width_factor_from( $section );
			if ( null !== $width ) {
				$settings['width_factor'] = $width;
			}
			if ( isset( $section->meta->label_render ) ) {
				$settings['label_render'] = $section->meta->label_render;
			}
			$layout['section_meta_data'][ $key ][ 'section_' . $s ] = $settings + $ai->breakpoint_widths_to_meta( $ai->breakpoint_widths_parse( $section ) );
			foreach ( $section->fields as $f => $field ) {
				$meta     = (array) ( $field->meta ?? array() );
				$fields[] = array(
					'id'            => $field->id,
					'type'          => $field->type,
					'label'         => $field->label,
					'label_field'   => $field->label,
					'required'      => \WS_Form_Common::is_true( $meta['required'] ?? '' ),
					'default_value' => $meta['default_value'] ?? '',
					'placeholder'   => $meta['placeholder'] ?? '',
					'help'          => $meta['help'] ?? '',
					'pattern'       => '',
					'input_mask'    => false,
					'visible'       => true,
					'width_factor'  => $meta['width_factor'] ?? 1,
					'meta'          => $ai->breakpoint_widths_prepare_field_meta( $field ),
					'group_index'   => $g,
					'section_index' => $s,
					'sort_index'    => $f,
				);
			}
		}
	}
	$row      = array(
		'id'       => 1,
		'required' => 'on',
		'data'     => array( __( 'I consent to #blog_name storing my submitted information so they can respond to my inquiry', 'ws-form' ) ),
	);
	$controls = array(
		'opt_in_field' => array(
			'type'  => 'checkbox',
			'label' => __( 'GDPR', 'ws-form' ),
			'meta'  => array( 'data_grid_checkbox' => \WS_Form_Common::build_data_grid_meta( 'data_grid_checkbox', false, false, array( $row ) ) ),
		),
		'submit'       => array( 'type' => 'submit' ),
	);
	\WS_Form_Action::update_form( $id, false, false, false, array( 'label' => $design['label'] ), $fields, $layout, $controls, array( 'message', 'database' ) );
}

/**
 * Describe exactly the permitted draft actions.
 *
 * @param bool $silent Omit mail.
 */
function creation_actions( bool $silent ): array {
	$actions = array();
	if ( ! $silent ) {
		$actions[] = array(
			'type'    => 'email',
			'enabled' => true,
			'to'      => array( '#blog_admin_email' ),
			'cc'      => array(),
			'bcc'     => array(),
		);
	}
	$actions[] = array(
		'type'    => 'message',
		'enabled' => true,
	);
	$actions[] = array(
		'type'    => 'database',
		'enabled' => true,
	);
	return $actions;
}

/**
 * Reject extra routes and unapproved actions.
 *
 * @param array $item Fresh native item.
 * @param bool  $silent Omit mail.
 */
function actions_match( array $item, bool $silent ): bool {
	$meta   = json_array( $item['raw'] )['meta'];
	$config = $item['data']['configuration'];
	if ( $config['routes'] || ! is_array( $meta['conditional']['groups'] ?? null ) || ! is_array( $meta['action']['groups'] ?? null ) || 1 !== count( $meta['action']['groups'] ) ) {
		return false;
	}
	foreach ( $meta['conditional']['groups'] as $group ) {
		if ( array() !== ( $group['rows'] ?? null ) ) {
			return false;
		}
	}
	$actual = array();
	foreach ( $config['actions'] as $action ) {
		$entry = array_intersect_key( $action, array_flip( array( 'type', 'enabled' ) ) );
		if ( 'email' === $action['type'] ) {
			foreach ( array( 'to', 'cc', 'bcc' ) as $key ) {
				$entry[ $key ] = $action['values'][ $key ] ?? array();
			}
		}
		$actual[] = $entry;
	}
	return creation_actions( $silent ) === $actual;
}

/**
 * Create one draft and report its allocated ID if a subsequent native step fails.
 *
 * @param array $target Validated creation target without a native form ID.
 * @param array $design Approved layout with temporary field references.
 * @param bool  $silent Omit mail.
 * @return array|\WP_Error Verified draft or a recovery message safe to show to the client.
 */
function create_form( array $target, array $design, bool $silent ): array|\WP_Error {
	$expected    = creation_layout( $design );
	$import      = $design;
	$field_count = 0;
	$editor_meta = array();
	foreach ( $design['groups'] as $group_index => $group ) {
		foreach ( $group['sections'] as $section_index => $section ) {
			foreach ( $section['fields'] as $field_index => $field ) {
				// Native import IDs are form-local references, never existing database IDs.
				$import['groups'][ $group_index ]['sections'][ $section_index ]['fields'][ $field_index ]['id'] = ++$field_count;
				// WS Form 1.12.20 saves these through its field editor, not its JSON importer.
				$meta = array_intersect_key( $field['meta'] ?? array(), array_flip( array( 'step', 'invalid_feedback' ) ) );
				if ( $meta ) {
					$editor_meta[] = array( $group_index, $section_index, $field_index, $meta );
				}
			}
		}
	}

	$form        = model();
	$failure     = static function ( string $reason ) use ( $form ): \WP_Error {
		$hint = $form->id ? sprintf( 'Inspect WS Form ID %d before creating another form. ', $form->id ) : '';
		return I\error( 'create', $hint . $reason, 502 );
	};
	$form->label = $design['label'];
	try {
		if ( $silent ) {
			$grid                 = json_array( \WS_Form_Config::get_meta_keys()['action']['default'] );
			$grid['groups']       = array(
				array(
					'id'   => 0,
					'rows' => array(),
				),
			);
			$form->meta['action'] = $grid;
		}
		$id = (int) $form->db_create( false );
		if ( $id < 1 || ! still_draft( $form ) ) {
			return $failure( 'WS Form could not initialise the draft.' );
		}
		$target['id'] = $id;
		$ai           = ai( $id );
		if ( $silent ) {
			silent_layout( $id, $import );
		} else {
			$ai->form_create_json( wp_json_encode( $import ) );
		}
		$after = I\read( $target );
		if ( is_wp_error( $after ) || 'draft' !== $after['data']['status'] || ! design_matches( $expected, $after['data']['design'], false ) ) {
			return $failure( 'The saved draft layout differs from the approved layout or could not be read.' );
		}

		$edited = false;
		foreach ( $editor_meta as list( $group_index, $section_index, $field_index, $meta ) ) {
			$field = $after['data']['design']['groups'][ $group_index ]['sections'][ $section_index ]['fields'][ $field_index ];
			if ( ! meta_matches( $meta, $field['meta'] ?? array() ) ) {
				if ( ! still_draft( $form ) ) {
					return $failure( 'WS Form changed the draft’s publication status during creation.' );
				}
				$ai->field_update( $field['id'], '', $meta );
				$edited = true;
			}
		}
		if ( $edited ) {
			$after = I\read( $target );
		}
		if ( is_wp_error( $after ) || 'draft' !== $after['data']['status'] || false !== $form->db_read_published() || ! actions_match( $after, $silent ) || ! design_matches( $expected, $after['data']['design'] ) ) {
			return $failure( 'The saved draft differs from the approved design or actions, or could not be read.' );
		}
	} catch ( \Throwable ) {
		// Keep the recovery ID, but never forward a vendor exception containing private form data.
		return $failure( 'WS Form could not complete draft creation. Check the native form list before retrying.' );
	}
	return array(
		'id'                      => $id,
		'native_result_read_back' => true,
		'verified_item'           => I\public_item( $target, $after ),
	);
}

function delete_field( int $form_id, int $id ) {
	$field          = new \WS_Form_Field();
	$field->id      = $id;
	$field->form_id = $form_id;
	$result         = $field->db_delete();
	$field->db_checksum();
	return $result;
}

/** Compare the approved editable subset; native unedited defaults may be present. */
function meta_matches( array $expected, array $actual ): bool {
	foreach ( $expected as $key => $value ) {
		if ( 'widths' === $key ) {
			$wanted = ai()->breakpoint_widths_parse( array( 'widths' => $value ) ) ?? array();
			$saved  = ai()->breakpoint_widths_parse( array( 'widths' => $actual[ $key ] ?? array() ) ) ?? array();
			foreach ( $wanted as $breakpoint => $width ) {
				if ( ( $saved[ $breakpoint ] ?? null ) !== $width ) {
					return false;
				}
			}
		} elseif ( 'step' === $key && is_numeric( $value ) && is_numeric( $actual[ $key ] ?? null ) ) {
			if ( (float) $actual[ $key ] !== (float) $value ) {
				return false;
			}
		} elseif ( I\canonical( $actual[ $key ] ?? null ) !== I\canonical( $value ) ) {
			return false;
		}
	}
	return true;
}

function design_matches( array $expected, array $actual, bool $check_meta = true ): bool {
	foreach ( array( 'id', 'label', 'type' ) as $key ) {
		if ( isset( $expected[ $key ] ) && ( $actual[ $key ] ?? null ) !== $expected[ $key ] ) {
			return false;
		}
	}
	if ( $check_meta && isset( $expected['meta'] ) && ! meta_matches( $expected['meta'], $actual['meta'] ?? array() ) ) {
		return false;
	}
	foreach ( array( 'groups', 'sections', 'fields' ) as $key ) {
		if ( ! isset( $expected[ $key ] ) ) {
			continue;
		}
		if ( count( $expected[ $key ] ) !== count( $actual[ $key ] ?? array() ) ) {
			return false;
		}
		foreach ( $expected[ $key ] as $index => $node ) {
			if ( ! design_matches( $node, $actual[ $key ][ $index ], $check_meta ) ) {
				return false;
			}
		}
	}
	return true;
}

/** 1.12.20 needs an empty initial label to load native field defaults correctly. */
function add_field( \WS_Form_Form_AI $ai, int $section, string $label, string $type, array $meta, int $before ) {
	$created = $ai->field_add( $section, '', $type, $meta, $before );
	return $ai->field_update( (int) $created->id, $label, array() );
}
