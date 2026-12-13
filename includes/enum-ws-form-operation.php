<?php
/**
 * Supported WS Form edits and publication operations.
 *
 * @package ChurchWebsiteConnector
 */

declare(strict_types=1);

namespace ChurchWebsiteConnector\Integrations\Forms;

defined( 'ABSPATH' ) || exit;

/** The backing values, in this order, are part of the public capabilities and saved reviews. */
enum Operation: string {
	case Create        = 'create';
	case Update        = 'update';
	case Publish       = 'publish';
	case Unpublish     = 'unpublish';
	case AddField      = 'add_field';
	case UpdateField   = 'update_field';
	case DeleteField   = 'delete_field';
	case AddSection    = 'add_section';
	case UpdateSection = 'update_section';
	case DeleteSection = 'delete_section';
	case AddTab        = 'add_tab';
	case UpdateTab     = 'update_tab';
	case DeleteTab     = 'delete_tab';

	/**
	 * Accept only the documented string values.
	 *
	 * @param mixed $value Requested or stored operation.
	 */
	public static function parse( mixed $value ): ?self {
		return is_string( $value ) ? self::tryFrom( $value ) : null;
	}

	/** Structural edits select one kind of node. Whole-form operations select none. */
	public function node_kind(): ?NodeKind {
		return match ( $this ) {
			self::Create, self::Update, self::Publish, self::Unpublish => null,
			self::AddField, self::UpdateField, self::DeleteField => NodeKind::Field,
			self::AddSection, self::UpdateSection, self::DeleteSection => NodeKind::Section,
			self::AddTab, self::UpdateTab, self::DeleteTab => NodeKind::Tab,
		};
	}

	/** Extract the action only after the complete operation has been recognised. */
	public function verb(): string {
		return explode( '_', $this->value, 2 )[0];
	}

	/**
	 * Structural edits use existing positive IDs. Zero means append only for before_id.
	 *
	 * @param array $changes New or previously reviewed edit parameters.
	 */
	public function valid_node_ids( array $changes ): bool {
		$node = $this->node_kind();
		if ( null === $node ) {
			return true;
		}
		if ( 'add' !== $this->verb() ) {
			return is_int( $changes['id'] ?? null ) && $changes['id'] > 0;
		}
		return ( NodeKind::Tab === $node || ( is_int( $changes['parent_id'] ?? null ) && $changes['parent_id'] > 0 ) )
			&& ( ! array_key_exists( 'before_id', $changes ) || ( is_int( $changes['before_id'] ) && $changes['before_id'] >= 0 ) );
	}
}
