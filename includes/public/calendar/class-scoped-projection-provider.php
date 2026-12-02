<?php
/** Calendar projection limited to a module's resource types and, optionally, its own resources. @package CNWSBooking */

namespace CNWSBooking\PublicApi\Calendar;

use CNWSBooking\Contracts\CalendarProjectionProviderInterface;
use CNWSBooking\Core\Calendar\CalendarProjection;
use CNWSBooking\Core\Calendar\CalendarQuery;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps a module Calendar to its own resource types and resources; a filter can only narrow them further. */
final class ScopedProjectionProvider implements CalendarProjectionProviderInterface {
	/** @var CalendarProjectionProviderInterface */ private $inner;
	/** @var string[] */ private $resource_types;
	/** @var \Closure|null Returns the resource IDs this Calendar may show, asked on each projection. */ private $resource_ids;

	public function __construct( CalendarProjectionProviderInterface $inner, array $resource_types, ?\Closure $resource_ids = null ) {
		$this->inner          = $inner;
		$this->resource_types = array_values( $resource_types );
		$this->resource_ids   = $resource_ids;
	}

	/** The resource IDs a module limits its Calendar to, or null when it shows every resource of its types. */
	public static function allowed_ids( ?\Closure $resource_ids ): ?array {
		return null === $resource_ids ? null : array_values( array_unique( array_map( 'intval', (array) ( $resource_ids )() ) ) );
	}

	public function project( CalendarQuery $query ): CalendarProjection {
		$requested = $query->resource_types();
		$types     = empty( $this->resource_types ) ? $requested : ( empty( $requested ) ? $this->resource_types : array_values( array_intersect( $requested, $this->resource_types ) ) );
		$ids       = $query->resource_ids();
		$allowed   = self::allowed_ids( $this->resource_ids );
		if ( null !== $allowed ) {
			$ids = empty( $ids ) ? $allowed : array_values( array_intersect( $ids, $allowed ) );
			// No resource left means nothing to show, never everything.
			$ids = empty( $ids ) ? array( 0 ) : $ids;
		}

		return $this->inner->project(
			new CalendarQuery(
				$query->starts_at(),
				$query->ends_at(),
				empty( $types ) && ! empty( $this->resource_types ) ? array( 'cnwsbooking_none' ) : $types,
				$ids,
				$query->reservation_statuses(),
				$query->service_definition_ids(),
				$query->include_contact()
			)
		);
	}
}
