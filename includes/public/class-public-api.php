<?php
/** Stable Public Module API entry point. @package CNWSBooking */

namespace CNWSBooking\PublicApi;

use CNWSBooking\Frontend\CompanyDetails;
use CNWSBooking\Infrastructure\WordPress\NativeServiceFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Exposes only intentionally supported module services. */
final class PublicApi {
	/** @var ResourcesApi */ private $resources;
	/** @var AvailabilityApi */ private $availability;
	/** @var ServiceDefinitionsApi */ private $services;
	/** @var ReservationsApi */ private $reservations;
	/** @var CalendarApi */ private $calendar;
	/** @var CalendarUiApi */ private $ui;
	/** @var AvailabilityUiApi */ private $availability_ui;
	/** @var ModuleRegistry */ private $modules;
	/** @var BookingFormApi */ private $booking_form;
	/** @var CustomersApi */ private $customers;

	public function __construct( NativeServiceFactory $factory ) {
		$this->modules         = new ModuleRegistry();
		$this->resources       = new ResourcesApi( $factory );
		$this->availability    = new AvailabilityApi( $factory );
		$this->services        = new ServiceDefinitionsApi( $factory );
		$this->reservations    = new ReservationsApi( $factory );
		$this->calendar        = new CalendarApi( $factory );
		$this->ui              = new CalendarUiApi( $this->modules, $this->calendar, $this->reservations, $factory );
		$this->availability_ui = new AvailabilityUiApi( $this->modules, $this->availability, $this->resources );
		$this->booking_form    = new BookingFormApi( $this->availability, $this->reservations, $factory );
		$this->customers       = new CustomersApi( $factory );
	}

	public function version(): string {
		return CNWSBOOKING_API_VERSION;
	}

	public function resources(): ResourcesApi {
		return $this->resources;
	}

	public function availability(): AvailabilityApi {
		return $this->availability;
	}

	public function services(): ServiceDefinitionsApi {
		return $this->services;
	}

	public function reservations(): ReservationsApi {
		return $this->reservations;
	}

	public function calendar(): CalendarApi {
		return $this->calendar;
	}

	public function ui(): CalendarUiApi {
		return $this->ui;
	}

	public function availability_ui(): AvailabilityUiApi {
		return $this->availability_ui;
	}

	public function modules(): ModuleRegistry {
		return $this->modules;
	}

	/** Customer cards, their bookings, notes and family (API 1.1, 0.6.0). */
	public function customers(): CustomersApi {
		return $this->customers;
	}

	/** Customer booking form providers, steps, fields and booking (API 1.1). */
	public function booking_form(): BookingFormApi {
		return $this->booking_form;
	}

	/**
	 * The business's details from Booking → Settings → Company details for a module's emails and documents (API 1.1,
	 * 0.6.0): name (the site title when empty), address, postcode, city, country, vat_number, phone, email, website,
	 * bank_account and `lines`, the ready signature.
	 */
	public function company(): array {
		return array_merge(
			CompanyDetails::get(),
			array(
				'name'  => CompanyDetails::name(),
				'lines' => CompanyDetails::lines(),
			)
		);
	}
}
