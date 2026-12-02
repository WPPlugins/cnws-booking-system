<?php
/**
 * Shared availability screens markup.
 *
 * @package CNWSBooking
 */

namespace CNWSBooking\Admin\Availability;

use DateTimeImmutable;
use CNWSBooking\PublicApi\Availability\AvailabilityUiMount;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Escapes and renders the availability sections; all data arrives already loaded. */
final class AvailabilityRenderer {
	/** @var AvailabilityUiMount */ private $mount;

	public function __construct( AvailabilityUiMount $mount ) {
		$this->mount = $mount;
	}

	/**
	 * @param array            $state     section, resource_id, month, group, notice.
	 * @param array<int,array> $resources Resources in the active group, keyed by ID.
	 * @param array            $data      Section data loaded by the mount.
	 */
	public function render( array $state, array $resources, array $data ): string {
		ob_start();
		?><div class="cnwsbooking-av" data-cnwsbooking-av><?php
		$this->notice( $state['notice'] );
		if ( ! $this->mount->can_write() && '' !== $this->mount->locked_message() ) {
			?><div class="notice notice-warning inline"><p><?php echo esc_html( $this->mount->locked_message() ); ?></p></div><?php
		}
		$this->navigation( $state );
		if ( 'opening-hours' === $state['section'] ) {
			$this->opening_hours( $data['opening_hours'] );
			$this->plan_overview( $data['resources'], $data['plans'] );
		} elseif ( 'resource-schedule' === $state['section'] ) {
			$this->resource_schedule( $state, $resources, $data['schedule'], $data['opening_hours'] );
		} elseif ( 'exceptions' === $state['section'] ) {
			$this->exceptions( $state, $resources, $data['exceptions'] );
		} else {
			$this->month( $state, $resources, $data );
		}
		?></div><?php

		return (string) ob_get_clean();
	}

	private function notice( string $notice ): void {
		$messages = array(
			'saved'          => array( 'success', __( 'Availability saved.', 'cnws-booking-system' ) ),
			'removed'        => array( 'success', __( 'The block was removed.', 'cnws-booking-system' ) ),
			'locked'         => array( 'warning', __( 'Changes are not allowed right now.', 'cnws-booking-system' ) ),
			'invalid_time'   => array( 'error', __( 'Each time range must end after it starts.', 'cnws-booking-system' ) ),
			'overlap'        => array( 'error', __( 'Time ranges on the same day must not overlap.', 'cnws-booking-system' ) ),
			'invalid_period' => array( 'error', __( 'Each period needs a start and end date, and periods must not overlap.', 'cnws-booking-system' ) ),
			'invalid'        => array( 'error', __( 'The availability could not be saved because some values are invalid.', 'cnws-booking-system' ) ),
			'error'          => array( 'error', __( 'The availability could not be saved. Try again.', 'cnws-booking-system' ) ),
		);
		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}
		?><div class="notice notice-<?php echo esc_attr( $messages[ $notice ][0] ); ?> inline"><p><?php echo esc_html( $messages[ $notice ][1] ); ?></p></div><?php
	}

	private function navigation( array $state ): void {
		$items = array(
			'opening-hours'     => __( 'Opening hours', 'cnws-booking-system' ),
			'resource-schedule' => __( 'Resource plan', 'cnws-booking-system' ),
			'exceptions'        => __( 'Exceptions', 'cnws-booking-system' ),
			'month'             => __( 'Month', 'cnws-booking-system' ),
		);
		?><nav class="cnwsbooking-av-tabs" aria-label="<?php echo esc_attr__( 'Availability sections', 'cnws-booking-system' ); ?>"><?php
		foreach ( $items as $section => $label ) {
			$current = $section === $state['section'];
			?><a class="<?php echo $current ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->mount->url( array( 'availability_section' => $section ) ) ); ?>"<?php echo $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php
		}
		?></nav><?php
	}

	private function opening_hours( array $data ): void {
		$days = ! empty( $data['configured'] ) ? ( $data['days'] ?? array() ) : array();
		?><section class="cnwsbooking-av-card">
			<header><h2><?php echo esc_html__( 'Opening hours', 'cnws-booking-system' ); ?></h2><p><?php echo esc_html__( 'The normal bookable hours for each weekday. Add more time ranges to split a day, for example around lunch.', 'cnws-booking-system' ); ?></p></header>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-av-form>
				<?php $this->form_fields( 'opening_hours' ); ?>
				<?php $this->week_grid( 'days', $days, empty( $data['configured'] ) ); ?>
				<div class="cnwsbooking-av-options">
					<label><span><?php echo esc_html__( 'Start times every', 'cnws-booking-system' ); ?></span>
						<select name="slot_interval_minutes">
							<option value="0"><?php echo esc_html__( '15 minutes (standard)', 'cnws-booking-system' ); ?></option>
							<?php foreach ( \CNWSBooking\Core\Resources\Resource::SLOT_INTERVALS as $minutes ) : ?>
								<option value="<?php echo esc_attr( (string) $minutes ); ?>"<?php selected( (int) ( $data['slot_interval_minutes'] ?? 0 ), $minutes ); ?>><?php echo esc_html( sprintf( /* translators: %d: minutes. */ __( '%d minutes', 'cnws-booking-system' ), $minutes ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<p class="description"><?php echo esc_html__( 'Used for free times. A service or a person can have their own interval.', 'cnws-booking-system' ); ?></p>
				</div>
				<?php $this->periods( $data['periods'] ?? array(), __( 'Periods replace the normal opening hours between two dates, such as summer hours or Christmas.', 'cnws-booking-system' ) ); ?>
				<p class="cnwsbooking-av-error" data-av-error role="alert" hidden></p>
				<div class="cnwsbooking-av-actions"><button class="button button-primary" type="submit"<?php disabled( ! $this->mount->can_write() ); ?>><?php echo esc_html__( 'Save opening hours', 'cnws-booking-system' ); ?></button></div>
			</form>
		</section><?php
	}

	/** Which module resources follow the opening hours and which have their own plan. */
	private function plan_overview( array $resources, array $plans ): void {
		if ( empty( $resources ) ) {
			return;
		}
		$following = array();
		$own       = array();
		foreach ( $resources as $resource_id => $resource ) {
			if ( ! empty( $plans[ $resource_id ]['follows_opening_hours'] ) ) {
				$following[] = $resource;
			} else {
				$own[] = $resource;
			}
		}
		?><section class="cnwsbooking-av-card cnwsbooking-av-plans">
			<header><h2><?php echo esc_html__( 'Who follows the opening hours', 'cnws-booking-system' ); ?></h2><p><?php echo esc_html__( 'Resources without their own plan can be booked whenever you are open. Give a resource its own plan only when it differs, for example a court that closes earlier or a practitioner with fixed shifts.', 'cnws-booking-system' ); ?></p></header>
			<div class="cnwsbooking-av-plan-columns">
				<div><h3><?php echo esc_html__( 'Follow the opening hours', 'cnws-booking-system' ); ?></h3><?php $this->plan_links( $following, __( 'None', 'cnws-booking-system' ) ); ?></div>
				<div><h3><?php echo esc_html__( 'Own plan', 'cnws-booking-system' ); ?></h3><?php $this->plan_links( $own, __( 'None', 'cnws-booking-system' ) ); ?></div>
			</div>
		</section><?php
	}

	private function plan_links( array $resources, string $empty ): void {
		if ( empty( $resources ) ) {
			?><p class="cnwsbooking-av-empty"><?php echo esc_html( $empty ); ?></p><?php
			return;
		}
		?><ul class="cnwsbooking-av-plan-list"><?php foreach ( $resources as $resource ) : ?><li><a href="<?php echo esc_url( $this->mount->url( array( 'availability_section' => 'resource-schedule', 'resource_id' => (int) $resource['id'], 'group' => AvailabilityUiMount::ALL_GROUP ) ) ); ?>"><?php echo esc_html( (string) $resource['name'] ); ?></a></li><?php endforeach; ?></ul><?php
	}

	private function resource_schedule( array $state, array $resources, array $schedule, array $opening_hours ): void {
		$follows     = ! empty( $schedule['follows_opening_hours'] );
		$fortnightly = 'fortnightly' === ( $schedule['recurrence'] ?? 'weekly' );
		$week_one    = $fortnightly ? ( $schedule['weeks'][1] ?? array() ) : ( $schedule['days'] ?? array() );
		if ( $follows && ! empty( $opening_hours['configured'] ) ) {
			$week_one = $opening_hours['days'] ?? array();
		}
		$week_two    = $schedule['weeks'][2] ?? array();
		$anchor      = (string) ( $schedule['anchor_date'] ?? ( new DateTimeImmutable( 'monday this week', wp_timezone() ) )->format( 'Y-m-d' ) );
		?><section class="cnwsbooking-av-card">
			<header><h2><?php echo esc_html__( 'Resource plan', 'cnws-booking-system' ); ?></h2><p><?php echo esc_html__( 'Choose a resource and set when it can be booked.', 'cnws-booking-system' ); ?></p></header>
			<?php $this->group_filter( $state ); ?>
			<?php $this->resource_picker( $state, $resources, 'resource-schedule' ); ?>
			<?php if ( $state['resource_id'] < 1 ) : ?>
				<?php $this->empty_state( empty( $resources ) ? __( 'No resources in this group yet.', 'cnws-booking-system' ) : __( 'Select the resource whose plan you want to change.', 'cnws-booking-system' ) ); ?>
			<?php else : ?>
				<?php if ( $follows ) : ?>
					<div class="notice notice-info inline cnwsbooking-av-follows"><p><strong><?php echo esc_html__( 'Follows the opening hours.', 'cnws-booking-system' ); ?></strong> <?php echo esc_html__( 'This resource can be booked whenever you are open. Save an own plan below only if it differs.', 'cnws-booking-system' ); ?></p></div>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="cnwsbooking-av-follow-again" data-av-confirm-follow>
						<?php $this->form_fields( 'follow_opening_hours', array( 'resource_id' => $state['resource_id'] ) ); ?>
						<p><?php echo esc_html__( 'This resource has its own plan.', 'cnws-booking-system' ); ?> <button class="button button-small" type="submit"<?php disabled( ! $this->mount->can_write() ); ?>><?php echo esc_html__( 'Follow the opening hours again', 'cnws-booking-system' ); ?></button></p>
					</form>
				<?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-av-form data-av-schedule>
					<?php $this->form_fields( 'schedule', array( 'resource_id' => $state['resource_id'] ) ); ?>
					<div class="cnwsbooking-av-options">
						<label><span><?php echo esc_html__( 'Repeats', 'cnws-booking-system' ); ?></span>
							<select name="recurrence" data-av-recurrence>
								<option value="weekly"<?php selected( ! $fortnightly ); ?>><?php echo esc_html__( 'Every week', 'cnws-booking-system' ); ?></option>
								<option value="fortnightly"<?php selected( $fortnightly ); ?>><?php echo esc_html__( 'Every two weeks', 'cnws-booking-system' ); ?></option>
							</select>
						</label>
						<label data-av-fortnightly<?php echo $fortnightly ? '' : ' hidden'; ?>><span><?php echo esc_html__( 'Week 1 starts on Monday', 'cnws-booking-system' ); ?></span><input type="date" name="anchor_date" value="<?php echo esc_attr( $anchor ); ?>"></label>
					</div>
					<h3 class="cnwsbooking-av-week-title" data-av-fortnightly<?php echo $fortnightly ? '' : ' hidden'; ?>><?php echo esc_html__( 'Week 1', 'cnws-booking-system' ); ?></h3>
					<?php $this->week_grid( 'weeks[1]', $week_one, false, 'week-1' ); ?>
					<div data-av-fortnightly<?php echo $fortnightly ? '' : ' hidden'; ?>>
						<div class="cnwsbooking-av-week-heading"><h3 class="cnwsbooking-av-week-title"><?php echo esc_html__( 'Week 2', 'cnws-booking-system' ); ?></h3><button class="button" type="button" data-av-copy-week><?php echo esc_html__( 'Copy week 1 to week 2', 'cnws-booking-system' ); ?></button></div>
						<?php $this->week_grid( 'weeks[2]', $week_two, false, 'week-2' ); ?>
					</div>
					<?php $this->periods( $schedule['periods'] ?? array(), __( 'Periods replace the normal plan between two dates, such as summer hours or holidays.', 'cnws-booking-system' ) ); ?>
					<p class="cnwsbooking-av-error" data-av-error role="alert" hidden></p>
					<div class="cnwsbooking-av-actions"><button class="button button-primary" type="submit"<?php disabled( ! $this->mount->can_write() ); ?>><?php echo $follows ? esc_html__( 'Save own plan', 'cnws-booking-system' ) : esc_html__( 'Save resource plan', 'cnws-booking-system' ); ?></button></div>
				</form>
			<?php endif; ?>
		</section><?php
	}

	private function exceptions( array $state, array $resources, array $rows ): void {
		?><section class="cnwsbooking-av-card">
			<header><h2><?php echo esc_html__( 'Blocks and exceptions', 'cnws-booking-system' ); ?></h2><p><?php echo esc_html__( 'Close a resource for a whole day or for part of a day, for example for holidays, illness or maintenance.', 'cnws-booking-system' ); ?></p></header>
			<?php $this->group_filter( $state ); ?>
			<?php $this->resource_picker( $state, $resources, 'exceptions', true ); ?>
			<?php if ( $state['resource_id'] < 1 ) : ?>
				<?php $this->empty_state( empty( $resources ) ? __( 'No resources in this group yet.', 'cnws-booking-system' ) : __( 'Select a resource to see and add its blocks.', 'cnws-booking-system' ) ); ?>
			<?php else : ?>
				<details class="cnwsbooking-av-panel"<?php echo empty( $rows ) ? ' open' : ''; ?>>
					<summary class="button"><?php echo esc_html__( 'Add block', 'cnws-booking-system' ); ?></summary>
					<?php $this->exception_form( $state, array() ); ?>
				</details>
				<?php if ( empty( $rows ) ) : ?>
					<?php $this->empty_state( __( 'No blocks this month.', 'cnws-booking-system' ) ); ?>
				<?php else : ?>
					<ul class="cnwsbooking-av-list">
						<?php foreach ( $rows as $row ) : ?>
							<li>
								<div class="cnwsbooking-av-list-main"><strong><?php echo esc_html( $this->date_label( (string) $row['date'] ) ); ?></strong> <span><?php echo esc_html( $this->block_label( $row ) ); ?></span><?php if ( '' !== (string) ( $row['note'] ?? '' ) ) : ?> <span class="cnwsbooking-av-note"><?php echo esc_html( (string) $row['note'] ); ?></span><?php endif; ?></div>
								<div class="cnwsbooking-av-list-actions">
									<details class="cnwsbooking-av-panel"><summary class="button button-small"><?php echo esc_html__( 'Edit', 'cnws-booking-system' ); ?></summary><?php $this->exception_form( $state, $row ); ?></details>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-av-confirm>
										<?php $this->form_fields( 'remove_exception', array( 'resource_id' => $state['resource_id'], 'exception_id' => (int) $row['id'], 'month' => $state['month'] ) ); ?>
										<button class="button-link button-link-delete" type="submit"<?php disabled( ! $this->mount->can_write() ); ?>><?php echo esc_html__( 'Remove', 'cnws-booking-system' ); ?></button>
									</form>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			<?php endif; ?>
		</section><?php
	}

	private function exception_form( array $state, array $row ): void {
		$whole_day = empty( $row ) || ! empty( $row['whole_day'] );
		$fields    = array( 'resource_id' => $state['resource_id'], 'month' => $state['month'] );
		if ( ! empty( $row['id'] ) ) {
			$fields['exception_id'] = (int) $row['id'];
		}
		?><form class="cnwsbooking-av-exception" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-av-exception>
			<?php $this->form_fields( 'save_exception', $fields ); ?>
			<label><span><?php echo esc_html__( 'Date', 'cnws-booking-system' ); ?></span><input type="date" name="date" value="<?php echo esc_attr( (string) ( $row['date'] ?? '' ) ); ?>" required></label>
			<label class="cnwsbooking-av-check"><input type="checkbox" name="whole_day" value="1" data-av-whole-day<?php checked( $whole_day ); ?>><span><?php echo esc_html__( 'Whole day', 'cnws-booking-system' ); ?></span></label>
			<label data-av-partial<?php echo $whole_day ? ' hidden' : ''; ?>><span><?php echo esc_html__( 'From', 'cnws-booking-system' ); ?></span><input type="time" name="start" value="<?php echo esc_attr( (string) ( $row['start'] ?? '12:00' ) ); ?>"></label>
			<label data-av-partial<?php echo $whole_day ? ' hidden' : ''; ?>><span><?php echo esc_html__( 'To', 'cnws-booking-system' ); ?></span><input type="time" name="end" value="<?php echo esc_attr( '24:00' === ( $row['end'] ?? '' ) ? '00:00' : (string) ( $row['end'] ?? '13:00' ) ); ?>"></label>
			<label class="cnwsbooking-av-wide"><span><?php echo esc_html__( 'Note', 'cnws-booking-system' ); ?></span><input type="text" name="note" maxlength="191" value="<?php echo esc_attr( (string) ( $row['note'] ?? '' ) ); ?>"></label>
			<div class="cnwsbooking-av-actions"><button class="button button-primary" type="submit"<?php disabled( ! $this->mount->can_write() ); ?>><?php echo empty( $row ) ? esc_html__( 'Add block', 'cnws-booking-system' ) : esc_html__( 'Update block', 'cnws-booking-system' ); ?></button></div>
		</form><?php
	}

	private function month( array $state, array $resources, array $data ): void {
		$first    = new DateTimeImmutable( $state['month'] . '-01', wp_timezone() );
		$previous = $first->modify( '-1 month' )->format( 'Y-m' );
		$next     = $first->modify( '+1 month' )->format( 'Y-m' );
		$base     = array( 'availability_section' => 'month', 'resource_id' => $state['resource_id'] > 0 ? $state['resource_id'] : null );
		$today    = wp_date( 'Y-m-d' );
		$days     = array();
		foreach ( $data['days'] ?? array() as $day ) {
			$days[ $day['date'] ] = $day;
		}
		?><section class="cnwsbooking-av-card">
			<header><h2><?php echo esc_html__( 'Month', 'cnws-booking-system' ); ?></h2><p><?php echo esc_html__( 'Blocks per day and, for staff, how many are working. Choose one resource to see its working hours.', 'cnws-booking-system' ); ?></p></header>
			<?php $this->group_filter( $state ); ?>
			<div class="cnwsbooking-av-month-bar">
				<a class="button" href="<?php echo esc_url( $this->mount->url( array_filter( $base + array( 'month' => $previous ) ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Previous month', 'cnws-booking-system' ); ?>">&lsaquo;</a>
				<h3><?php echo esc_html( wp_date( 'F Y', $first->getTimestamp() ) ); ?></h3>
				<a class="button" href="<?php echo esc_url( $this->mount->url( array_filter( $base + array( 'month' => $next ) ) ) ); ?>" aria-label="<?php echo esc_attr__( 'Next month', 'cnws-booking-system' ); ?>">&rsaquo;</a>
				<?php $this->resource_picker( $state, $resources, 'month', true, true ); ?>
			</div>
			<?php if ( ! empty( $data['truncated'] ) ) : ?>
				<div class="notice notice-info inline"><p><?php echo esc_html__( 'Only the first 200 resources are shown. Choose a group to narrow the view.', 'cnws-booking-system' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $state['resource_id'] < 1 && '' !== $this->mount->on_duty_group() ) : ?>
				<p class="cnwsbooking-av-legend"><span class="cnwsbooking-av-duty"><?php echo esc_html__( 'Staff working', 'cnws-booking-system' ); ?></span> <span class="cnwsbooking-av-duty is-one"><?php echo esc_html__( 'Only one', 'cnws-booking-system' ); ?></span> <span class="cnwsbooking-av-duty is-none"><?php echo esc_html__( 'Nobody', 'cnws-booking-system' ); ?></span> <span class="cnwsbooking-av-blocks-count"><?php echo esc_html__( 'Blocks', 'cnws-booking-system' ); ?></span></p>
			<?php endif; ?>
			<div class="cnwsbooking-av-calendar" aria-label="<?php echo esc_attr( wp_date( 'F Y', $first->getTimestamp() ) ); ?>">
				<div class="cnwsbooking-av-calendar-head" aria-hidden="true"><?php foreach ( $this->weekday_names( true ) as $name ) : ?><span><?php echo esc_html( $name ); ?></span><?php endforeach; ?></div>
				<div class="cnwsbooking-av-calendar-body">
					<?php $first_weekday = (int) $first->format( 'N' ); ?><?php for ( $blank = 1; $blank < $first_weekday; ++$blank ) : ?><span class="cnwsbooking-av-day is-blank" aria-hidden="true"></span><?php endfor; ?>
					<?php foreach ( $data['dates'] as $date ) : $entry = $data['summary'][ $date ]; $day = $days[ $date ] ?? null; ?>
						<div class="cnwsbooking-av-day<?php echo $date === $today ? ' is-today' : ''; ?><?php echo null !== $day ? ( $day['available'] ? ' is-available' : ' is-closed' ) : ''; ?>">
							<span class="cnwsbooking-av-day-number"><?php echo esc_html( (string) (int) substr( $date, 8, 2 ) ); ?></span>
							<?php if ( null !== $day ) : ?>
								<?php if ( $day['available'] ) : ?>
									<?php foreach ( $day['intervals'] as $interval ) : ?><small><?php echo esc_html( $this->range_label( $interval['start'], $interval['end'] ) ); ?></small><?php endforeach; ?>
								<?php else : ?>
									<small><?php echo esc_html__( 'Not available', 'cnws-booking-system' ); ?></small>
								<?php endif; ?>
							<?php endif; ?>
							<?php if ( null !== $entry['on_duty'] ) : $count = (int) $entry['on_duty']; ?>
								<span class="cnwsbooking-av-duty<?php echo 0 === $count ? ' is-none' : ( 1 === $count ? ' is-one' : '' ); ?>"><span class="cnwsbooking-av-full"><?php echo esc_html( sprintf( /* translators: %d: number of staff working that day. */ _n( '%d working', '%d working', $count, 'cnws-booking-system' ), $count ) ); ?></span><span class="cnwsbooking-av-short" aria-hidden="true"><?php echo esc_html( (string) $count ); ?></span></span>
							<?php endif; ?>
							<?php if ( ! empty( $entry['blocks'] ) ) : $blocks = count( $entry['blocks'] ); ?>
								<details class="cnwsbooking-av-blocks">
									<summary class="cnwsbooking-av-blocks-count"><span class="cnwsbooking-av-full"><?php echo esc_html( sprintf( /* translators: %d: number of blocks that day. */ _n( '%d block', '%d blocks', $blocks, 'cnws-booking-system' ), $blocks ) ); ?></span><span class="cnwsbooking-av-short" aria-hidden="true"><?php echo esc_html( (string) $blocks ); ?></span></summary>
									<ul><?php foreach ( $entry['blocks'] as $block ) : ?><li><?php if ( $state['resource_id'] < 1 ) : ?><strong><?php echo esc_html( $block['name'] ); ?></strong> <?php endif; ?><?php echo esc_html( $this->block_label( $block ) ); ?><?php if ( '' !== $block['note'] ) : ?> · <?php echo esc_html( $block['note'] ); ?><?php endif; ?></li><?php endforeach; ?></ul>
								</details>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</section><?php
	}

	/** Render one weekday grid whose fields are named `{prefix}[weekday][open|ranges][…]`. */
	private function week_grid( string $prefix, array $days, bool $default_open = false, string $id = '' ): void {
		?><div class="cnwsbooking-av-week" data-av-week<?php echo '' !== $id ? ' data-av-week-id="' . esc_attr( $id ) . '"' : ''; ?>>
			<?php foreach ( $this->weekday_names() as $weekday => $name ) : $ranges = $days[ $weekday ] ?? array(); $open = ! empty( $ranges ) || ( $default_open && $weekday <= 5 ); $name_prefix = $prefix . '[' . $weekday . ']'; ?>
				<div class="cnwsbooking-av-weekday<?php echo $open ? '' : ' is-closed'; ?>" data-av-day data-av-name="<?php echo esc_attr( $name_prefix ); ?>" data-av-next="<?php echo esc_attr( (string) max( 1, count( $ranges ) ) ); ?>">
					<label class="cnwsbooking-av-check cnwsbooking-av-day-name"><input type="checkbox" name="<?php echo esc_attr( $name_prefix . '[open]' ); ?>" value="1" data-av-open<?php checked( $open ); ?>><span><?php echo esc_html( $name ); ?></span></label>
					<div class="cnwsbooking-av-ranges" data-av-ranges>
						<?php foreach ( empty( $ranges ) ? array( array( 'start' => '09:00', 'end' => '17:00' ) ) : $ranges as $index => $range ) : ?>
							<?php $this->range_row( $name_prefix . '[ranges][' . $index . ']', $range['start'], $range['end'], $name ); ?>
						<?php endforeach; ?>
						<button class="button button-small cnwsbooking-av-add" type="button" data-av-add-range><?php echo esc_html__( 'Add time range', 'cnws-booking-system' ); ?></button>
					</div>
					<span class="cnwsbooking-av-closed"><?php echo esc_html__( 'Closed', 'cnws-booking-system' ); ?></span>
				</div>
			<?php endforeach; ?>
			<div class="cnwsbooking-av-week-tools"><button class="button button-small" type="button" data-av-copy-monday><?php echo esc_html__( 'Copy Monday to all weekdays', 'cnws-booking-system' ); ?></button></div>
			<template data-av-range-template><?php $this->range_row( '__NAME__', '09:00', '17:00', '' ); ?></template>
		</div><?php
	}

	private function range_row( string $name, string $start, string $end, string $day_name ): void {
		$end = '24:00' === $end ? '00:00' : $end;
		?><div class="cnwsbooking-av-range" data-av-range>
			<input type="time" name="<?php echo esc_attr( $name . '[start]' ); ?>" value="<?php echo esc_attr( $start ); ?>" aria-label="<?php echo esc_attr( '' !== $day_name ? sprintf( /* translators: %s: weekday name. */ __( '%s from', 'cnws-booking-system' ), $day_name ) : __( 'From', 'cnws-booking-system' ) ); ?>" data-av-start>
			<span aria-hidden="true">–</span>
			<input type="time" name="<?php echo esc_attr( $name . '[end]' ); ?>" value="<?php echo esc_attr( $end ); ?>" aria-label="<?php echo esc_attr( '' !== $day_name ? sprintf( /* translators: %s: weekday name. */ __( '%s to', 'cnws-booking-system' ), $day_name ) : __( 'To', 'cnws-booking-system' ) ); ?>" data-av-end>
			<button class="button-link cnwsbooking-av-remove" type="button" data-av-remove-range aria-label="<?php echo esc_attr__( 'Remove time range', 'cnws-booking-system' ); ?>">&times;</button>
		</div><?php
	}

	private function periods( array $periods, string $description ): void {
		?><fieldset class="cnwsbooking-av-periods" data-av-periods>
			<legend><?php echo esc_html__( 'Periods', 'cnws-booking-system' ); ?></legend>
			<p class="description"><?php echo esc_html( $description ); ?></p>
			<div data-av-period-list>
				<?php foreach ( array_values( $periods ) as $index => $period ) : ?>
					<?php $this->period( (string) $index, $period ); ?>
				<?php endforeach; ?>
			</div>
			<button class="button" type="button" data-av-add-period><?php echo esc_html__( 'Add period', 'cnws-booking-system' ); ?></button>
			<template data-av-period-template><?php $this->period( '__PERIOD__', array() ); ?></template>
		</fieldset><?php
	}

	private function period( string $index, array $period ): void {
		$prefix = 'periods[' . $index . ']';
		$label  = (string) ( $period['label'] ?? '' );
		?><details class="cnwsbooking-av-period" data-av-period<?php echo empty( $period ) ? ' open' : ''; ?>>
			<summary><strong data-av-period-title><?php echo esc_html( '' !== $label ? $label : __( 'New period', 'cnws-booking-system' ) ); ?></strong><?php if ( ! empty( $period ) ) : ?> <span><?php echo esc_html( $this->date_label( (string) $period['valid_from'] ) . ' – ' . $this->date_label( (string) $period['valid_to'] ) ); ?></span><?php endif; ?></summary>
			<div class="cnwsbooking-av-period-fields">
				<label><span><?php echo esc_html__( 'Name', 'cnws-booking-system' ); ?></span><input type="text" name="<?php echo esc_attr( $prefix . '[label]' ); ?>" value="<?php echo esc_attr( $label ); ?>" maxlength="100" placeholder="<?php echo esc_attr__( 'For example Summer', 'cnws-booking-system' ); ?>" data-av-period-label></label>
				<label><span><?php echo esc_html__( 'From', 'cnws-booking-system' ); ?></span><input type="date" name="<?php echo esc_attr( $prefix . '[valid_from]' ); ?>" value="<?php echo esc_attr( (string) ( $period['valid_from'] ?? '' ) ); ?>" required data-av-period-from></label>
				<label><span><?php echo esc_html__( 'To', 'cnws-booking-system' ); ?></span><input type="date" name="<?php echo esc_attr( $prefix . '[valid_to]' ); ?>" value="<?php echo esc_attr( (string) ( $period['valid_to'] ?? '' ) ); ?>" required data-av-period-to></label>
				<button class="button-link button-link-delete" type="button" data-av-remove-period><?php echo esc_html__( 'Remove period', 'cnws-booking-system' ); ?></button>
			</div>
			<?php $this->week_grid( $prefix . '[days]', $period['days'] ?? array(), empty( $period ) ); ?>
		</details><?php
	}

	private function group_filter( array $state ): void {
		$groups = $this->mount->resource_groups();
		if ( count( $groups ) < 2 ) {
			return;
		}
		$items = array( AvailabilityUiMount::ALL_GROUP => __( 'All', 'cnws-booking-system' ) );
		foreach ( $groups as $key => $group ) {
			$items[ $key ] = $group['label'];
		}
		?><nav class="cnwsbooking-av-groups" aria-label="<?php echo esc_attr__( 'Resource type', 'cnws-booking-system' ); ?>"><?php
		foreach ( $items as $key => $label ) {
			$current = $key === $state['group'];
			$args    = array( 'availability_section' => $state['section'], 'group' => $key, 'month' => 'month' === $state['section'] || 'exceptions' === $state['section'] ? $state['month'] : null );
			?><a class="<?php echo $current ? 'is-active' : ''; ?>" href="<?php echo esc_url( $this->mount->url( array_filter( $args ) ) ); ?>"<?php echo $current ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php
		}
		?></nav><?php
	}

	private function resource_picker( array $state, array $resources, string $section, bool $with_month = false, bool $optional = false ): void {
		?><form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="cnwsbooking-av-picker">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->mount->page_slug() ); ?>">
			<?php foreach ( $this->mount->base_args() as $key => $value ) : ?><input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>"><?php endforeach; ?>
			<input type="hidden" name="availability_section" value="<?php echo esc_attr( $section ); ?>">
			<label><span><?php echo esc_html__( 'Resource', 'cnws-booking-system' ); ?></span>
				<select name="resource_id" data-av-autosubmit>
					<option value=""><?php echo $optional ? esc_html__( 'All resources', 'cnws-booking-system' ) : esc_html__( 'Select resource', 'cnws-booking-system' ); ?></option>
					<?php foreach ( $resources as $resource ) : ?><option value="<?php echo esc_attr( (string) $resource['id'] ); ?>"<?php selected( $state['resource_id'], (int) $resource['id'] ); ?>><?php echo esc_html( (string) $resource['name'] ); ?></option><?php endforeach; ?>
				</select>
			</label>
			<?php if ( $with_month && 'month' !== $section ) : ?>
				<label><span><?php echo esc_html__( 'Month', 'cnws-booking-system' ); ?></span><input type="month" name="month" value="<?php echo esc_attr( $state['month'] ); ?>" data-av-autosubmit></label>
			<?php elseif ( 'month' === $section ) : ?>
				<input type="hidden" name="month" value="<?php echo esc_attr( $state['month'] ); ?>">
			<?php endif; ?>
			<noscript><button class="button" type="submit"><?php echo esc_html__( 'Show', 'cnws-booking-system' ); ?></button></noscript>
		</form><?php
	}

	private function form_fields( string $command, array $fields = array() ): void {
		?><input type="hidden" name="action" value="<?php echo esc_attr( $this->mount->action() ); ?>"><input type="hidden" name="command" value="<?php echo esc_attr( $command ); ?>"><?php
		foreach ( $fields as $name => $value ) {
			?><input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>"><?php
		}
		wp_nonce_field( $this->mount->nonce_action() );
	}

	private function empty_state( string $message ): void {
		?><p class="cnwsbooking-av-empty"><?php echo esc_html( $message ); ?></p><?php
	}

	private function block_label( array $row ): string {
		return ! empty( $row['whole_day'] ) ? __( 'Whole day', 'cnws-booking-system' ) : $this->range_label( (string) ( $row['start'] ?? '' ), (string) ( $row['end'] ?? '' ) );
	}

	private function range_label( string $start, string $end ): string {
		return $start . '–' . $end;
	}

	private function date_label( string $date ): string {
		$value = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		return false === $value ? $date : wp_date( 'j. M Y', $value->getTimestamp() );
	}

	/** @return array<int,string> */
	private function weekday_names( bool $short = false ): array {
		return $short
			? array( 1 => __( 'Mon', 'cnws-booking-system' ), __( 'Tue', 'cnws-booking-system' ), __( 'Wed', 'cnws-booking-system' ), __( 'Thu', 'cnws-booking-system' ), __( 'Fri', 'cnws-booking-system' ), __( 'Sat', 'cnws-booking-system' ), __( 'Sun', 'cnws-booking-system' ) )
			: array( 1 => __( 'Monday', 'cnws-booking-system' ), __( 'Tuesday', 'cnws-booking-system' ), __( 'Wednesday', 'cnws-booking-system' ), __( 'Thursday', 'cnws-booking-system' ), __( 'Friday', 'cnws-booking-system' ), __( 'Saturday', 'cnws-booking-system' ), __( 'Sunday', 'cnws-booking-system' ) );
	}
}
