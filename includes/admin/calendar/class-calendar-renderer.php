<?php
/** Shared read-only Calendar admin renderer. @package CNWSBooking */

namespace CNWSBooking\Admin\Calendar;

use DateTimeImmutable;
use DateTimeInterface;
use CNWSBooking\Contracts\CalendarUiPresenterInterface;
use CNWSBooking\Core\Calendar\CalendarProjection;
use CNWSBooking\PublicApi\Calendar\ModuleCalendarPresenterInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renders projection data only; all canonical reads remain in Step 7 providers. */
final class CalendarRenderer {
	/** @var CalendarUiPresenterInterface */ private $presenter;
	/** @var string */ private $page_slug;
	/** @var string */ private $module_id;
	/** @var int[] Visible minutes of the day, start and end. */ private $day_range = array( 0, 1440 );

	public function __construct( CalendarUiPresenterInterface $presenter, string $page_slug = 'cnwsbooking-calendar-preview', string $module_id = '' ) {
		$this->presenter = $presenter;
		$this->page_slug = $page_slug;
		$this->module_id = $module_id;
	}

	public function render( CalendarProjection $projection, CalendarProjection $filter_projection, CalendarUiState $state, DateTimeImmutable $now, array $navigation_urls ): string {
		$data        = $projection->to_array();
		$filter_data = $filter_projection->to_array();
		$resources   = array();
		foreach ( $data['resources'] as $resource ) {
			$resources[ (int) $resource['resource_id'] ] = $resource;
		}
		$events = $this->by_resource( $data['events'] );
		$availability = $this->by_resource( $data['availability'] );
		$this->day_range = $this->visible_day_range( $data, $state );

		ob_start();
		?>
		<div class="wrap cnwsbooking-calendar-page">
			<header class="cnwsbooking-calendar-page-header">
				<div>
					<h1><?php echo esc_html( $this->presenter->page_title() ); ?></h1>
					<p><?php echo esc_html( $this->page_subtitle() ); ?></p>
				</div>
				<?php if ( $this->presenter instanceof DefaultCalendarPresenter ) : ?><span class="cnwsbooking-calendar-preview-badge"><?php echo esc_html__( 'Foundation preview', 'cnws-booking-system' ); ?></span><?php endif; ?>
			</header>

			<?php do_action( 'cnwsbooking_calendar_presenter_slot', $state, $projection ); ?>
			<section class="cnwsbooking-calendar-shell" data-calendar-shell data-calendar-module-id="<?php echo esc_attr( $this->module_id ); ?>" aria-label="<?php echo esc_attr__( 'Read-only Calendar', 'cnws-booking-system' ); ?>">
				<?php $this->render_toolbar( $filter_data, $state, $now, $navigation_urls ); ?>
				<?php if ( empty( $resources ) ) : ?>
					<?php $empty_state = array_merge( array( 'title' => __( 'Nothing to show yet', 'cnws-booking-system' ), 'message' => '', 'actions' => array() ), $this->empty_state() ); ?>
					<div class="cnwsbooking-calendar-empty">
						<div class="cnwsbooking-calendar-empty-icon" aria-hidden="true"><span class="dashicons dashicons-calendar-alt"></span></div>
						<div class="cnwsbooking-calendar-empty-content">
							<h2><?php echo esc_html( (string) $empty_state['title'] ); ?></h2>
							<?php if ( '' !== trim( (string) $empty_state['message'] ) ) : ?><p><?php echo esc_html( (string) $empty_state['message'] ); ?></p><?php endif; ?>
							<div class="cnwsbooking-calendar-empty-actions">
								<?php foreach ( is_array( $empty_state['actions'] ) ? $empty_state['actions'] : array() as $action ) : ?>
									<?php if ( ! empty( $action['label'] ) && ! empty( $action['url'] ) ) : ?><a class="button button-primary" href="<?php echo esc_url( (string) $action['url'] ); ?>"><?php echo esc_html( (string) $action['label'] ); ?></a><?php endif; ?>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				<?php else : ?>
					<div class="cnwsbooking-calendar-scroll" tabindex="0" aria-label="<?php echo esc_attr__( 'Calendar timeline', 'cnws-booking-system' ); ?>">
						<div class="cnwsbooking-calendar-grid" data-calendar-grid data-mode="<?php echo esc_attr( $state->mode() ); ?>" data-range-start="<?php echo esc_attr( $state->query()->starts_at()->format( DATE_ATOM ) ); ?>" data-range-end="<?php echo esc_attr( $state->query()->ends_at()->format( DATE_ATOM ) ); ?>" data-start-date="<?php echo esc_attr( $state->date()->format( 'Y-m-d' ) ); ?>" data-day-start="<?php echo esc_attr( (string) $this->day_range[0] ); ?>" data-day-end="<?php echo esc_attr( (string) $this->day_range[1] ); ?>" data-period="<?php echo esc_attr( (string) $state->period() ); ?>" data-slot-selection-enabled="<?php echo $state->config()->slot_selection_enabled() ? 'true' : 'false'; ?>" data-slot-interval="<?php echo esc_attr( (string) $state->config()->slot_interval_minutes() ); ?>">
							<div class="cnwsbooking-calendar-corner"><?php echo esc_html__( 'Resources', 'cnws-booking-system' ); ?></div>
							<div class="cnwsbooking-calendar-axis"><?php $this->render_axis( $state, $now ); ?></div>
							<?php foreach ( $data['groups'] as $group ) : ?>
								<?php $this->render_group( $group, $resources, $events, $availability, $state, $now ); ?>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
			</section>

			<?php $this->render_drawer(); ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private function render_toolbar( array $filter_data, CalendarUiState $state, DateTimeImmutable $now, array $urls ): void {
		$filters      = $state->filters();
		$filter_count = array_sum( array_map( 'count', $filters ) );
		?>
		<header class="cnwsbooking-calendar-toolbar">
			<div class="cnwsbooking-calendar-toolbar-primary">
				<nav class="cnwsbooking-calendar-navigation" aria-label="<?php echo esc_attr__( 'Calendar period navigation', 'cnws-booking-system' ); ?>">
					<a class="button cnwsbooking-calendar-icon-button" href="<?php echo esc_url( $urls['previous'] ); ?>" aria-label="<?php echo esc_attr( $this->filter_label( 'previous_period', __( 'Previous period', 'cnws-booking-system' ) ) ); ?>"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span></a>
					<a class="button cnwsbooking-calendar-today-button" href="<?php echo esc_url( $urls['today'] ); ?>"><?php echo esc_html( $this->filter_label( 'today', __( 'Today', 'cnws-booking-system' ) ) ); ?></a>
					<a class="button cnwsbooking-calendar-icon-button" href="<?php echo esc_url( $urls['next'] ); ?>" aria-label="<?php echo esc_attr( $this->filter_label( 'next_period', __( 'Next period', 'cnws-booking-system' ) ) ); ?>"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
				</nav>
				<div class="cnwsbooking-calendar-current-period" aria-live="polite">
					<span><?php echo esc_html( $this->filter_label( 'visible_period', __( 'Visible period', 'cnws-booking-system' ) ) ); ?></span>
					<strong><?php echo esc_html( $this->period_heading( $state ) ); ?></strong>
				</div>
			</div>
			<div class="cnwsbooking-calendar-toolbar-controls">
				<form class="cnwsbooking-calendar-view-form" method="get">
					<input type="hidden" name="page" value="<?php echo esc_attr( $this->page_slug ); ?>">
					<input type="hidden" name="date" value="<?php echo esc_attr( $state->date()->format( 'Y-m-d' ) ); ?>">
					<label class="cnwsbooking-calendar-control">
						<span><?php echo esc_html( $this->filter_label( 'view', __( 'View', 'cnws-booking-system' ) ) ); ?></span>
						<select name="mode" data-calendar-submit>
							<option value="time" <?php selected( $state->mode(), 'time' ); ?>><?php echo esc_html( $this->filter_label( 'time_view', __( 'Time', 'cnws-booking-system' ) ) ); ?></option>
							<option value="date" <?php selected( $state->mode(), 'date' ); ?>><?php echo esc_html( $this->filter_label( 'date_view', __( 'Dates', 'cnws-booking-system' ) ) ); ?></option>
						</select>
					</label>
					<label class="cnwsbooking-calendar-control">
						<span><?php echo esc_html( $this->filter_label( 'period', __( 'Period', 'cnws-booking-system' ) ) ); ?></span>
						<select name="period" data-calendar-submit>
							<?php foreach ( $state->config()->periods( $state->mode() ) as $period ) : ?>
								<option value="<?php echo esc_attr( (string) $period ); ?>" <?php selected( $state->period(), $period ); ?>><?php echo esc_html( $this->period_label( $period ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<?php $this->hidden_filters( $filters ); ?>
				</form>
				<details class="cnwsbooking-calendar-filters" data-calendar-filters<?php echo $state->has_filters() ? ' open' : ''; ?>>
					<summary class="button cnwsbooking-calendar-filter-toggle" aria-controls="cnwsbooking-calendar-filter-panel" aria-expanded="<?php echo $state->has_filters() ? 'true' : 'false'; ?>">
						<span class="dashicons dashicons-filter" aria-hidden="true"></span>
						<span><?php echo esc_html( $this->filter_label( 'filters', __( 'Filters', 'cnws-booking-system' ) ) ); ?></span>
						<span class="cnwsbooking-calendar-filter-count" data-calendar-filter-count<?php echo $filter_count < 1 ? ' hidden' : ''; ?>><?php echo esc_html( (string) $filter_count ); ?></span>
					</summary>
					<form id="cnwsbooking-calendar-filter-panel" class="cnwsbooking-calendar-filter-panel" method="get" aria-label="<?php echo esc_attr__( 'Calendar filters', 'cnws-booking-system' ); ?>">
						<input type="hidden" name="page" value="<?php echo esc_attr( $this->page_slug ); ?>">
						<input type="hidden" name="date" value="<?php echo esc_attr( $state->date()->format( 'Y-m-d' ) ); ?>">
						<input type="hidden" name="mode" value="<?php echo esc_attr( $state->mode() ); ?>">
						<input type="hidden" name="period" value="<?php echo esc_attr( (string) $state->period() ); ?>">
						<?php $this->render_filter_fields( $filter_data, $filters ); ?>
						<div class="cnwsbooking-calendar-filter-actions">
							<a class="button" href="<?php echo esc_url( $urls['clear_filters'] ); ?>"><?php echo esc_html( $this->filter_label( 'reset_filters', __( 'Reset', 'cnws-booking-system' ) ) ); ?></a>
							<button type="submit" class="button button-primary"><?php echo esc_html( $this->filter_label( 'apply_filters', __( 'Apply', 'cnws-booking-system' ) ) ); ?></button>
						</div>
					</form>
				</details>
			</div>
		</header>
		<?php
	}

	private function render_filter_fields( array $data, array $selected_filters ): void {
		$groups    = array();
		$resources = array();
		$services  = array();
		foreach ( $data['groups'] as $group ) {
			$groups[ (string) $group['key'] ] = $this->presenter->group_label( (string) $group['key'], (string) $group['label'] );
		}
		foreach ( $data['resources'] as $resource ) {
			$resources[ (int) $resource['resource_id'] ] = (string) $resource['label'];
		}
		foreach ( $data['events'] as $event ) {
			$id = isset( $event['service_definition_id'] ) ? (int) $event['service_definition_id'] : 0;
			if ( $id > 0 ) {
				$services[ $id ] = (string) ( $event['context']['service_name'] ?? $id );
			}
		}
		?>
		<label><?php echo esc_html( $this->filter_label( 'resource_group', __( 'Resource group', 'cnws-booking-system' ) ) ); ?>
			<select name="resource_types[]" multiple>
				<?php foreach ( $groups as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( in_array( $key, $selected_filters['resource_types'], true ) ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
			</select>
		</label>
		<label><?php echo esc_html( $this->filter_label( 'resource', __( 'Resource', 'cnws-booking-system' ) ) ); ?>
			<select name="resource_ids[]" multiple>
				<?php foreach ( $resources as $id => $label ) : ?><option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( in_array( $id, $selected_filters['resource_ids'], true ) ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
			</select>
		</label>
		<label><?php echo esc_html( $this->filter_label( 'reservation_status', __( 'Reservation status', 'cnws-booking-system' ) ) ); ?>
			<select name="reservation_statuses[]" multiple>
				<?php foreach ( $this->statuses() as $status => $label ) : ?><option value="<?php echo esc_attr( $status ); ?>" <?php selected( in_array( $status, $selected_filters['reservation_statuses'], true ) ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
			</select>
		</label>
		<?php if ( $services ) : ?>
			<label><?php echo esc_html( $this->filter_label( 'service_definition', __( 'Service definition', 'cnws-booking-system' ) ) ); ?>
				<select name="service_definition_ids[]" multiple>
					<?php foreach ( $services as $id => $label ) : ?><option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( in_array( $id, $selected_filters['service_definition_ids'], true ) ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
				</select>
			</label>
		<?php endif; ?>
		<?php
	}

	private function render_axis( CalendarUiState $state, DateTimeImmutable $now ): void {
		?>
		<div class="cnwsbooking-calendar-days" data-calendar-days>
			<?php foreach ( $state->days() as $day ) : ?>
				<div class="cnwsbooking-calendar-day-heading<?php echo esc_attr( $this->day_classes( $day, $now ) ); ?>">
					<div class="cnwsbooking-calendar-day-title">
						<strong><?php echo esc_html( wp_date( 'D', $day->getTimestamp(), $state->timezone() ) ); ?></strong>
						<span><?php echo esc_html( wp_date( 'j M', $day->getTimestamp(), $state->timezone() ) ); ?></span>
					</div>
					<?php if ( 'time' === $state->mode() ) : ?>
						<div class="cnwsbooking-calendar-hour-scale" aria-hidden="true">
							<?php foreach ( $this->hour_ticks() as $label ) : ?><span><?php echo esc_html( $label ); ?></span><?php endforeach; ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private function render_group( array $group, array $resources, array $events, array $availability, CalendarUiState $state, DateTimeImmutable $now ): void {
		$key = (string) $group['key'];
		$ids = array_values( array_filter( array_map( 'intval', $group['resource_ids'] ), static function ( int $id ) use ( $resources ): bool { return isset( $resources[ $id ] ); } ) );
		if ( empty( $ids ) ) {
			return;
		}
		$label = $this->presenter->group_label( $key, (string) $group['label'] );
		?>
		<div class="cnwsbooking-calendar-group-label" data-calendar-group-label="<?php echo esc_attr( $key ); ?>">
			<button type="button" data-calendar-group-toggle="<?php echo esc_attr( $key ); ?>" aria-expanded="true">
				<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				<span><?php echo esc_html( $label ); ?></span>
				<small><?php echo esc_html( (string) count( $ids ) ); ?></small>
			</button>
		</div>
		<div class="cnwsbooking-calendar-group-divider" aria-hidden="true"></div>
		<?php foreach ( $ids as $resource_id ) : ?>
			<?php $resource = $resources[ $resource_id ]; ?>
			<?php $resource_content = $this->resource_content( $resource ); ?>
			<div class="cnwsbooking-calendar-resource" data-calendar-group-row="<?php echo esc_attr( $key ); ?>">
				<strong><?php echo esc_html( (string) $resource_content['title'] ); ?></strong>
				<span><?php echo esc_html( (string) $resource_content['metadata'] ); ?></span>
			</div>
			<div class="cnwsbooking-calendar-row" data-calendar-group-row="<?php echo esc_attr( $key ); ?>" data-resource-id="<?php echo esc_attr( (string) $resource_id ); ?>" data-resource-type="<?php echo esc_attr( (string) $resource['group'] ); ?>">
				<?php $this->render_guides( $state, $now ); ?>
				<div class="cnwsbooking-calendar-availability" aria-hidden="true">
					<?php foreach ( $availability[ $resource_id ] ?? array() as $day ) : ?>
						<span class="cnwsbooking-calendar-day-state is-<?php echo esc_attr( sanitize_key( (string) $day['status'] ) ); ?>" data-calendar-day-state data-day-index="<?php echo esc_attr( (string) $this->day_index( (string) $day['date'], $state ) ); ?>" data-availability-status="<?php echo esc_attr( (string) $day['status'] ); ?>"></span>
						<?php foreach ( $day['intervals'] as $interval ) : ?>
							<span class="cnwsbooking-calendar-available" <?php $this->position_attributes( $interval['starts_at'], $interval['ends_at'], $state ); ?>></span>
						<?php endforeach; ?>
						<?php foreach ( $day['blocks'] ?? array() as $block ) : ?>
							<span class="cnwsbooking-calendar-block" title="<?php echo esc_attr( '' !== $block['note'] ? sprintf( /* translators: %s: note on the block. */ __( 'Blocked: %s', 'cnws-booking-system' ), $block['note'] ) : __( 'Blocked', 'cnws-booking-system' ) ); ?>" <?php $this->position_attributes( $block['starts_at'], $block['ends_at'], $state ); ?>></span>
						<?php endforeach; ?>
					<?php endforeach; ?>
				</div>
				<div class="cnwsbooking-calendar-events">
					<?php foreach ( $this->cards( $events[ $resource_id ] ?? array() ) as $card ) : ?><?php $this->render_event( $card, $state ); ?><?php endforeach; ?>
				</div>
			</div>
		<?php endforeach; ?>
		<?php
	}

	private function render_guides( CalendarUiState $state, DateTimeImmutable $now ): void {
		?><div class="cnwsbooking-calendar-guides" aria-hidden="true"><?php
		foreach ( $state->days() as $day ) {
			?><span class="cnwsbooking-calendar-guide<?php echo esc_attr( $this->day_classes( $day, $now ) ); ?>"></span><?php
		}
		?></div><?php
	}

	/**
	 * All phases of one reservation on a resource become one card, so a split treatment reads as one booking.
	 *
	 * Segments are `work`, `wait` (the resource is held while the customer waits) or `free` (the resource
	 * is not used between two phases, as a practitioner during the customer's waiting time).
	 */
	private function cards( array $events ): array {
		usort(
			$events,
			static function ( array $a, array $b ): int {
				return $a['starts_at'] <=> $b['starts_at'];
			}
		);
		$cards = array();
		foreach ( $events as $event ) {
			$segment = array(
				'starts_at' => $event['starts_at'],
				'ends_at'   => $event['ends_at'],
				'kind'      => 'wait' === (string) ( $event['context']['phase_kind'] ?? '' ) ? 'wait' : 'work',
			);
			$last    = count( $cards ) - 1;
			if ( $last >= 0 && 'reservation' === $event['entity_type'] && 'reservation' === $cards[ $last ]['entity_type'] && $event['reservation_id'] === $cards[ $last ]['reservation_id'] && $event['starts_at'] >= $cards[ $last ]['ends_at'] ) {
				if ( $event['starts_at'] > $cards[ $last ]['ends_at'] ) {
					$cards[ $last ]['segments'][] = array(
						'starts_at' => $cards[ $last ]['ends_at'],
						'ends_at'   => $event['starts_at'],
						'kind'      => 'free',
					);
				}
				$cards[ $last ]['ends_at']    = $event['ends_at'];
				$cards[ $last ]['segments'][] = $segment;
				$cards[ $last ]['context']['buffer_after_minutes'] = $event['context']['buffer_after_minutes'] ?? 0;
				if ( 'wait' === $cards[ $last ]['content_kind'] && 'work' === $segment['kind'] ) {
					$cards[ $last ]['content_event'] = $event;
					$cards[ $last ]['content_kind']  = 'work';
				}
				continue;
			}
			$event['segments']      = array( $segment );
			$event['content_event'] = $event;
			$event['content_kind']  = $segment['kind'];
			$cards[]                = $event;
		}

		return $cards;
	}

	private function render_event( array $event, CalendarUiState $state ): void {
		$this->render_buffers( $event, $state );
		$segments = $event['segments'] ?? array();
		$kinds    = array_column( $segments, 'kind' );
		$split    = in_array( 'free', $kinds, true );
		$all_wait = ! empty( $kinds ) && array( 'wait' ) === array_values( array_unique( $kinds ) );
		$content  = $this->presenter->event_content( $event['content_event'] ?? $event );
		$times    = $this->format_time( $event['starts_at'], $state ) . '–' . $this->format_time( $event['ends_at'], $state );
		$label    = sprintf(
			/* translators: 1: event title, 2: start time, 3: end time. */
			__( '%1$s, %2$s to %3$s', 'cnws-booking-system' ),
			(string) $content['title'], $this->format_time( $event['starts_at'], $state ), $this->format_time( $event['ends_at'], $state )
		);
		if ( ! empty( $content['metadata'] ) ) {
			$label .= ' · ' . $content['metadata'];
		}
		foreach ( $segments as $segment ) {
			if ( 'wait' === $segment['kind'] ) {
				/* translators: 1: start time, 2: end time. */
				$label .= ' · ' . sprintf( __( 'Waiting %1$s–%2$s', 'cnws-booking-system' ), $this->format_time( $segment['starts_at'], $state ), $this->format_time( $segment['ends_at'], $state ) );
			} elseif ( 'free' === $segment['kind'] ) {
				/* translators: 1: start time, 2: end time. */
				$label .= ' · ' . sprintf( __( 'Free %1$s–%2$s', 'cnws-booking-system' ), $this->format_time( $segment['starts_at'], $state ), $this->format_time( $segment['ends_at'], $state ) );
			}
		}
		$classes = 'cnwsbooking-calendar-event' . ( $all_wait ? ' is-wait' : '' ) . ( $split ? ' is-split' : '' );
		?>
		<button type="button" class="<?php echo esc_attr( $classes ); ?>" data-calendar-event data-entity-type="<?php echo esc_attr( (string) $event['entity_type'] ); ?>" data-entity-id="<?php echo esc_attr( (string) $event['entity_id'] ); ?>" data-reservation-id="<?php echo esc_attr( (string) ( $event['reservation_id'] ?? '' ) ); ?>" data-phase-id="<?php echo esc_attr( (string) ( $event['phase_id'] ?? '' ) ); ?>" data-phase-sequence="<?php echo esc_attr( (string) ( $event['phase_sequence'] ?? '' ) ); ?>" <?php $this->position_attributes( $event['starts_at'], $event['ends_at'], $state ); ?> aria-haspopup="dialog" aria-label="<?php echo esc_attr( $label ); ?>" title="<?php echo esc_attr( $label ); ?>">
			<?php if ( $split ) : ?>
				<span class="cnwsbooking-calendar-split-label"><strong><?php echo esc_html( (string) $content['title'] ); ?></strong><?php if ( ! empty( $content['metadata'] ) ) : ?><small><?php echo esc_html( (string) $content['metadata'] ); ?></small><?php endif; ?><time><?php echo esc_html( $times ); ?></time></span>
				<?php foreach ( $segments as $segment ) : ?>
					<?php if ( 'free' !== $segment['kind'] ) : ?><span class="cnwsbooking-calendar-part<?php echo 'wait' === $segment['kind'] ? ' is-wait' : ''; ?>" data-segment-start-ts="<?php echo esc_attr( (string) $segment['starts_at']->getTimestamp() ); ?>" data-segment-end-ts="<?php echo esc_attr( (string) $segment['ends_at']->getTimestamp() ); ?>" aria-hidden="true"></span><?php endif; ?>
				<?php endforeach; ?>
			<?php else : ?>
				<?php if ( ! $all_wait ) : ?>
					<?php foreach ( $segments as $segment ) : ?>
						<?php if ( 'wait' === $segment['kind'] ) : ?><span class="cnwsbooking-calendar-segment" data-segment-start-ts="<?php echo esc_attr( (string) $segment['starts_at']->getTimestamp() ); ?>" data-segment-end-ts="<?php echo esc_attr( (string) $segment['ends_at']->getTimestamp() ); ?>" aria-hidden="true"></span><?php endif; ?>
					<?php endforeach; ?>
				<?php endif; ?>
				<?php if ( $all_wait ) : ?><em><?php echo esc_html__( 'Waiting', 'cnws-booking-system' ); ?></em><?php endif; ?>
				<strong><?php echo esc_html( (string) $content['title'] ); ?></strong>
				<time><?php echo esc_html( $times ); ?></time>
				<?php if ( ! empty( $content['metadata'] ) ) : ?><small><?php echo esc_html( (string) $content['metadata'] ); ?></small><?php endif; ?>
			<?php endif; ?>
		</button>
		<?php
	}

	/** Hatched preparation and turnover time around a booking; it blocks the resource but is not booked time. */
	private function render_buffers( array $event, CalendarUiState $state ): void {
		$before = (int) ( $event['context']['buffer_before_minutes'] ?? 0 );
		$after  = (int) ( $event['context']['buffer_after_minutes'] ?? 0 );
		$start  = DateTimeImmutable::createFromInterface( $event['starts_at'] );
		$end    = DateTimeImmutable::createFromInterface( $event['ends_at'] );
		$spans  = array();
		if ( $before > 0 ) {
			/* translators: %d: minutes. */
			$spans[] = array( $start->modify( '-' . $before . ' minutes' ), $start, sprintf( __( 'Preparation, %d minutes', 'cnws-booking-system' ), $before ) );
		}
		if ( $after > 0 ) {
			/* translators: %d: minutes. */
			$spans[] = array( $end, $end->modify( '+' . $after . ' minutes' ), sprintf( __( 'Turnover, %d minutes', 'cnws-booking-system' ), $after ) );
		}
		foreach ( $spans as $span ) {
			?><span class="cnwsbooking-calendar-buffer" <?php $this->position_attributes( $span[0], $span[1], $state ); ?> title="<?php echo esc_attr( $span[2] ); ?>" aria-hidden="true"></span><?php
		}
	}

	private function render_drawer(): void {
		?>
		<div class="cnwsbooking-calendar-drawer-backdrop" data-calendar-drawer-backdrop hidden></div>
		<aside class="cnwsbooking-calendar-drawer" data-calendar-drawer role="dialog" aria-modal="true" aria-labelledby="cnwsbooking-calendar-drawer-title" hidden>
			<header>
				<div><span><?php echo esc_html__( 'Reservation details', 'cnws-booking-system' ); ?></span><h2 id="cnwsbooking-calendar-drawer-title" data-calendar-detail-title></h2></div>
				<button type="button" class="cnwsbooking-calendar-drawer-close" data-calendar-drawer-close aria-label="<?php echo esc_attr__( 'Close details', 'cnws-booking-system' ); ?>"><span class="dashicons dashicons-no-alt" aria-hidden="true"></span></button>
			</header>
			<div class="cnwsbooking-calendar-drawer-body" data-calendar-drawer-body aria-live="polite">
				<p data-calendar-detail-loading><?php echo esc_html__( 'Loading details…', 'cnws-booking-system' ); ?></p>
				<nav class="cnwsbooking-card-tabs" data-card-tabs role="tablist" hidden>
					<button type="button" role="tab" data-card-tab="card" aria-selected="true"><?php echo esc_html__( 'Customer card', 'cnws-booking-system' ); ?></button>
					<button type="button" role="tab" data-card-tab="booking" aria-selected="false"><?php echo esc_html__( 'Booking', 'cnws-booking-system' ); ?></button>
				</nav>
				<div class="cnwsbooking-card-host" data-card-root role="tabpanel" hidden></div>
				<div data-calendar-detail-content hidden>
					<section data-detail-section="overview"><h3><?php echo esc_html__( 'Overview', 'cnws-booking-system' ); ?></h3><dl data-calendar-detail-overview></dl></section>
					<section data-detail-section="timing"><h3><?php echo esc_html__( 'Timing', 'cnws-booking-system' ); ?></h3><div data-calendar-detail-timing></div></section>
					<section data-detail-section="context" hidden><h3><?php echo esc_html__( 'Context', 'cnws-booking-system' ); ?></h3><div data-calendar-detail-context></div></section>
					<section data-detail-section="phases" hidden><h3><?php echo esc_html__( 'Phases', 'cnws-booking-system' ); ?></h3><ol data-calendar-detail-phases></ol></section>
					<section data-detail-section="resources" hidden><h3><?php echo esc_html__( 'Resources', 'cnws-booking-system' ); ?></h3><ul data-calendar-detail-resources></ul></section>
					<div data-calendar-detail-sections></div>
					<div class="cnwsbooking-calendar-drawer-actions" data-calendar-detail-actions></div>
				</div>
			</div>
		</aside>
		<?php
	}

	private function position_attributes( DateTimeInterface $start, DateTimeInterface $end, CalendarUiState $state ): void {
		$local_start = DateTimeImmutable::createFromInterface( $start )->setTimezone( $state->timezone() );
		$local_end   = DateTimeImmutable::createFromInterface( $end )->setTimezone( $state->timezone() );
		$day_start   = $state->date();
		$start_day   = (int) $day_start->diff( $local_start->setTime( 0, 0 ) )->format( '%r%a' );
		$end_day     = (int) $day_start->diff( $local_end->setTime( 0, 0 ) )->format( '%r%a' );
		echo 'data-start-ts="' . esc_attr( (string) $start->getTimestamp() ) . '" ';
		echo 'data-end-ts="' . esc_attr( (string) $end->getTimestamp() ) . '" ';
		echo 'data-start-day="' . esc_attr( (string) $start_day ) . '" data-end-day="' . esc_attr( (string) $end_day ) . '" ';
		echo 'data-start-minute="' . esc_attr( (string) ( (int) $local_start->format( 'G' ) * 60 + (int) $local_start->format( 'i' ) ) ) . '" ';
		echo 'data-end-minute="' . esc_attr( (string) ( (int) $local_end->format( 'G' ) * 60 + (int) $local_end->format( 'i' ) ) ) . '"';
	}

	private function by_resource( array $records ): array {
		$grouped = array();
		foreach ( $records as $record ) {
			$grouped[ (int) $record['resource_id'] ][] = $record;
		}
		return $grouped;
	}

	private function hidden_filters( array $filters ): void {
		foreach ( $filters as $name => $values ) {
			foreach ( $values as $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '">';
			}
		}
	}

	private function day_classes( DateTimeImmutable $day, DateTimeImmutable $now ): string {
		$classes = array();
		if ( (int) $day->format( 'N' ) >= 6 ) {
			$classes[] = ' is-weekend';
		}
		if ( $day->format( 'Y-m-d' ) === $now->setTimezone( $day->getTimezone() )->format( 'Y-m-d' ) ) {
			$classes[] = ' is-today';
		}
		return implode( '', $classes );
	}

	private function period_label( int $period ): string {
		if ( $this->presenter instanceof ModuleCalendarPresenterInterface ) {
			$labels = $this->presenter->filter_labels();
			$period_labels = isset( $labels['period_labels'] ) && is_array( $labels['period_labels'] ) ? $labels['period_labels'] : array();
			$label = $period_labels[ $period ] ?? '';
			if ( is_string( $label ) && '' !== trim( $label ) ) {
				return $label;
			}
		}
		/* translators: %d: number of days in the visible period. */
		$fallback = _n( '%d day', '%d days', $period, 'cnws-booking-system' );
		$format   = $this->filter_label( 1 === $period ? 'day_singular' : 'day_plural', $fallback );
		return sprintf( $format, $period );
	}

	private function period_heading( CalendarUiState $state ): string {
		$days = $state->days();
		$first = reset( $days );
		$last  = end( $days );
		return sprintf(
			/* translators: 1: visible period start, 2: visible period end. */
			__( '%1$s – %2$s', 'cnws-booking-system' ),
			wp_date( 'j M Y', $first->getTimestamp(), $state->timezone() ),
			wp_date( 'j M Y', $last->getTimestamp(), $state->timezone() )
		);
	}

	/** One label per hour; the calendar script hides labels that would not fit at the current zoom. */
	private function hour_ticks(): array {
		$ticks = array();
		for ( $minutes = $this->day_range[0]; $minutes <= $this->day_range[1]; $minutes += 60 ) {
			$ticks[] = $this->minutes_label( $minutes );
		}
		return $ticks;
	}

	/**
	 * The hours that matter in this view: from the earliest open time or booking to the latest, in whole hours.
	 *
	 * Falls back to the module's configured day when nothing is open or booked.
	 */
	private function visible_day_range( array $data, CalendarUiState $state ): array {
		$first = null;
		$last  = null;
		$spans = array();
		foreach ( $data['availability'] as $day ) {
			foreach ( array_merge( (array) ( $day['intervals'] ?? array() ), (array) ( $day['blocks'] ?? array() ) ) as $interval ) {
				$spans[] = array( $interval['starts_at'], $interval['ends_at'] );
			}
		}
		foreach ( $data['events'] as $event ) {
			$spans[] = array( $event['starts_at'], $event['ends_at'] );
		}
		foreach ( $spans as $span ) {
			$start = DateTimeImmutable::createFromInterface( $span[0] )->setTimezone( $state->timezone() );
			$end   = DateTimeImmutable::createFromInterface( $span[1] )->setTimezone( $state->timezone() );
			$from = (int) $start->format( 'G' ) * 60 + (int) $start->format( 'i' );
			$to   = (int) $end->format( 'G' ) * 60 + (int) $end->format( 'i' );
			if ( $start->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) {
				if ( 0 !== $to || $start->modify( '+1 day' )->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) {
					continue;
				}
				$to = 1440;
			}
			$first = null === $first ? $from : min( $first, $from );
			$last  = null === $last ? $to : max( $last, $to );
		}
		if ( null === $first || null === $last || $last <= $first ) {
			return array( $state->config()->day_start_minutes(), $state->config()->day_end_minutes() );
		}
		$first = intdiv( $first, 60 ) * 60;
		$last  = min( 1440, (int) ceil( $last / 60 ) * 60 );

		return array( $first, max( $last, min( 1440, $first + 240 ) ) );
	}

	private function minutes_label( int $minutes ): string {
		return sprintf( '%02d:%02d', intdiv( $minutes, 60 ) % 24, $minutes % 60 );
	}

	private function format_time( DateTimeInterface $date, CalendarUiState $state ): string {
		return DateTimeImmutable::createFromInterface( $date )->setTimezone( $state->timezone() )->format( 'H:i' );
	}

	private function statuses(): array {
		return array(
			'pending' => __( 'Pending', 'cnws-booking-system' ),
			'confirmed' => __( 'Confirmed', 'cnws-booking-system' ),
			'cancelled' => __( 'Cancelled', 'cnws-booking-system' ),
			'completed' => __( 'Completed', 'cnws-booking-system' ),
		);
	}

	private function page_subtitle(): string {
		return $this->presenter instanceof ModuleCalendarPresenterInterface ? $this->presenter->page_subtitle() : __( 'Shared read-only Calendar foundation', 'cnws-booking-system' );
	}

	private function empty_state(): array {
		return $this->presenter instanceof ModuleCalendarPresenterInterface ? $this->presenter->empty_state() : array( 'title' => __( 'Nothing to show yet', 'cnws-booking-system' ), 'message' => __( 'No resources or reservations are available for this view.', 'cnws-booking-system' ), 'actions' => array() );
	}

	private function day_index( string $date, CalendarUiState $state ): int {
		foreach ( $state->days() as $index => $day ) {
			if ( $date === $day->format( 'Y-m-d' ) ) {
				return (int) $index;
			}
		}
		return 0;
	}

	private function resource_content( array $resource ): array {
		if ( $this->presenter instanceof ModuleCalendarPresenterInterface ) {
			return array_merge( array( 'title' => '', 'metadata' => '' ), $this->presenter->resource_content( $resource ) );
		}
		return array(
			'title'    => (string) $resource['label'],
			/* translators: %d: number of simultaneous bookings. */
			'metadata' => sprintf( __( 'Capacity %d', 'cnws-booking-system' ), (int) $resource['capacity'] ),
		);
	}

	private function filter_label( string $key, string $fallback ): string {
		if ( ! $this->presenter instanceof ModuleCalendarPresenterInterface ) {
			return $fallback;
		}
		$labels = $this->presenter->filter_labels();
		return isset( $labels[ $key ] ) && '' !== trim( (string) $labels[ $key ] ) ? (string) $labels[ $key ] : $fallback;
	}
}
