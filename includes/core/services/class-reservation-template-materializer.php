<?php
/**
 * Pure service-template to reservation-command materializer.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Core\Services;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use CNWSBooking\Core\Reservations\Reservation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Converts relative template facts into one immutable Step 5 command snapshot. */
final class ReservationTemplateMaterializer {
	/**
	 * @param ServiceDefinition  $definition Active reusable definition.
	 * @param array              $bundles Ordered phase/requirement model bundles.
	 * @param DateTimeImmutable  $starts_at Concrete journey start instant.
	 * @param array<int,array<string,int>> $assignments Phase-sequence and requirement-key assignments.
	 * @param array              $context Step 5 producer, command, status, and optional customer facts.
	 * @param array<int,int>     $duration_percents Tempo per assigned resource ID; 100 keeps the template duration.
	 */
	public function materialize( ServiceDefinition $definition, array $bundles, DateTimeImmutable $starts_at, array $assignments, array $context, array $duration_percents = array() ): array {
		if ( ! $definition->is_active() ) {
			throw new InvalidArgumentException( 'Inactive service definitions cannot create reservations.' );
		}
		$starts_at = $starts_at->setTimezone( new DateTimeZone( 'UTC' ) );
		if ( '00' !== $starts_at->format( 's' ) ) {
			throw new InvalidArgumentException( 'Reservation template starts must align to whole minutes.' );
		}
		if ( empty( $bundles ) ) {
			throw new InvalidArgumentException( 'A service definition requires at least one phase template.' );
		}
		usort(
			$bundles,
			static function ( array $left, array $right ): int {
				return $left['phase']->sequence() <=> $right['phase']->sequence();
			}
		);

		$cursor       = $starts_at;
		$phases       = array();
		$sequences    = array();
		$continuities = array();
		foreach ( $bundles as $bundle ) {
			if ( ! isset( $bundle['phase'] ) || ! $bundle['phase'] instanceof ServicePhaseTemplate ) {
				throw new InvalidArgumentException( 'Materialization requires validated phase template models.' );
			}
			$phase    = $bundle['phase'];
			$sequence = $phase->sequence();
			if ( isset( $sequences[ $sequence ] ) ) {
				throw new InvalidArgumentException( 'Phase template sequences must be unique.' );
			}
			$sequences[ $sequence ] = true;
			$phase_assignments      = $assignments[ $sequence ] ?? array();
			if ( ! is_array( $phase_assignments ) ) {
				throw new InvalidArgumentException( 'Phase assignments must be keyed by requirement key.' );
			}
			$resources    = array();
			$keys         = array();
			$resource_ids = array();
			foreach ( $bundle['requirements'] ?? array() as $requirement ) {
				if ( ! $requirement instanceof ServiceRequirementTemplate ) {
					throw new InvalidArgumentException( 'Materialization requires validated requirement template models.' );
				}
				if ( isset( $keys[ $requirement->key() ] ) ) {
					throw new InvalidArgumentException( 'Requirement keys must be unique inside one phase.' );
				}
				$keys[ $requirement->key() ] = true;
				$resource_id                 = isset( $phase_assignments[ $requirement->key() ] ) ? (int) $phase_assignments[ $requirement->key() ] : 0;
				if ( $resource_id < 1 ) {
					throw new InvalidArgumentException( 'Every required template requirement needs an explicit resource assignment.' );
				}
				if ( isset( $resource_ids[ $resource_id ] ) ) {
					throw new InvalidArgumentException( 'One concrete resource cannot satisfy multiple requirements in the same phase.' );
				}
				$resource_ids[ $resource_id ] = true;
				$continuity_key               = $requirement->continuity_key();
				if ( null !== $continuity_key && isset( $continuities[ $continuity_key ] ) && $continuities[ $continuity_key ] !== $resource_id ) {
					throw new InvalidArgumentException( 'A continuity key must resolve to the same concrete resource in every phase.' );
				}
				if ( null !== $continuity_key ) {
					$continuities[ $continuity_key ] = $resource_id;
				}
				$resources[] = array(
					'resource_id'    => $resource_id,
					'capacity_units' => $requirement->capacity_units(),
					'continuity_key' => $continuity_key,
				);
			}

			$minutes  = self::scaled_minutes( $phase->duration_minutes(), array_keys( $resource_ids ), $duration_percents );
			$ends_at  = $cursor->add( new DateInterval( 'PT' . $minutes . 'M' ) );
			$fields   = $phase->to_array();
			$phases[] = array(
				'sequence'          => $sequence,
				'title'             => $fields['title'],
				'phase_kind'        => $fields['phase_kind'],
				'starts_at'         => $cursor,
				'ends_at'           => $ends_at,
				'customer_occupied' => $fields['customer_occupied'],
				'resources'         => $resources,
			);
			$cursor   = $ends_at;
		}

		return array(
			'producer'                         => (string) ( $context['producer'] ?? '' ),
			'command_id'                       => (string) ( $context['command_id'] ?? '' ),
			'status'                           => (string) ( $context['status'] ?? Reservation::STATUS_PENDING ),
			'party_size'                       => isset( $context['party_size'] ) ? (int) $context['party_size'] : 1,
			'customer_type'                    => $context['customer_type'] ?? null,
			'customer_key'                     => $context['customer_key'] ?? null,
			'allow_soft_availability_override' => ! empty( $context['allow_soft_availability_override'] ),
			'availability_scope'               => (string) ( $context['availability_scope'] ?? 'default' ),
			'phases'                           => $phases,
			'contact'                          => $context['contact'] ?? null,
			'links'                            => $context['links'] ?? array(),
		);
	}

	/**
	 * Phase length for the resources doing it.
	 *
	 * A slower resource sets the pace (the highest tempo above 100 wins); otherwise the fastest one does.
	 * Rooms and equipment keep 100, so the room stays booked for as long as the practitioner works.
	 *
	 * @param int[]          $resource_ids      Resources assigned to the phase.
	 * @param array<int,int> $duration_percents Tempo per resource ID.
	 */
	public static function scaled_minutes( int $minutes, array $resource_ids, array $duration_percents ): int {
		$slowest = 100;
		$fastest = 100;
		foreach ( $resource_ids as $resource_id ) {
			$percent = (int) ( $duration_percents[ $resource_id ] ?? 100 );
			$slowest = max( $slowest, $percent );
			$fastest = min( $fastest, $percent );
		}
		$percent = $slowest > 100 ? $slowest : $fastest;

		if ( 100 === $percent || $minutes < 1 ) {
			return $minutes;
		}
		$scaled = max( 1, (int) ceil( $minutes * $percent / 100 ) );

		// Appointment books work in 5-minute steps, so a scaled phase ends on one unless it was shorter to begin with.
		return $minutes < 5 ? $scaled : (int) ( ceil( $scaled / 5 ) * 5 );
	}
}
