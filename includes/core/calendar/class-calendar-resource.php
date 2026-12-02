<?php
/** Calendar resource row model. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use InvalidArgumentException;
use CNWSBooking\Core\Resources\Resource;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Neutral row derived from one canonical resource. */
final class CalendarResource {
	/** @var Resource */ private $resource;
	/** @var int */ private $display_order;
	/** @var array */ private $metadata;

	public function __construct( Resource $resource, int $display_order = 0, array $metadata = array() ) {
		if ( $display_order < 0 ) {
			throw new InvalidArgumentException( 'Calendar resource display order cannot be negative.' );
		}
		$this->resource      = $resource;
		$this->display_order = $display_order;
		$this->metadata      = $metadata;
	}

	public function id(): int {
		return $this->resource->id();
	}

	public function group(): string {
		return $this->resource->type();
	}

	public function to_array(): array {
		return array(
			'resource_id'   => $this->resource->id(),
			'group'         => $this->resource->type(),
			'label'         => $this->resource->name(),
			'active'        => $this->resource->is_active(),
			'capacity'      => $this->resource->capacity(),
			'display_order' => $this->display_order,
			'metadata'      => $this->metadata,
		);
	}
}
