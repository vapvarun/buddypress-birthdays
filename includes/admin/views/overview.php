<?php
/**
 * Overview dashboard partial: rendered inside layout.php.
 *
 * @package BP_Birthdays
 * @since   2.5.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parent view provides $settings + $page_url.
 *
 * @var array  $settings bp_birthdays_settings (defaults applied).
 * @var string $page_url Base URL (admin.php?page=bp-birthday-settings).
 */

$bbd_field_id    = isset( $settings['default_field_id'] ) ? (int) $settings['default_field_id'] : 0;
$bbd_date_fields = BP_Birthdays_Admin_Panel::get_date_fields();
$bbd_field_count = count( $bbd_date_fields );

// Resolve the field actually in use: the same resolver the cron, shortcode
// and widget read (the pick on General, else the first date field).
$bbd_used_field_id = BP_Birthdays_Helpers::get_birthday_field_id();
$bbd_field_label   = '';
foreach ( $bbd_date_fields as $bbd_field ) {
	if ( (int) $bbd_field['id'] === $bbd_used_field_id && $bbd_used_field_id > 0 ) {
		$bbd_field_label = $bbd_field['name'];
		break;
	}
}
$bbd_field_is_fallback = '' !== $bbd_field_label && $bbd_used_field_id !== $bbd_field_id;

// Feature status flags.
$bbd_email_on        = ! empty( $settings['email_enabled'] );
$bbd_admin_email_on  = ! empty( $settings['admin_email_enabled'] );
$bbd_activity_on     = ! empty( $settings['activity_enabled'] );
$bbd_notification_on = ! empty( $settings['notification_enabled'] );
$bbd_confetti_on     = ! empty( $settings['confetti_enabled'] );
$bbd_zodiac_on       = ! empty( $settings['zodiac_enabled'] );

// A channel only runs while its BuddyPress component is active (the cron
// skips it otherwise), so the status below reports the effective state.
$bbd_activity_component = function_exists( 'bp_is_active' ) && bp_is_active( 'activity' );
$bbd_notif_component    = function_exists( 'bp_is_active' ) && bp_is_active( 'notifications' );
$bbd_activity_on        = $bbd_activity_on && $bbd_activity_component;
$bbd_notification_on    = $bbd_notification_on && $bbd_notif_component;

// Count of channels currently switched on.
$bbd_channels_on = (int) $bbd_email_on + (int) $bbd_activity_on + (int) $bbd_notification_on;

$bbd_cache_minutes = BP_Birthdays_Admin::clamp_cache_duration( isset( $settings['cache_duration'] ) ? $settings['cache_duration'] : 30 );

$bbd_general_url  = $page_url . '&tab=general';
$bbd_email_url    = $page_url . '&tab=email';
$bbd_activity_url = $page_url . '&tab=activity';
$bbd_notif_url    = $page_url . '&tab=notifications';
$bbd_display_url  = $page_url . '&tab=display';
?>

<?php if ( '' === $bbd_field_label ) : ?>
	<div class="bbd-notice bbd-notice--warn">
		<span class="dashicons dashicons-warning" aria-hidden="true"></span>
		<span>
			<?php esc_html_e( 'This site has no date field for birthdays yet. Add a Date Selector field under Users > Profile Fields, then pick it here so emails, activity posts, and notifications know where to read from.', 'birthday-widget-for-buddypress' ); ?>
			<a href="<?php echo esc_url( $bbd_general_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Set it now', 'birthday-widget-for-buddypress' ); ?></a>
		</span>
	</div>
<?php elseif ( $bbd_field_is_fallback ) : ?>
	<div class="bbd-notice bbd-notice--info">
		<span class="dashicons dashicons-info" aria-hidden="true"></span>
		<span>
			<?php
			printf(
				/* translators: %s: xProfile field name, e.g. "Birthday". */
				esc_html__( 'Using %s, the first date field on this site. Birthdays already work; pick a different field only if this is the wrong one.', 'birthday-widget-for-buddypress' ),
				'<strong>' . esc_html( $bbd_field_label ) . '</strong>'
			);
			?>
			<a href="<?php echo esc_url( $bbd_general_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Pick a field', 'birthday-widget-for-buddypress' ); ?></a>
		</span>
	</div>
<?php endif; ?>

<div class="bbd-stats-grid">
	<div class="bbd-stat">
		<p class="bbd-stat__label"><?php esc_html_e( 'Birthday Field', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-stat__value">
			<?php
			if ( '' !== $bbd_field_label ) {
				echo esc_html( $bbd_field_label );
			} else {
				echo esc_html__( 'Not set', 'birthday-widget-for-buddypress' );
			}
			?>
		</p>
		<p class="bbd-stat__trend"><?php esc_html_e( 'xProfile field used for birthdays', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<div class="bbd-stat">
		<p class="bbd-stat__label"><?php esc_html_e( 'Available Date Fields', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-stat__value"><?php echo esc_html( number_format_i18n( $bbd_field_count ) ); ?></p>
		<p class="bbd-stat__trend"><?php esc_html_e( 'Datebox / birthdate xProfile fields', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<div class="bbd-stat">
		<p class="bbd-stat__label"><?php esc_html_e( 'Channels On', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-stat__value"><?php echo esc_html( number_format_i18n( $bbd_channels_on ) ); ?> / 3</p>
		<p class="bbd-stat__trend"><?php esc_html_e( 'Email, activity, notifications', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<div class="bbd-stat">
		<p class="bbd-stat__label"><?php esc_html_e( 'Cache Duration', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-stat__value">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: number of minutes */
					_n( '%s min', '%s min', $bbd_cache_minutes, 'birthday-widget-for-buddypress' ),
					number_format_i18n( $bbd_cache_minutes )
				)
			);
			?>
		</p>
		<p class="bbd-stat__trend"><?php esc_html_e( 'How long birthday data is cached', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
</div>

<div class="bbd-card">
	<div class="bbd-card__head">
		<p class="bbd-card__title"><?php esc_html_e( 'Current Configuration', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-card__desc"><?php esc_html_e( 'What happens right now on member birthdays.', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<table class="form-table">
		<tr>
			<th scope="row"><?php esc_html_e( 'Birthday emails', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<?php if ( $bbd_email_on ) : ?>
					<span class="bbd-status bbd-status--on"><?php esc_html_e( 'On: members get a greeting email on their birthday', 'birthday-widget-for-buddypress' ); ?></span>
				<?php else : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off', 'birthday-widget-for-buddypress' ); ?></span>
					<a href="<?php echo esc_url( $bbd_email_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Turn on', 'birthday-widget-for-buddypress' ); ?></a>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Admin summary email', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<?php if ( $bbd_admin_email_on ) : ?>
					<span class="bbd-status bbd-status--on"><?php esc_html_e( 'On: a daily summary of birthdays is emailed to the admin', 'birthday-widget-for-buddypress' ); ?></span>
				<?php else : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off', 'birthday-widget-for-buddypress' ); ?></span>
					<a href="<?php echo esc_url( $bbd_email_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Turn on', 'birthday-widget-for-buddypress' ); ?></a>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Activity feed posts', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<?php if ( $bbd_activity_on ) : ?>
					<span class="bbd-status bbd-status--on"><?php esc_html_e( 'On: a post is added to the activity feed on each birthday', 'birthday-widget-for-buddypress' ); ?></span>
				<?php elseif ( ! $bbd_activity_component ) : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off: the BuddyPress Activity component is inactive', 'birthday-widget-for-buddypress' ); ?></span>
				<?php else : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off', 'birthday-widget-for-buddypress' ); ?></span>
					<a href="<?php echo esc_url( $bbd_activity_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Turn on', 'birthday-widget-for-buddypress' ); ?></a>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'BuddyPress notifications', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<?php if ( $bbd_notification_on ) : ?>
					<span class="bbd-status bbd-status--on"><?php esc_html_e( 'On: members are notified about birthdays', 'birthday-widget-for-buddypress' ); ?></span>
				<?php elseif ( ! $bbd_notif_component ) : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off: the BuddyPress Notifications component is inactive', 'birthday-widget-for-buddypress' ); ?></span>
				<?php else : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off', 'birthday-widget-for-buddypress' ); ?></span>
					<a href="<?php echo esc_url( $bbd_notif_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Turn on', 'birthday-widget-for-buddypress' ); ?></a>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Display extras', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<?php if ( $bbd_confetti_on || $bbd_zodiac_on ) : ?>
					<span class="bbd-status bbd-status--on">
						<?php
						if ( $bbd_confetti_on && $bbd_zodiac_on ) {
							esc_html_e( 'Confetti animation and zodiac signs are on', 'birthday-widget-for-buddypress' );
						} elseif ( $bbd_confetti_on ) {
							esc_html_e( 'Confetti animation is on', 'birthday-widget-for-buddypress' );
						} else {
							esc_html_e( 'Zodiac signs are on', 'birthday-widget-for-buddypress' );
						}
						?>
					</span>
				<?php else : ?>
					<span class="bbd-status bbd-status--off"><?php esc_html_e( 'Off', 'birthday-widget-for-buddypress' ); ?></span>
					<a href="<?php echo esc_url( $bbd_display_url ); ?>" class="bbd-inline-hint"><?php esc_html_e( 'Configure', 'birthday-widget-for-buddypress' ); ?></a>
				<?php endif; ?>
			</td>
		</tr>
	</table>
</div>

<div class="bbd-card">
	<div class="bbd-card__head">
		<p class="bbd-card__title"><?php esc_html_e( 'Quick Actions', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<div class="bbd-card__body">
		<div class="bbd-save-bar bbd-save-bar--wrap">
			<a href="<?php echo esc_url( $bbd_general_url ); ?>" class="bbd-btn bbd-btn-secondary">
				<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
				<?php esc_html_e( 'General Settings', 'birthday-widget-for-buddypress' ); ?>
			</a>
			<a href="<?php echo esc_url( $bbd_email_url ); ?>" class="bbd-btn bbd-btn-secondary">
				<span class="dashicons dashicons-email" aria-hidden="true"></span>
				<?php esc_html_e( 'Email Notifications', 'birthday-widget-for-buddypress' ); ?>
			</a>
			<a href="<?php echo esc_url( $bbd_notif_url ); ?>" class="bbd-btn bbd-btn-secondary">
				<span class="dashicons dashicons-bell" aria-hidden="true"></span>
				<?php esc_html_e( 'Notifications', 'birthday-widget-for-buddypress' ); ?>
			</a>
		</div>
	</div>
</div>
