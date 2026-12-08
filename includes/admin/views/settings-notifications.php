<?php
/**
 * Settings tab: BuddyPress Notifications.
 *
 * @package BP_Birthdays
 * @since   2.5.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parent view provides $settings.
 *
 * @var array $settings bp_birthdays_settings (defaults applied).
 */

$bbd_option       = BP_Birthdays_Admin_Panel::OPTION_NAME;
$bbd_notif_active = function_exists( 'bp_is_active' ) && bp_is_active( 'notifications' );
$bbd_notif_on     = ! empty( $settings['notification_enabled'] );
$bbd_friends_only = ! empty( $settings['notification_friends_only'] );

// Sentinel for this tab's bool keys. A disabled switch posts nothing and a
// key missing then must keep the stored choice, so: Notify Friends Only is
// never listed (its row is disabled while notifications are off; its hidden
// "0" companion still clears it when unticked), and Enable Notifications is
// listed only while the component is active.
$bbd_rendered_keys = $bbd_notif_active ? array( 'notification_enabled' ) : array();
foreach ( $bbd_rendered_keys as $bbd_rendered_key ) :
	?>
	<input type="hidden" name="<?php echo esc_attr( $bbd_option ); ?>[bp_birthdays_tab_rendered_keys][]" value="<?php echo esc_attr( $bbd_rendered_key ); ?>">
<?php endforeach; ?>

<?php if ( ! $bbd_notif_active ) : ?>
	<div class="bbd-notice bbd-notice--warn">
		<span class="dashicons dashicons-warning" aria-hidden="true"></span>
		<span><?php esc_html_e( 'The BuddyPress Notifications component is not active. Enable it in BuddyPress → Settings → Components to use this feature.', 'birthday-widget-for-buddypress' ); ?></span>
	</div>
<?php endif; ?>

<?php if ( $bbd_friends_only && ! ( function_exists( 'bp_is_active' ) && bp_is_active( 'friends' ) ) ) : ?>
	<div class="bbd-notice bbd-notice--warn">
		<span class="dashicons dashicons-warning" aria-hidden="true"></span>
		<span><?php esc_html_e( 'Notify Friends Only is on, but the BuddyPress Friends component is not active, so no birthday notifications are sent. Enable Friend Connections in BuddyPress → Settings → Components, or turn Notify Friends Only off to notify all members.', 'birthday-widget-for-buddypress' ); ?></span>
	</div>
<?php endif; ?>

<div class="bbd-card">
	<div class="bbd-card__head">
		<p class="bbd-card__title"><?php esc_html_e( 'Birthday Notifications', 'birthday-widget-for-buddypress' ); ?></p>
		<p class="bbd-card__desc"><?php esc_html_e( 'Send members a BuddyPress notification so they know about a birthday and can send their wishes.', 'birthday-widget-for-buddypress' ); ?></p>
	</div>
	<table class="form-table">
		<tr>
			<th scope="row"><?php esc_html_e( 'Enable Notifications', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<label>
					<input type="hidden" name="<?php echo esc_attr( $bbd_option ); ?>[notification_enabled]" value="0"<?php disabled( ! $bbd_notif_active ); ?>>
					<input type="checkbox"
							name="<?php echo esc_attr( $bbd_option ); ?>[notification_enabled]"
							value="1"
							<?php checked( $bbd_notif_on ); ?>
							<?php disabled( ! $bbd_notif_active ); ?>>
					<?php esc_html_e( 'Send BuddyPress notifications about member birthdays', 'birthday-widget-for-buddypress' ); ?>
				</label>
			</td>
		</tr>
		<tr class="notification-dependent">
			<th scope="row"><?php esc_html_e( 'Who to Notify', 'birthday-widget-for-buddypress' ); ?></th>
			<td>
				<label>
					<input type="hidden" name="<?php echo esc_attr( $bbd_option ); ?>[notification_friends_only]" value="0">
					<input type="checkbox"
							name="<?php echo esc_attr( $bbd_option ); ?>[notification_friends_only]"
							value="1"
							<?php checked( $bbd_friends_only ); ?>>
					<?php esc_html_e( 'Only notify friends of the birthday member', 'birthday-widget-for-buddypress' ); ?>
				</label>
				<p class="description">
					<?php esc_html_e( 'If unchecked, all members are notified.', 'birthday-widget-for-buddypress' ); ?>
				</p>
			</td>
		</tr>
		<tr class="notification-dependent">
			<th scope="row">
				<label for="notification_text"><?php esc_html_e( 'Notification Text', 'birthday-widget-for-buddypress' ); ?></label>
			</th>
			<td>
				<input type="text"
						name="<?php echo esc_attr( $bbd_option ); ?>[notification_text]"
						id="notification_text"
						value="<?php echo esc_attr( isset( $settings['notification_text'] ) ? $settings['notification_text'] : '' ); ?>"
						class="large-text">
				<p class="description">
					<?php esc_html_e( 'Available placeholder: {name}', 'birthday-widget-for-buddypress' ); ?>
				</p>
			</td>
		</tr>
	</table>
</div>
