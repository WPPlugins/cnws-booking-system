<?php
/** Calendar resource group model. @package CNWSBooking */

namespace CNWSBooking\Core\Calendar;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Groups rows by their untranslated generic resource type. */
final class CalendarResourceGroup {
	/** @var string */ private $key;
	/** @var int[] */ private $resource_ids;

	public function __construct( string $key, array $resource_ids ) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_-]*$/', $key ) ) {
			throw new InvalidArgumentException( 'Calendar resource group must be a lowercase identifier.' );
		}
		$this->key          = $key;
		$this->resource_ids = array_values( array_map( 'intval', $resource_ids ) );
	}

	public function to_array(): array {
		return array(
			'key'          => $this->key,
			'label'        => $this->key,
			'resource_ids' => $this->resource_ids,
		);
	}
}
