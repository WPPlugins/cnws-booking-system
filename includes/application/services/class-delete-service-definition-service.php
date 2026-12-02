<?php
/**
 * Provenance-safe Service Definition aggregate deletion.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Application\Services;

use Throwable;
use CNWSBooking\Contracts\ReservationRepositoryInterface;
use CNWSBooking\Contracts\ServiceDefinitionLockManagerInterface;
use CNWSBooking\Contracts\ServiceDefinitionRepositoryInterface;
use CNWSBooking\Contracts\TransactionManagerInterface;
use CNWSBooking\Core\Services\DeleteServiceDefinitionResult;
use CNWSBooking\Core\Services\ServiceDefinition;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Deletes only complete-provenance definitions with no reservation references. */
final class DeleteServiceDefinitionService {
	/** @var ServiceDefinitionRepositoryInterface */ private $definitions;
	/** @var ReservationRepositoryInterface */ private $reservations;
	/** @var ServiceDefinitionLockManagerInterface */ private $locks;
	/** @var TransactionManagerInterface */ private $transactions;

	public function __construct( ServiceDefinitionRepositoryInterface $definitions, ReservationRepositoryInterface $reservations, ServiceDefinitionLockManagerInterface $locks, TransactionManagerInterface $transactions ) {
		$this->definitions  = $definitions;
		$this->reservations = $reservations;
		$this->locks        = $locks;
		$this->transactions = $transactions;
	}

	/** Revalidate every eligibility condition after acquiring the definition lock. */
	public function delete( int $definition_id, int $lock_timeout_seconds = 5 ): DeleteServiceDefinitionResult {
		if ( $definition_id < 1 ) {
			return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::NOT_FOUND );
		}
		if ( ! $this->locks->acquire( $definition_id, $lock_timeout_seconds ) ) {
			return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::LOCK_UNAVAILABLE );
		}

		try {
			$this->transactions->begin();
			$definition = $this->definitions->find( $definition_id );
			if ( null === $definition ) {
				$this->transactions->rollback();
				return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::NOT_FOUND );
			}
			if ( ServiceDefinition::PROVENANCE_COMPLETE !== ( $definition['provenance_state'] ?? '' ) ) {
				$this->transactions->rollback();
				return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::HISTORY_UNKNOWN );
			}
			if ( $this->reservations->has_source_service_definition( $definition_id ) ) {
				$this->transactions->rollback();
				return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::IN_USE );
			}

			$this->definitions->delete_aggregate( $definition_id );
			$this->transactions->commit();
			return new DeleteServiceDefinitionResult( DeleteServiceDefinitionResult::DELETED );
		} catch ( Throwable $error ) {
			$this->transactions->rollback();
			throw $error;
		} finally {
			$this->locks->release( $definition_id );
		}
	}
}
