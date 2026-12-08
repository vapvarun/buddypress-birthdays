<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Legacy widget file name.
/**
 * BuddyPress Birthdays widgets - PRODUCTION VERSION
 *
 * @package  BP_Birthdays/assets/inc
 */

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Direct access forbidden.' );
}

/**
 * BuddyPress Birthdays widget class
 */
class Widget_Buddypress_Birthdays extends WP_Widget {

	/**
	 * Most candidate batches one render reads while it looks for enough visible birthdays.
	 */
	const MAX_BATCHES = 10;

	/**
	 * Friend or following ids of the viewer, read once per render (null until read).
	 *
	 * @var int[]|null
	 */
	private $connection_ids = null;

	/**
	 * Batch-primed map of raw birthday values, keyed "field_id:user_id".
	 *
	 * Populated by prime_birthday_values() so the per-member render loop can
	 * avoid an N+1 of two DB queries (meta + value) per user. A value of false
	 * means "primed, but this user has no value" (distinct from "not primed").
	 *
	 * @var array<string,mixed>
	 */
	private $primed_values = array();

	/**
	 * Batch-primed field date formats, keyed by field_id.
	 *
	 * @var array<int,string>
	 */
	private $primed_date_formats = array();

	/**
	 * BuddyBoss visibility levels primed by prime_visibility_levels(), keyed "field_id:user_id".
	 *
	 * @var array<string,string>
	 */
	private $primed_visibility = array();

	/**
	 * Set up optional widget args.
	 */
	public function __construct() {
		$widget_ops = array(
			'classname'   => 'widget_bp_birthdays widget buddypress',
			'description' => __( 'BuddyPress Birthdays widget to display the birthdays of the member in an elegant way.', 'birthday-widget-for-buddypress' ),
		);

		/* Set up the widget. */
		parent::__construct(
			'buddypress_birthdays', // The id_base WordPress derived from the class name; keeps saved widgets.
			/* translators: %s: BuddyPress, the product name. */
			sprintf( __( '(%s) Birthdays', 'birthday-widget-for-buddypress' ), 'BuddyPress' ),
			$widget_ops
		);
	}

	/**
	 * Display the widget fields.
	 *
	 * @param array $args Arguments.
	 * @param array $instance Instance.
	 */
	public function widget( $args, $instance ) {
		// the_widget(), a block or a hand-written instance may leave keys out: the form's defaults fill them.
		$instance = wp_parse_args(
			(array) $instance,
			array(
				'title'                 => '',
				'display_age'           => 'yes',
				'birthday_send_message' => 'yes',
				'birthday_date_format'  => 'F d',
				'birthdays_range_limit' => 'no_limit',
				'show_birthdays_of'     => 'all',
				'display_name_type'     => 'user_name',
				'birthdays_per_page'    => 10,
				'emoji'                 => 'balloon',
			)
		);

		// A widget saved without a field reads the General tab's Default
		// Birthday Field, the same field the shortcode and the cron use.
		if ( empty( $instance['birthday_field_name'] ) && class_exists( 'BP_Birthdays_Helpers' ) ) {
			$instance['birthday_field_name'] = BP_Birthdays_Helpers::get_birthday_field_id();
		}

		// A count that is not a positive number (abc, -2, 0, unset) shows the default 5, not an empty list.
		if ( ! isset( $instance['birthdays_to_display'] ) || (int) $instance['birthdays_to_display'] < 1 ) {
			$instance['birthdays_to_display'] = 5;
		}

		if ( ! function_exists( 'bp_is_active' ) || ! function_exists( 'xprofile_get_field' ) ) {
			return;
		}

		bb_enqueue_core_assets();

		// For friends/followers filters, user must be logged in.
		// These filters require a logged-in user to determine whose friends/followers to show.
		// "All Members" filter is available to everyone including logged-out users.
		if ( isset( $instance['show_birthdays_of'] ) &&
			in_array( $instance['show_birthdays_of'], array( 'friends', 'followers' ), true ) &&
			! is_user_logged_in() ) {
			return;
		}

		// Use object cache instead of transients for better performance on large sites.
		// Object cache is lighter weight and works better with persistent object cache backends.
		$cache_group = BB_CACHE_GROUP;
		$cache_key   = md5( wp_json_encode( $instance ) );

		// The list is filtered by field visibility and self-exclusion for the
		// current viewer, so every mode is cached per viewer (0 = visitors). It
		// also depends on the day, so the site's date and the group's
		// last-changed token (moved by bb_clear_birthday_caches()) are in the key.
		$cache_key .= '_user_' . get_current_user_id() . '_' . BP_Birthdays_Helpers::today()->format( 'Ymd' ) . '_' . wp_cache_get_last_changed( $cache_group );

		$birthdays = wp_cache_get( $cache_key, $cache_group );

		if ( false === $birthdays ) {
			// No birthday field configured yet: render the empty state, not nothing.
			$birthdays = empty( $instance['birthday_field_name'] ) ? array() : $this->bbirthdays_get_array( $instance );

			// Honour the admin-configured cache duration (in minutes)
			// instead of a hardcoded 30 minutes. Previously the "Cache
			// Duration" setting was a ghost control — it saved but the
			// TTL was fixed at 30 * MINUTE_IN_SECONDS, so changing it had
			// no effect (WRAPPER-AUDIT finding #1, MED).
			//
			// Read the saved value straight from the option: the
			// BP_Birthdays_Admin class is only loaded in is_admin()
			// context (buddypress-birthdays.php), so a class_exists()
			// gate here made the setting silently fall back to 30 on
			// every frontend render. Clamp to a sane range (1..1440
			// minutes, matching the admin field's min/max) and fall back
			// to 30 if the value is unavailable.
			$cache_minutes = 30;
			$bp_settings   = get_option( 'bp_birthdays_settings', array() );
			if ( isset( $bp_settings['cache_duration'] ) && (int) $bp_settings['cache_duration'] > 0 ) {
				$cache_minutes = (int) $bp_settings['cache_duration'];
			}
			$cache_minutes = max( 1, min( 1440, $cache_minutes ) );
			$cache_ttl     = $cache_minutes * MINUTE_IN_SECONDS;

			wp_cache_set( $cache_key, $birthdays, $cache_group, $cache_ttl );
		}

		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		/** This filter is documented in wp-includes/widgets/class-wp-widget-pages.php */
		$title = apply_filters( 'widget_title', isset( $instance['title'] ) ? $instance['title'] : '', $instance, $this->id_base );
		if ( '' !== trim( (string) $title ) ) {
			echo $args['before_title'] . esc_html( $title ) . $args['after_title']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		if ( empty( $birthdays ) ) {
			echo '<p class="bp-birthday-empty">' . esc_html__( 'No upcoming birthdays.', 'birthday-widget-for-buddypress' ) . '</p>';
			echo $args['after_widget']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		$birthdays_to_display = (int) $instance['birthdays_to_display'];
		$items_per_page = isset( $instance['birthdays_per_page'] ) ? (int) $instance['birthdays_per_page'] : 10;
		if ( $items_per_page < 1 ) {
			$items_per_page = 10;
		}

		$total_birthdays = count( $birthdays );
		$max_to_show = min( $total_birthdays, $birthdays_to_display );
		$total_pages = ( $max_to_show > 0 ) ? ceil( $max_to_show / $items_per_page ) : 0;

		// Each list pages on its own query arg, so two lists on one page
		// (shortcodes, widgets, or both) never move together.
		$page_arg     = 'bbirthday_page_' . substr( $cache_key, 0, 8 );
		$current_page = isset( $_GET[ $page_arg ] ) ? absint( $_GET[ $page_arg ] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page number.
		if ( $current_page < 1 ) {
			$current_page = 1;
		}
		if ( $current_page > $total_pages && $total_pages > 0 ) {
			$current_page = $total_pages;
		}
		$offset = ( $current_page - 1 ) * $items_per_page;

		// role="list": Safari and VoiceOver drop list semantics once list-style is none.
		echo '<ul class="bp-birthday-users-list" role="list">';

		$birthdays_array = array_values( $birthdays );
		$user_ids_array = array_keys( $birthdays );

		// Prime this page's users, their meta and their display names (BuddyBoss also warms the
		// profile name and visibility caches), so the avatar alt text and links below run no
		// queries per row.
		$page_ids = array_slice( $user_ids_array, $offset, $items_per_page );
		update_meta_cache( 'user', $page_ids );
		if ( function_exists( 'bp_core_get_user_displaynames' ) ) {
			bp_core_get_user_displaynames( $page_ids );
		} else {
			cache_users( $page_ids );
		}
		$c = 0;
		$displayed = 0;

		foreach ( $birthdays_array as $index => $birthday ) {
			if ( $index < $offset ) {
				continue;
			}
			if ( $displayed >= $items_per_page || $offset + $displayed >= $max_to_show ) {
				break;
			}

			$user_id = $user_ids_array[ $index ];

			$age               = $birthday['years_old'];
			$display_name_type = empty( $instance['display_name_type'] ) ? '' : $instance['display_name_type'];

			// Check if today is the birthday - compare only month and day, not year.
			$birth_date         = $birthday['datetime'];
			$today              = BP_Birthdays_Helpers::today();

			// Compare month-day only for "is today" check.
			$birth_month_day = $birth_date->format( 'm-d' );
			$is_today        = in_array( $birth_month_day, BP_Birthdays_Helpers::birthday_month_days( $today ), true );
			$item_class      = $is_today ? 'bp-birthday-item today-birthday' : 'bp-birthday-item';

			// We don't display negative ages.
			if ( $age > 0 ) {
				echo '<li class="' . esc_attr( $item_class ) . '">';

				$user_url = BP_Birthdays_Helpers::get_user_url( $user_id );

				// Get display name based on setting.
				$display_name = '';
				if ( 'user_name' === $display_name_type ) {
					if ( function_exists( 'buddypress' ) && version_compare( buddypress()->version, '12.0', '>=' ) ) {
						$display_name = bp_members_get_user_slug( $user_id );
					} else {
						$display_name = bp_core_get_username( $user_id );
					}
				} elseif ( 'nick_name' === $display_name_type ) {
					$display_name = get_user_meta( $user_id, 'nickname', true );
				} elseif ( 'first_name' === $display_name_type ) {
					$display_name = get_user_meta( $user_id, 'first_name', true );
				} else {
					$display_name = $this->get_name_to_display( $user_id );
				}

				// A member with no first name or nickname set still needs a
				// visible label and an accessible name on the profile link.
				if ( '' === trim( (string) $display_name ) ) {
					$display_name = bp_core_get_user_displayname( $user_id );
				}

				// Avatar: the name link below carries the text, so this link is
				// skipped by keyboard and screen readers instead of being read twice.
				echo '<div class="bp-birthday-avatar">';
				echo '<a href="' . esc_url( $user_url ) . '" tabindex="-1" aria-hidden="true">';
				echo get_avatar( $user_id, 50, '', '' );
				echo '</a>';
				echo '</div>';

				// Content.
				echo '<div class="bp-birthday-content">';

				// User name.
				echo '<div class="bp-birthday-name">';
				echo '<a href="' . esc_url( $user_url ) . '">';
				echo esc_html( $display_name );
				echo '</a>';
				echo '</div>';

				// Birthday details in one compact line.
				echo '<div class="bp-birthday-details">';

				// Age.
				if ( isset( $instance['display_age'] ) && 'yes' === $instance['display_age'] ) {
					/* translators: %d: The age the person is turning */
					echo '<span class="bp-birthday-age">' . sprintf( esc_html__( 'Turning %d', 'birthday-widget-for-buddypress' ), esc_html( $age ) ) . '</span>';
				}

				// Date.
				echo '<span class="bp-birthday-date">';
				if ( $is_today ) {
					echo '<strong>' . esc_html__( 'Today!', 'birthday-widget-for-buddypress' ) . '</strong>';
				} else {
					$date_format = $instance['birthday_date_format'];
					$date_format = ( ! empty( $date_format ) ) ? $date_format : 'M j';

					// Show the next celebration day; fall back to the stored date.
					$next_birthday_date = isset( $birthday['next_birthday_date'] ) ? $birthday['next_birthday_date'] : '';
					$formatted_date     = BP_Birthdays_Helpers::date_label( $next_birthday_date ? $next_birthday_date : $birthday['datetime'], $date_format );
					echo esc_html( $formatted_date );
				}
				echo '</span>';

				// Emoji (if enabled).
				$emoji = isset( $instance['emoji'] ) ? $instance['emoji'] : '';
				if ( $emoji && 'none' !== $emoji ) {
					echo '<span class="bp-birthday-emoji">';
					switch ( $emoji ) {
						case 'cake':
							echo '🎂';
							break;
						case 'party':
							echo '🎉';
							break;
						case 'balloon':
						default:
							echo '🎈';
					}
					echo '</span>';
				}

				// Zodiac sign (if enabled in global settings).
				$bp_settings    = get_option( 'bp_birthdays_settings', array() );
				$zodiac_enabled = ! empty( $bp_settings['zodiac_enabled'] );
				if ( $zodiac_enabled && class_exists( 'BP_Birthdays_Helpers' ) && isset( $birthday['datetime'] ) ) {
					$birth_date  = $birthday['datetime']->format( 'Y-m-d' );
					$zodiac_html = BP_Birthdays_Helpers::get_zodiac_html( $birth_date, false );
					if ( $zodiac_html ) {
						echo wp_kses_post( $zodiac_html );
					}
				}

				echo '</div>'; // .bp-birthday-details
				echo '</div>'; // .bp-birthday-content

				// Send wishes button.
				if ( 'yes' === $instance['birthday_send_message'] && bp_is_active( 'messages' ) && is_user_logged_in() ) {
					echo '<div class="bp-birthday-action">';
					$message_url = $this->bbirthday_get_send_private_message_to_user_url( $user_id );
					echo '<a class="bp-send-wishes" href="' . esc_url( $message_url ) . '" data-user-id="' . esc_attr( $user_id ) . '" title="' . esc_attr__( 'Send birthday wishes', 'birthday-widget-for-buddypress' ) . '" aria-label="' . esc_attr__( 'Send birthday wishes', 'birthday-widget-for-buddypress' ) . '">';
					echo '<span class="dashicons dashicons-email" aria-hidden="true"></span>';
					echo '</a>';
					echo '</div>';
				}

				echo '</li>'; // .bp-birthday-item
				++$c;
				++$displayed;
			}
		}
		echo '</ul>'; // .bp-birthday-users-list

		if ( $total_pages > 1 ) {
			$current_url = home_url( add_query_arg( null, null ) );
			$current_url = remove_query_arg( $page_arg, $current_url );

			echo '<nav class="bp-birthday-pagination" aria-label="' . esc_attr__( 'Birthdays pages', 'birthday-widget-for-buddypress' ) . '">';

			if ( $current_page > 1 ) {
				$prev_page = $current_page - 1;
				echo '<a href="' . esc_url( add_query_arg( $page_arg, $prev_page, $current_url ) ) . '" class="bp-birthday-page-btn" aria-label="' . esc_attr__( 'Previous page', 'birthday-widget-for-buddypress' ) . '">‹</a>';
			}

			$max_nav = 5;
			$start = max( 1, $current_page - floor( $max_nav / 2 ) );
			$end = min( $total_pages, $start + $max_nav - 1 );
			if ( $end - $start < $max_nav - 1 ) {
				$start = max( 1, $end - $max_nav + 1 );
			}

			for ( $i = $start; $i <= $end; $i++ ) {
				if ( (int) $i === (int) $current_page ) {
					echo '<span class="bp-birthday-page-current" aria-current="page">' . esc_html( number_format_i18n( $i ) ) . '</span>';
				} else {
					echo '<a href="' . esc_url( add_query_arg( $page_arg, $i, $current_url ) ) . '" class="bp-birthday-page-num">' . esc_html( number_format_i18n( $i ) ) . '</a>';
				}
			}

			if ( $current_page < $total_pages ) {
				$next_page = $current_page + 1;
				echo '<a href="' . esc_url( add_query_arg( $page_arg, $next_page, $current_url ) ) . '" class="bp-birthday-page-btn" aria-label="' . esc_attr__( 'Next page', 'birthday-widget-for-buddypress' ) . '">›</a>';
			}

			echo '</nav>';
		}

		echo wp_kses_post( $args['after_widget'] );
	}

	/**
	 * Get a link to send PM to the given User.
	 *
	 * @param int $user_id user id.
	 *
	 * @return string
	 */
	public function bbirthday_get_send_private_message_to_user_url( $user_id ) {
		$recipient = function_exists( 'bp_members_get_user_slug' ) ? bp_members_get_user_slug( $user_id ) : bp_core_get_username( $user_id );

		return wp_nonce_url( trailingslashit( BP_Birthdays_Helpers::get_user_url( bp_loggedin_user_id() ) ) . bp_get_messages_slug() . '/compose/?r=' . $recipient );
	}

	/**
	 * Fetches BuddyPress birthdays based on the specified criteria.
	 *
	 * @param array $data Configuration for fetching birthdays.
	 *
	 * @return array An array of users with their birthday details, sorted by the next birthday.
	 */
	public function bbirthdays_get_array( $data ) {
		$needed = isset( $data['birthdays_to_display'] ) ? max( 1, (int) $data['birthdays_to_display'] ) : 5;
		$found  = array();
		$offset = 0;

		$this->connection_ids = null;

		// Candidates come soonest-first in batches that double (the display count x4, up to the
		// candidate cap), so a list of private or opted-out members at the front cannot hide the
		// visible ones behind them. Stops when the list is full, the members run out, or after
		// MAX_BATCHES batches.
		for ( $batch = 0; $batch < self::MAX_BATCHES; $batch++ ) {
			$size   = $this->get_candidate_limit( $data, $batch );
			$result = $this->fetch_birthday_batch( $data, $offset, $size );
			$found  = $found + $result['birthdays'];
			$offset += $size;

			if ( count( $found ) >= $needed || $result['candidates'] < $size ) {
				break;
			}
		}

		return $this->sort_birthdays( $found );
	}

	/**
	 * One batch of birthdays: the next $size candidates by upcoming date, filtered for
	 * visibility, opt-out and activation.
	 *
	 * @param array $data   Widget instance settings.
	 * @param int   $offset Candidates already read in earlier batches.
	 * @param int   $size   Candidates to read.
	 * @return array{candidates:int,birthdays:array} Candidates read, and birthdays keyed by user id.
	 */
	private function fetch_birthday_batch( $data, $offset, $size ) {
		$members = array();

		// Step 1: Initialize members based on the specified criteria. Friends and followings are
		// read once per render, whatever the batch.
		if ( null !== $this->connection_ids ) {
			$members = $this->connection_ids;
		} elseif ( isset( $data['show_birthdays_of'] ) && 'friends' === $data['show_birthdays_of'] && bp_is_active( 'friends' ) ) {
			$members = friends_get_friend_user_ids( get_current_user_id() );
		} elseif ( isset( $data['show_birthdays_of'] ) && 'followers' === $data['show_birthdays_of'] ) {
			if ( function_exists( 'bp_follow_get_following' ) ) {
				$members = bp_follow_get_following(
					array(
						'user_id' => bp_loggedin_user_id(),
					)
				);
			} elseif ( function_exists( 'bp_get_following_ids' ) ) {
				$members = bp_get_following_ids(
					array(
						'user_id' => bp_loggedin_user_id(),
					)
				);
				// Handle different return types from various BP-Follow versions.
				if ( is_array( $members ) ) {
					$members = array_filter( array_map( 'absint', $members ) );
				} elseif ( is_string( $members ) && ! empty( $members ) ) {
					$members = array_filter( array_map( 'absint', explode( ',', $members ) ) );
				} else {
					$members = array();
				}
			}
		} elseif ( isset( $data['show_birthdays_of'] ) && 'all' === $data['show_birthdays_of'] ) {
			$field_id = isset( $data['birthday_field_name'] ) ? absint( $data['birthday_field_name'] ) : 0;

			if ( $field_id ) {
				global $wpdb;

				// Define date range.
				$birthdays_limit = isset( $data['birthdays_range_limit'] ) ? $data['birthdays_range_limit'] : '';

				/*
				 * BB-3 scale fix: bound the candidate pool in SQL.
				 *
				 * Previously the "all members" path selected EVERY user_id with
				 * the field set (no LIMIT) and then looped all of them doing
				 * per-user xProfile + visibility lookups (O(members) N+1), only
				 * trimming to the configured display count AFTER the full fetch
				 * and sort. On 2000+ member sites that is unusable.
				 *
				 * The widget never shows more than `birthdays_to_display`
				 * members, and the final order is "soonest upcoming birthday
				 * first". So we only need the N members whose next birthday is
				 * closest to today. We compute that ordering directly in SQL
				 * (same STR_TO_DATE/DATE_FORMAT semantics already used for the
				 * weekly/monthly window) and LIMIT to a bounded pool. The pool
				 * is `birthdays_to_display * candidate_multiplier` so that rows
				 * later dropped by visibility / activation / self-exclusion
				 * still leave enough to fill the display. Result + order are
				 * preserved for realistic sizes; the cap is filterable.
				 */
				$candidate_limit = $size;

				// Use standard DateTime with WordPress timezone for the window.
				$wp_timezone = BP_Birthdays_Helpers::display_timezone();
				$today       = new DateTime( 'now', $wp_timezone );
				$start_md    = $today->format( 'm-d' );

				/*
				 * BuddyPress always STORES a datebox value as 'Y-m-d H:i:s';
				 * the field's date_format meta is only how it is DISPLAYED.
				 * Parsing the stored value with the display format (d/m/Y and
				 * the like) made STR_TO_DATE() return NULL for every row and
				 * emptied the Next 7 / Next 30 Days windows, so the mask is
				 * fixed. '%Y-%m-%d' reads the date part and ignores the time.
				 */
				$mysql_date_format = '%Y-%m-%d';

				/*
				 * Build the query with real wpdb placeholders. The format
				 * strings and month-day boundaries are bound as %s values (so
				 * their '%' characters are data, not placeholders) and the
				 * literal DATE_FORMAT mask is written as '%%m-%%d' so
				 * wpdb::prepare() reads it as an escaped literal. Previously
				 * the raw '%m-%d' masks were interpolated into the prepared
				 * string, so prepare() miscounted placeholders and raised
				 * "incorrect number of placeholders (4) for 2 arguments",
				 * rejecting the query entirely.
				 */
				$month_day_sql = "DATE_FORMAT(STR_TO_DATE(value, %s), '%%m-%%d')";

				// Order by distance from today's month-day so the LIMIT keeps the
				// members whose birthdays are soonest -- the same members the PHP
				// sort would surface and display. user_id breaks same-day ties so
				// the LIMIT keeps the same members on every load.
				$order_by_sql  = "CASE WHEN {$month_day_sql} >= %s THEN 0 ELSE 1 END ASC, {$month_day_sql} ASC, user_id ASC";
				$order_by_args = array( $mysql_date_format, $start_md, $mysql_date_format );

				if ( 'monthly' === $birthdays_limit || 'weekly' === $birthdays_limit ) {
					$end_date = clone $today;

					if ( 'monthly' === $birthdays_limit ) {
						$end_date->modify( '+30 days' );
					} elseif ( 'weekly' === $birthdays_limit ) {
						$end_date->modify( '+7 days' );
					}

					$end_md = $end_date->format( 'm-d' );

					if ( $end_md >= $start_md ) {
						$date_where      = "{$month_day_sql} BETWEEN %s AND %s";
						$date_where_args = array( $mysql_date_format, $start_md, $end_md );
					} else {
						$date_where      = "({$month_day_sql} BETWEEN %s AND '12-31' OR {$month_day_sql} BETWEEN '01-01' AND %s)";
						$date_where_args = array( $mysql_date_format, $start_md, $mysql_date_format, $end_md );
					}

					// field_id is indexed; the DATE_FORMAT predicate only runs on
					// this field's rows. ORDER BY + LIMIT bound the result set.
					$query      = "SELECT user_id FROM {$wpdb->prefix}bp_xprofile_data WHERE field_id = %d AND value != '' AND {$date_where} ORDER BY {$order_by_sql} LIMIT %d OFFSET %d";
					$query_args = array_merge( array( $field_id ), $date_where_args, $order_by_args, array( $candidate_limit, $offset ) );
				} else {
					// No range limit: instead of fetching every member, order by
					// upcoming-birthday proximity and pull only the bounded pool.
					$query      = "SELECT user_id FROM {$wpdb->prefix}bp_xprofile_data WHERE field_id = %d AND value != '' ORDER BY {$order_by_sql} LIMIT %d OFFSET %d";
					$query_args = array_merge( array( $field_id ), $order_by_args, array( $candidate_limit, $offset ) );
				}

				$users_with_birthday = $wpdb->get_col(
					$wpdb->prepare( $query, $query_args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is assembled from static SQL fragments; every dynamic value (format strings, month-day bounds, ids, limit) is bound via %s/%d placeholders in $query_args.
				);

				$members = array_filter( array_map( 'absint', $users_with_birthday ) );
			} else {
				$members = array();
			}
		}

		/*
		 * BB-3 scale fix (friends/followers path): friends_get_friend_user_ids()
		 * and bp_follow_get_following() return EVERY friend/follower id, so a
		 * member with thousands of connections would re-trigger the same
		 * O(members) prime + iterate pattern the "all members" path was just
		 * bounded against. Trim the id list to the same filterable candidate
		 * pool, ordered by upcoming-birthday proximity in SQL, so both paths
		 * share one bound.
		 */
		if ( isset( $data['show_birthdays_of'] ) && in_array( $data['show_birthdays_of'], array( 'friends', 'followers' ), true ) ) {
			if ( null === $this->connection_ids ) {
				$this->connection_ids = array_values( array_filter( array_map( 'absint', (array) $members ) ) );
			}
			$members = $this->bound_members_by_upcoming_birthday(
				$this->connection_ids,
				isset( $data['birthday_field_name'] ) ? absint( $data['birthday_field_name'] ) : 0,
				$data,
				$size,
				$offset
			);
		}

		$members_birthdays = array();
		$field_id          = isset( $data['birthday_field_name'] ) ? $data['birthday_field_name'] : '';

		if ( empty( $field_id ) ) {
			return array( 'candidates' => 0, 'birthdays' => $members_birthdays );
		}

		$candidates      = count( $members );
		$wp_timezone     = BP_Birthdays_Helpers::display_timezone();
		$today           = BP_Birthdays_Helpers::today();
		$current_user_id = get_current_user_id();

		// Define date range.
		$birthdays_limit = isset( $data['birthdays_range_limit'] ) ? $data['birthdays_range_limit'] : '';

		// Use standard DateTime with WordPress timezone.
		$today_start = new DateTime( 'now', $wp_timezone );
		$today_start->setTime( 0, 0, 0 );

		$end_date_end = new DateTime( 'now', $wp_timezone );

		if ( 'monthly' === $birthdays_limit ) {
			$end_date_end->modify( '+30 days' );
		} elseif ( 'weekly' === $birthdays_limit ) {
			$end_date_end->modify( '+7 days' );
		} else {
			$end_date_end->modify( '+365 days' );
		}

		$end_date_end->setTime( 23, 59, 59 );

		// BB-3 scale fix: batch-prime the per-user birthday values + the field
		// date format in a single query so the foreach below does NOT run two
		// SQL queries (meta + value) per member. get_user_birthday_data()
		// reads this primed map first and only falls back to per-user queries
		// for any id not covered here. The pool is already bounded by the SQL
		// LIMIT above, so this prime is itself bounded.
		$this->prime_birthday_values( absint( $field_id ), array_map( 'absint', (array) $members ) );

		// One query each instead of one per member for the reads below: user meta (opt-out and
		// BuddyPress visibility levels), the viewer's friendships, and BuddyBoss visibility rows.
		// Bounded by the same candidate pool as the prime above.
		cache_users( array_map( 'absint', (array) $members ) );
		if ( $current_user_id && bp_is_active( 'friends' ) && method_exists( 'BP_Friends_Friendship', 'update_bp_friends_cache' ) ) {
			BP_Friends_Friendship::update_bp_friends_cache( $current_user_id, $members );
		}
		$this->prime_visibility_levels( absint( $field_id ), array_map( 'absint', (array) $members ) );

		foreach ( $members as $user_id ) {
			// Skip current user.
			if ( (int) $user_id === (int) $current_user_id ) {
				continue;
			}

			$birthday_data     = $this->get_user_birthday_data( $field_id, $user_id );
			$birthday_string   = $birthday_data['raw_data'];
			$field_date_format = $birthday_data['date_format'];

			if ( empty( $birthday_string ) ) {
				continue;
			}

			// Check visibility. "Only Me" stays hidden from the widget even for
			// its owner, as before.
			$prime_key  = absint( $field_id ) . ':' . absint( $user_id );
			$visibility = isset( $this->primed_visibility[ $prime_key ] ) ? $this->primed_visibility[ $prime_key ] : xprofile_get_field_visibility_level( $field_id, $user_id );
			if ( 'onlyme' === $visibility ) {
				continue;
			}

			// visibility_allows() hides unknown levels from everyone, the owner included.
			if ( BP_Birthdays_Helpers::visibility_allows( $visibility, $user_id, get_current_user_id() ) ) {

				// Clean and validate birthday string using field's configured format.
				$birthday_string = $this->clean_birthday_string( $birthday_string, $field_date_format );
				if ( ! $birthday_string ) {
					continue;
				}

				// Get next birthday.
				$next_birthday_str = $this->bbirthday_get_upcoming_birthday( $birthday_string );
				if ( ! $next_birthday_str ) {
					continue;
				}

				$next_birthday = DateTime::createFromFormat( 'Y-m-d', $next_birthday_str, $wp_timezone );
				if ( ! $next_birthday ) {
					continue;
				}

				// Set to start of day for proper comparison.
				$next_birthday->setTime( 0, 0, 0 );

				// Check if within range.
				if ( $next_birthday >= $today_start && $next_birthday <= $end_date_end ) {

					// Calculate age.
					$birth_date = DateTime::createFromFormat( 'Y-m-d', $birthday_string, $wp_timezone );
					if ( ! $birth_date ) {
						continue;
					}

					$celebration_year = (int) $next_birthday->format( 'Y' );
					$birth_year       = (int) $birth_date->format( 'Y' );
					$years_old        = $celebration_year - $birth_year;

					// Skip members who opted out (GDPR) and pending, spammed or role-less accounts.
					if ( BP_Birthdays_Helpers::is_user_opted_out( $user_id ) || ! BP_Birthdays_Helpers::is_active_member( $user_id ) ) {
						continue;
					}

					// We don't display negative ages.
					if ( $years_old > 0 ) {
						$celebration_string = $next_birthday->format( 'Ymd' );

						$members_birthdays[ $user_id ] = array(
							'datetime'           => $birth_date,
							'next_celebration_comparable_string' => $celebration_string,
							'next_birthday_date' => $next_birthday_str,
							'years_old'          => $years_old,
						);
					}
				}
			}
		}

		return array( 'candidates' => $candidates, 'birthdays' => $members_birthdays );
	}

	/**
	 * Order birthdays: today first, then by the next celebration day.
	 *
	 * @param array $members_birthdays Birthdays keyed by user id.
	 * @return array
	 */
	private function sort_birthdays( array $members_birthdays ) {
		// Sort by next celebration date - today first, then chronological by next birthday.
		// Members are put in user id order first; uasort() is stable, so same-day
		// birthdays keep that order and every page load lists them identically.
		ksort( $members_birthdays );
		uasort(
			$members_birthdays,
			function ( $a, $b ) {
				$today_month_days = BP_Birthdays_Helpers::birthday_month_days( BP_Birthdays_Helpers::today() );

				// Check if either is today's birthday (month-day comparison only).
				$a_is_today = in_array( $a['datetime']->format( 'm-d' ), $today_month_days, true );
				$b_is_today = in_array( $b['datetime']->format( 'm-d' ), $today_month_days, true );

				// Today's birthdays always come first.
				if ( $a_is_today && ! $b_is_today ) {
					return -1;
				}
				if ( $b_is_today && ! $a_is_today ) {
					return 1;
				}

				// If both are today, sort by name or age (optional secondary sort).
				if ( $a_is_today && $b_is_today ) {
					return 0; // Same day: keep the user id order set by ksort().
				}

				// For non-today birthdays, sort by next occurrence date.
				// Convert to timestamps for proper chronological comparison.
				$wp_timezone = BP_Birthdays_Helpers::display_timezone();

				$date_a = DateTime::createFromFormat( 'Ymd', $a['next_celebration_comparable_string'], $wp_timezone );
				$date_b = DateTime::createFromFormat( 'Ymd', $b['next_celebration_comparable_string'], $wp_timezone );

				if ( $date_a && $date_b ) {
					$timestamp_a = $date_a->getTimestamp();
					$timestamp_b = $date_b->getTimestamp();

					// Sort by timestamp (closest birthday first).
					return $timestamp_a <=> $timestamp_b;
				}

				// Fallback to string comparison if DateTime creation fails.
				return strcmp( $a['next_celebration_comparable_string'], $b['next_celebration_comparable_string'] );
			}
		);

		return $members_birthdays;
	}

	/**
	 * Batch-prime birthday values + date format for a bounded set of users.
	 *
	 * Runs ONE query for the field's date_format meta and ONE query for the
	 * raw values of all the given user ids, populating $this->primed_values
	 * and $this->primed_date_formats. This replaces the per-user N+1 (two
	 * queries each) that get_user_birthday_data() would otherwise incur inside
	 * the render loop. Safe to call repeatedly; only un-primed ids are fetched.
	 *
	 * @param int   $field_id The xProfile field id.
	 * @param int[] $user_ids Bounded list of candidate user ids.
	 * @return void
	 */
	private function prime_birthday_values( $field_id, array $user_ids ) {
		$field_id = absint( $field_id );

		if ( ! $field_id ) {
			return;
		}

		global $wpdb;

		// Prime the field date format once per field.
		$this->get_field_date_format( $field_id );

		// Only fetch ids not already primed.
		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		$to_fetch = array();

		foreach ( $user_ids as $uid ) {
			if ( ! array_key_exists( $field_id . ':' . $uid, $this->primed_values ) ) {
				$to_fetch[] = $uid;
			}
		}

		if ( empty( $to_fetch ) ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $to_fetch ), '%d' ) );
		$params       = array_merge( array( $field_id ), $to_fetch );

		// Build the IN() clause from a generated list of %d tokens (one per id),
		// then bind every value via prepare(). The only interpolation is the
		// placeholder list itself, which contains no user input.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated list of %d tokens, not user input.
		$sql = "SELECT user_id, value FROM {$wpdb->prefix}bp_xprofile_data WHERE field_id = %d AND user_id IN ($placeholders)";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Bounded batch prime; all values parameterised via $params.
		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $params ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql uses %d placeholders bound by $params.
			ARRAY_A
		);

		// Seed every requested id as false (no value) so a missing row is
		// recorded as "primed, empty" rather than re-queried per user.
		foreach ( $to_fetch as $uid ) {
			$this->primed_values[ $field_id . ':' . $uid ] = false;
		}

		if ( $rows ) {
			foreach ( $rows as $row ) {
				$uid = absint( $row['user_id'] );
				$val = $row['value'];
				$this->primed_values[ $field_id . ':' . $uid ] = ( '' === $val || null === $val ) ? false : $val;
			}
		}
	}

	/**
	 * BuddyBoss only: resolve one field's visibility level for a batch of members in one query.
	 *
	 * BuddyBoss's xprofile_get_field_visibility_level() runs an uncached query per member. This
	 * resolves the same answer in the same order (bp-xprofile/bp-xprofile-functions.php): the
	 * visibility table row, else the bp_xprofile_visibility_levels user meta, else the field's
	 * default. Anything it cannot answer the same way (BuddyPress, an older BuddyBoss without the
	 * table helpers, a missing table, a failed query, custom visibility disabled) is not primed,
	 * so the loop asks the platform per member as before.
	 *
	 * @param int   $field_id The xProfile field id.
	 * @param int[] $user_ids Bounded list of candidate user ids.
	 * @return void
	 */
	private function prime_visibility_levels( $field_id, array $user_ids ) {
		$user_ids = array_values( array_unique( array_filter( $user_ids ) ) );

		if ( ! $field_id || ! $user_ids || ! method_exists( 'BB_XProfile_Visibility', 'visibility_table_exists' ) || true !== BB_XProfile_Visibility::visibility_table_exists() ) {
			return;
		}

		$field = xprofile_get_field( $field_id );
		if ( ! isset( $field->allow_custom_visibility ) || 'disabled' === $field->allow_custom_visibility ) {
			return;
		}

		global $wpdb;

		$table        = BB_XProfile_Visibility::get_visibility_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded batch read of BuddyBoss's own table; $placeholders is a generated list of %d tokens.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, value FROM {$table} WHERE field_id = %d AND user_id IN ($placeholders)", array_merge( array( $field_id ), $user_ids ) ), ARRAY_A );

		// A failed read is not "no rows": leave every member to the platform rather than guess.
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return;
		}

		$levels = array();
		foreach ( $rows as $row ) {
			$uid = absint( $row['user_id'] );
			if ( ! isset( $levels[ $uid ] ) ) {
				$levels[ $uid ] = stripslashes( (string) $row['value'] );
			}
		}

		foreach ( $user_ids as $uid ) {
			if ( isset( $levels[ $uid ] ) ) {
				$level = $levels[ $uid ];
			} else {
				$meta  = bp_get_user_meta( $uid, 'bp_xprofile_visibility_levels', true );
				$level = isset( $meta[ $field_id ] ) ? $meta[ $field_id ] : '';
			}

			$this->primed_visibility[ $field_id . ':' . $uid ] = empty( $level ) ? $field->default_visibility : $level;
		}
	}

	/**
	 * Get the field's configured date format (a PHP date format string).
	 *
	 * Cached in $this->primed_date_formats so the meta row is read at most
	 * once per field per render, whichever code path asks first.
	 *
	 * @param int $field_id The xProfile field id.
	 * @return string PHP date format (defaults to 'Y-m-d').
	 */
	private function get_field_date_format( $field_id ) {
		$field_id = absint( $field_id );

		if ( ! $field_id ) {
			return 'Y-m-d';
		}

		if ( ! isset( $this->primed_date_formats[ $field_id ] ) ) {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time field metadata read, cached for the whole render.
			$field_date_format = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->prefix}bp_xprofile_meta WHERE object_id = %d AND object_type = 'field' AND meta_key = 'date_format'",
					$field_id
				)
			);

			$this->primed_date_formats[ $field_id ] = ! empty( $field_date_format ) ? $field_date_format : 'Y-m-d';
		}

		return $this->primed_date_formats[ $field_id ];
	}

	/**
	 * Compute the bounded candidate-pool size for a widget render.
	 *
	 * The widget never displays more than `birthdays_to_display` members, so
	 * every fetch path only needs a bounded pool of the members whose next
	 * birthday is soonest. Pool = display_count * multiplier (headroom for
	 * rows later dropped by visibility/activation/self-exclusion), hard-capped.
	 *
	 * @param array $data  Widget instance settings.
	 * @param int   $batch Zero-based batch number; each batch doubles the previous one.
	 * @return int Candidate pool size (>= 1).
	 */
	private function get_candidate_limit( $data, $batch = 0 ) {
		$display_count = isset( $data['birthdays_to_display'] ) ? absint( $data['birthdays_to_display'] ) : 5;
		if ( $display_count < 1 ) {
			$display_count = 5;
		}

		/**
		 * Filter the multiplier applied to the display count to size the
		 * SQL candidate pool for the widget fetch paths.
		 *
		 * The candidate pool = display_count * multiplier. A higher value
		 * tolerates more rows being dropped by visibility/activation
		 * filtering before the display is short; a lower value is faster.
		 *
		 * @param int   $multiplier Default 4.
		 * @param array $data       Widget instance settings.
		 */
		$candidate_multiplier = (int) apply_filters( 'bb_birthdays_widget_candidate_multiplier', 4, $data );
		if ( $candidate_multiplier < 1 ) {
			$candidate_multiplier = 1;
		}

		/**
		 * Filter the absolute cap on the widget candidate pool size (the SQL
		 * LIMIT). This is the hard upper bound on how many rows the widget
		 * will pull + iterate per render, protecting very large communities
		 * regardless of the configured display count.
		 *
		 * @param int   $cap  Default 200.
		 * @param array $data Widget instance settings.
		 */
		$candidate_cap = (int) apply_filters( 'bb_birthdays_widget_candidate_cap', 200, $data );
		if ( $candidate_cap < 1 ) {
			$candidate_cap = 1;
		}

		// Each further batch reads twice as many candidates as the one before, up to the cap.
		return min( $candidate_cap, max( $display_count, $display_count * $candidate_multiplier ) * ( 2 ** max( 0, (int) $batch ) ) );
	}

	/**
	 * Bound a member-id list to the candidate pool, ordered by upcoming birthday.
	 *
	 * Used by the friends/followers paths: their BP APIs return every
	 * connection id, so this trims the list in SQL (same STR_TO_DATE /
	 * DATE_FORMAT proximity ordering as the "all members" path) to the
	 * filterable candidate pool before the per-member PHP loop runs.
	 *
	 * @param int[] $members  Candidate user ids (already absint-filtered).
	 * @param int   $field_id The birthday xProfile field id.
	 * @param array $data     Widget instance settings.
	 * @return int[] Bounded list of user ids.
	 */
	private function bound_members_by_upcoming_birthday( array $members, $field_id, $data, $size, $offset ) {
		$field_id        = absint( $field_id );
		$candidate_limit = $size;

		if ( ! $field_id || ( 0 === $offset && count( $members ) <= $candidate_limit ) ) {
			return $members;
		}

		if ( count( $members ) <= $offset ) {
			return array();
		}

		global $wpdb;

		// Stored datebox values are always 'Y-m-d H:i:s' (see bbirthdays_get_array()).
		$mysql_date_format = '%Y-%m-%d';

		$start_md = ( new DateTime( 'now', BP_Birthdays_Helpers::display_timezone() ) )->format( 'm-d' );

		// Same prepare-safe fragments as the "all members" path: the format
		// string and month-day boundary are bound as %s values and the literal
		// DATE_FORMAT mask is escaped as '%%m-%%d'.
		$month_day_sql = "DATE_FORMAT(STR_TO_DATE(value, %s), '%%m-%%d')";
		$order_by_sql  = "CASE WHEN {$month_day_sql} >= %s THEN 0 ELSE 1 END ASC, {$month_day_sql} ASC, user_id ASC";

		$in_placeholders = implode( ',', array_fill( 0, count( $members ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in_placeholders is a generated list of %d tokens; every dynamic value is bound via $query_args.
		$query      = "SELECT user_id FROM {$wpdb->prefix}bp_xprofile_data WHERE field_id = %d AND value != '' AND user_id IN ($in_placeholders) ORDER BY {$order_by_sql} LIMIT %d OFFSET %d";
		$query_args = array_merge( array( $field_id ), $members, array( $mysql_date_format, $start_md, $mysql_date_format, $candidate_limit, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded per-render trim; results feed the widget's own object cache.
		$bounded = $wpdb->get_col(
			$wpdb->prepare( $query, $query_args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Static SQL fragments; all values bound via %s/%d placeholders in $query_args.
		);

		return array_values( array_filter( array_map( 'absint', (array) $bounded ) ) );
	}

	/**
	 * Get user birthday data with multiple fallback methods
	 *
	 * @param string $field_id The field ID.
	 * @param int    $user_id The user ID.
	 * @return array Array with 'raw_data' and 'date_format' or empty array.
	 */
	private function get_user_birthday_data( $field_id, $user_id ) {
		$birthday_string = '';
		$date_format     = 'Y-m-d'; // Default format.

		$field_id_int = absint( $field_id );
		$user_id_int  = absint( $user_id );
		$prime_key    = $field_id_int . ':' . $user_id_int;

		// BB-3 scale fix: serve from the batch-primed map when available so we
		// skip the per-user meta + value queries. prime_birthday_values()
		// populates both maps for the bounded candidate pool in one query each.
		if ( isset( $this->primed_date_formats[ $field_id_int ] ) ) {
			$date_format = $this->primed_date_formats[ $field_id_int ];
		}

		if ( array_key_exists( $prime_key, $this->primed_values ) ) {
			$primed = $this->primed_values[ $prime_key ];

			return array(
				'raw_data'    => ( false === $primed ) ? '' : maybe_unserialize( $primed ),
				'date_format' => $date_format,
			);
		}

		// Not primed (or primed map missed this id) -- fall back to per-user
		// lookups. This keeps the method correct outside the bounded loop.
		global $wpdb;

		if ( ! isset( $this->primed_date_formats[ $field_id_int ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time query for field metadata.
			$field_date_format = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->prefix}bp_xprofile_meta WHERE object_id = %d AND object_type = 'field' AND meta_key = 'date_format'",
					$field_id
				)
			);

			if ( ! empty( $field_date_format ) ) {
				$date_format = $field_date_format;
			}
		}

		// Method 1: Standard BP XProfile method.
		if ( class_exists( 'BP_XProfile_ProfileData' ) ) {
			$birthday_string = maybe_unserialize( BP_XProfile_ProfileData::get_value_byid( $field_id, $user_id ) );
		}

		// Method 2: Direct database query if method 1 fails.
		if ( empty( $birthday_string ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback when BP function unavailable.
			$birthday_string = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT value FROM {$wpdb->prefix}bp_xprofile_data WHERE field_id = %d AND user_id = %d",
					$field_id,
					$user_id
				)
			);
			if ( $birthday_string ) {
				$birthday_string = maybe_unserialize( $birthday_string );
			}
		}

		return array(
			'raw_data'    => $birthday_string,
			'date_format' => $date_format,
		);
	}

	/**
	 * Clean birthday string from various formats using field's configured format
	 *
	 * @param mixed  $birthday_string The birthday string to clean.
	 * @param string $field_date_format The configured date format for this field.
	 * @return string|false The cleaned birthday string or false on error.
	 */
	private function clean_birthday_string( $birthday_string, $field_date_format = 'Y-m-d' ) {
		if ( empty( $birthday_string ) ) {
			return false;
		}

		// Handle serialized data.
		if ( is_string( $birthday_string ) && ( 0 === strpos( $birthday_string, 'a:' ) || 0 === strpos( $birthday_string, 's:' ) ) ) {
			$birthday_string = maybe_unserialize( $birthday_string );
		}

		// Handle array format.
		if ( is_array( $birthday_string ) ) {
			if ( isset( $birthday_string['date'] ) ) {
				$birthday_string = $birthday_string['date'];
			} elseif ( isset( $birthday_string[0] ) ) {
				$birthday_string = $birthday_string[0];
			} else {
				return false;
			}
		}

		// Handle object format.
		if ( is_object( $birthday_string ) ) {
			if ( isset( $birthday_string->date ) ) {
				$birthday_string = $birthday_string->date;
			} elseif ( method_exists( $birthday_string, '__toString' ) ) {
				$birthday_string = (string) $birthday_string;
			} else {
				return false;
			}
		}

		// Clean string.
		$birthday_string = trim( $birthday_string );

		// Try the field's configured format first.
		$formats_to_try = array( $field_date_format );

		// Add datetime variations of the configured format.
		if ( 'Y-m-d' === $field_date_format ) {
			$formats_to_try[] = 'Y-m-d H:i:s';
		} elseif ( 'd/m/Y' === $field_date_format ) {
			$formats_to_try[] = 'd/m/Y H:i:s';
		} elseif ( 'm/d/Y' === $field_date_format ) {
			$formats_to_try[] = 'm/d/Y H:i:s';
		}

		// Add common fallback formats.
		$fallback_formats = array(
			'Y-m-d',
			'Y-m-d H:i:s',
			'd/m/Y',
			'm/d/Y',
			'd-m-Y',
			'm-d-Y',
			'Y/m/d',
			'd.m.Y',
			'm.d.Y',
			'Y.m.d',
		);

		// Merge without duplicates.
		$formats_to_try = array_unique( array_merge( $formats_to_try, $fallback_formats ) );

		// Special handling for BuddyPress datetime format (Y-m-d H:i:s).
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})(\s+\d{2}:\d{2}:\d{2})?$/', $birthday_string, $matches ) ) {
			$date_part = $matches[1];
			// Validate it's a proper date.
			$test_date = DateTime::createFromFormat( 'Y-m-d', $date_part );
			if ( $test_date && $test_date->format( 'Y-m-d' ) === $date_part ) {
				$year         = (int) $test_date->format( 'Y' );
				$current_year = (int) BP_Birthdays_Helpers::today()->format( 'Y' );
				if ( $year >= 1900 && $year <= $current_year ) {
					return $date_part;
				}
			}
		}

		foreach ( $formats_to_try as $format ) {
			$date = DateTime::createFromFormat( $format, $birthday_string );
			if ( $date && $date->format( $format ) === $birthday_string ) {
				// Validate the date is reasonable.
				$year         = (int) $date->format( 'Y' );
				$current_year = (int) BP_Birthdays_Helpers::today()->format( 'Y' );
				if ( $year >= 1900 && $year <= $current_year ) {
					return $date->format( 'Y-m-d' );
				}
			}
		}

		// Try strtotime as last resort.
		$timestamp = strtotime( $birthday_string );
		if ( false !== $timestamp ) {
			$year         = (int) gmdate( 'Y', $timestamp );
			$current_year = (int) BP_Birthdays_Helpers::today()->format( 'Y' );
			if ( $year >= 1900 && $year <= $current_year ) {
				return gmdate( 'Y-m-d', $timestamp );
			}
		}

		return false;
	}

	/**
	 * Get the next birthday date for a given birthdate
	 *
	 * @param string $birthdate Format: Y-m-d.
	 * @return string|false Next birthday in Y-m-d format or false on error.
	 */
	public function bbirthday_get_upcoming_birthday( $birthdate ) {
		try {
			$wp_timezone = BP_Birthdays_Helpers::display_timezone();

			// Parse birthdate consistently with timezone.
			$birth_date = DateTime::createFromFormat( 'Y-m-d', $birthdate, $wp_timezone );
			if ( ! $birth_date ) {
				return false;
			}

			// Get current date in site timezone.
			$today        = new DateTime( 'now', $wp_timezone );
			$current_year = (int) $today->format( 'Y' );

			// Create this year's birthday.
			$birth_month = $birth_date->format( 'm' );
			$birth_day   = $birth_date->format( 'd' );

			// Handle leap year edge case (Feb 29).
			if ( '02' === $birth_month && '29' === $birth_day ) {
				// If it's a leap year birthday but current year is not leap year.
				if ( ! $this->is_leap_year( $current_year ) ) {
					// Use Feb 28 instead.
					$birth_day = '28';
				}
			}

			$this_year_birthday = DateTime::createFromFormat(
				'Y-m-d H:i:s',
				$current_year . '-' . $birth_month . '-' . $birth_day . ' 00:00:00',
				$wp_timezone
			);

			// If birthday has passed this year, use next year.
			// Compare date strings only (not DateTime objects with time) to fix today's birthday bug.
			$today_date              = $today->format( 'Y-m-d' );
			$this_year_birthday_date = $this_year_birthday->format( 'Y-m-d' );
			if ( $this_year_birthday_date < $today_date ) {
				$next_year = $current_year + 1;

				// Handle leap year for next year too.
				$next_birth_day = $birth_date->format( 'd' );
				if ( '02-29' === $birth_date->format( 'm-d' ) && ! $this->is_leap_year( $next_year ) ) {
					$next_birth_day = '28';
				}

				$this_year_birthday = DateTime::createFromFormat(
					'Y-m-d H:i:s',
					$next_year . '-' . $birth_month . '-' . $next_birth_day . ' 00:00:00',
					$wp_timezone
				);
			}

			return $this_year_birthday->format( 'Y-m-d' );

		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Check if given year is leap year
	 *
	 * @param int $year Year to check.
	 * @return bool
	 */
	private function is_leap_year( $year ) {
		return ( ( 0 === $year % 4 ) && ( 0 !== $year % 100 ) ) || ( 0 === $year % 400 );
	}


	/**
	 * Display the user name.
	 *
	 * @param string|int|null $user Get a user info.
	 * @return string The display name.
	 */
	public function get_name_to_display( $user = null ) {

		if ( is_object( $user ) ) {
			$user_info = $user;
		} elseif ( is_numeric( $user ) ) {
			$user_info = get_userdata( $user );
		} else {
			$user_info = wp_get_current_user();
		}

		if ( ! isset( $user_info->user_login ) ) {
			return __( 'N/A', 'birthday-widget-for-buddypress' );
		}

		if ( ( ! empty( $user_info->user_firstname ) || ! empty( $user_info->user_lastname ) ) ) {
			$display = $user_info->user_firstname . ' ' . $user_info->user_lastname;
		} else {
			$display = $user_info->user_login;
		}

		return esc_html( apply_filters( 'bbirthdays_get_name_to_display', $display, $user_info ) );
	}

	/**
	 * Update the user birthday data.
	 *
	 * @param  array $new_instance New instance.
	 * @param  array $old_instance Old instance.
	 * @return array Updated instance.
	 */
	public function update( $new_instance, $old_instance ) {
		$instance = array();

		$instance['title']                 = ( ! empty( $new_instance['title'] ) ) ? wp_strip_all_tags( $new_instance['title'] ) : '';
		$instance['birthday_date_format']  = ( ! empty( $new_instance['birthday_date_format'] ) ) ? sanitize_text_field( $new_instance['birthday_date_format'] ) : '';
		$instance['display_age']           = ( ! empty( $new_instance['display_age'] ) ) ? sanitize_key( $new_instance['display_age'] ) : '';
		$instance['birthdays_range_limit'] = ( ! empty( $new_instance['birthdays_range_limit'] ) ) ? sanitize_key( $new_instance['birthdays_range_limit'] ) : '';
		$instance['show_birthdays_of']     = ( ! empty( $new_instance['show_birthdays_of'] ) ) ? sanitize_key( $new_instance['show_birthdays_of'] ) : '';
		$instance['birthdays_to_display']  = ( ! empty( $new_instance['birthdays_to_display'] ) ) ? absint( $new_instance['birthdays_to_display'] ) : 5;
		$instance['birthdays_per_page']   = ( ! empty( $new_instance['birthdays_per_page'] ) ) ? absint( $new_instance['birthdays_per_page'] ) : 10;
		$instance['birthday_field_name']   = ( ! empty( $new_instance['birthday_field_name'] ) ) ? absint( $new_instance['birthday_field_name'] ) : '';
		$instance['emoji']                 = ( ! empty( $new_instance['emoji'] ) ) ? sanitize_key( $new_instance['emoji'] ) : '';
		$instance['birthday_send_message'] = ( ! empty( $new_instance['birthday_send_message'] ) ) ? sanitize_key( $new_instance['birthday_send_message'] ) : '';
		$instance['display_name_type']     = ( ! empty( $new_instance['display_name_type'] ) ) ? sanitize_key( $new_instance['display_name_type'] ) : '';

		// Clear all birthday caches when settings change.
		// This ensures user-specific caches are also cleared.
		if ( function_exists( 'bb_clear_birthday_caches' ) ) {
			bb_clear_birthday_caches();
		}

		return $instance;
	}

	/**
	 * Widget settings form.
	 *
	 * @param array $instance Saved values from database.
	 */
	public function form( $instance ) {

		$instance = wp_parse_args(
			(array) $instance,
			array(
				'title'                 => __( 'Upcoming Birthdays', 'birthday-widget-for-buddypress' ),
				'display_age'           => 'yes',
				'birthday_send_message' => 'yes',
				'birthday_date_format'  => 'F d',
				'birthdays_range_limit' => 'no_limit',
				'show_birthdays_of'     => 'all',
				'display_name_type'     => 'user_name',
				'birthdays_to_display'  => 5,
				'birthdays_per_page'   => 10,
				'emoji'                 => 'balloon',
				'birthday_field_name'   => BP_Birthdays_Helpers::get_birthday_field_id(),
			)
		);

		$profile_groups = bp_xprofile_get_groups(
			array(
				'fetch_fields'     => true,
				'fetch_field_data' => true,
			)
		);

		$fields = array();
		foreach ( $profile_groups as $single_group_details ) {
			if ( empty( $single_group_details->fields ) ) {
				continue;
			}
			foreach ( $single_group_details->fields as $group_single_field ) {
				if ( 'datebox' === $group_single_field->type || 'birthdate' === $group_single_field->type ) {
					$fields[ $group_single_field->id ] = $group_single_field->name;
				}
			}
		}

		// Buddyboss follow functionality support.
		$bb_follow_buttons = false;
		if ( function_exists( 'bp_admin_setting_callback_enable_activity_follow' ) ) {
			$bb_follow_buttons = bp_is_activity_follow_active();
		}

		// Show notice if no date fields are available.
		if ( empty( $fields ) ) :
			$xprofile_url = admin_url( 'admin.php?page=bp-profile-setup' );
			?>
			<div class="notice notice-warning inline">
				<p>
					<strong><?php esc_html_e( 'Setup Required:', 'birthday-widget-for-buddypress' ); ?></strong>
				</p>
				<p>
					<?php esc_html_e( 'No birthday date field found. Please create a date field in BuddyPress profile fields first:', 'birthday-widget-for-buddypress' ); ?>
				</p>
				<ol>
					<li>
						<?php
						/* translators: %s: Link to BuddyPress profile fields admin page. */
						printf( esc_html__( 'Go to %s', 'birthday-widget-for-buddypress' ), '<a href="' . esc_url( $xprofile_url ) . '" target="_blank">' . esc_html__( 'Users → Profile Fields', 'birthday-widget-for-buddypress' ) . '</a>' );
						?>
					</li>
					<li><?php esc_html_e( 'Add a new field with type "Date Selector" or "Birthdate"', 'birthday-widget-for-buddypress' ); ?></li>
					<li><?php esc_html_e( 'Save and return here to configure the widget', 'birthday-widget-for-buddypress' ); ?></li>
				</ol>
			</div>
			<?php
		endif;

		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'birthday-widget-for-buddypress' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['title'] ); ?>"/>
		</p>

		<p>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'display_age' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'display_age' ) ); ?>" type="checkbox" value="<?php echo esc_attr( 'yes' ); ?>" <?php checked( 'yes', $instance['display_age'] ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'display_age' ) ); ?>"><?php esc_html_e( 'Show the age of the person', 'birthday-widget-for-buddypress' ); ?></label>
		</p>
		<p>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthday_send_message' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthday_send_message' ) ); ?>" type="checkbox" value="<?php echo esc_attr( 'yes' ); ?>" <?php checked( 'yes', $instance['birthday_send_message'] ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthday_send_message' ) ); ?>"><?php esc_html_e( 'Enable option to wish them', 'birthday-widget-for-buddypress' ); ?></label>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthday_date_format' ) ); ?>"><?php esc_html_e( 'Date Format', 'birthday-widget-for-buddypress' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthday_date_format' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthday_date_format' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['birthday_date_format'] ); ?>"/>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthdays_range_limit' ) ); ?>"><?php esc_html_e( 'Birthday range limit', 'birthday-widget-for-buddypress' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthdays_range_limit' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthdays_range_limit' ) ); ?>">
				<option value="no_limit" <?php selected( 'no_limit', $instance['birthdays_range_limit'] ); ?>><?php esc_html_e( 'No Limit', 'birthday-widget-for-buddypress' ); ?></option>
				<option value="weekly" <?php selected( 'weekly', $instance['birthdays_range_limit'] ); ?>><?php esc_html_e( 'Next 7 Days', 'birthday-widget-for-buddypress' ); ?></option>
				<option value="monthly" <?php selected( 'monthly', $instance['birthdays_range_limit'] ); ?>><?php esc_html_e( 'Next 30 Days', 'birthday-widget-for-buddypress' ); ?></option>
			</select>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'show_birthdays_of' ) ); ?>"><?php esc_html_e( 'Show Birthdays of', 'birthday-widget-for-buddypress' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'show_birthdays_of' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'show_birthdays_of' ) ); ?>">
				<?php if ( bp_is_active( 'follow' ) ) : ?>
					<option value="followers" <?php selected( 'followers', $instance['show_birthdays_of'] ); ?>><?php esc_html_e( 'Followings', 'birthday-widget-for-buddypress' ); ?></option>
				<?php elseif ( $bb_follow_buttons && function_exists( 'bp_add_follow_button' ) ) : ?>
					<option value="followers" <?php selected( 'followers', $instance['show_birthdays_of'] ); ?>><?php esc_html_e( 'Followings', 'birthday-widget-for-buddypress' ); ?></option>
				<?php endif; ?>
				<?php if ( bp_is_active( 'friends' ) ) : ?>
					<option value="friends" <?php selected( 'friends', $instance['show_birthdays_of'] ); ?>><?php esc_html_e( 'Friends', 'birthday-widget-for-buddypress' ); ?></option>
				<?php endif; ?>
					<option value="all" <?php selected( 'all', $instance['show_birthdays_of'] ); ?>><?php esc_html_e( 'All Members', 'birthday-widget-for-buddypress' ); ?></option>
			</select>
		</p>
		<p>
		<label for="<?php echo esc_attr( $this->get_field_id( 'display_name_type' ) ); ?>"><?php esc_html_e( 'Display Name Type', 'birthday-widget-for-buddypress' ); ?></label>
			<select class='widefat' id="<?php echo esc_attr( $this->get_field_id( 'display_name_type' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'display_name_type' ) ); ?>">
				<option value="user_name" <?php selected( $instance['display_name_type'], 'user_name' ); ?>><?php esc_html_e( 'User name', 'birthday-widget-for-buddypress' ); ?></option>
				<option value="nick_name" <?php selected( $instance['display_name_type'], 'nick_name' ); ?>><?php esc_html_e( 'Nick name', 'birthday-widget-for-buddypress' ); ?></option>
				<option value="first_name" <?php selected( $instance['display_name_type'], 'first_name' ); ?>><?php esc_html_e( 'First Name', 'birthday-widget-for-buddypress' ); ?></option>
			</select>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthday_field_name' ) ); ?>"><?php esc_html_e( 'Birthday Field', 'birthday-widget-for-buddypress' ); ?></label>
			<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthday_field_name' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthday_field_name' ) ); ?>">
				<?php if ( empty( $fields ) ) : ?>
					<option value=""><?php esc_html_e( '— No date fields available —', 'birthday-widget-for-buddypress' ); ?></option>
				<?php else : ?>
					<?php foreach ( $fields as $key => $field ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $instance['birthday_field_name'], $key ); ?>><?php echo esc_html( $field ); ?></option>
					<?php endforeach; ?>
				<?php endif; ?>
			</select>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthdays_to_display' ) ); ?>"><?php esc_html_e( 'Number of birthdays to show', 'birthday-widget-for-buddypress' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthdays_to_display' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthdays_to_display' ) ); ?>" type="text" value="<?php echo esc_attr( $instance['birthdays_to_display'] ); ?>"/>
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'birthdays_per_page' ) ); ?>"><?php esc_html_e( 'Birthdays per page (for pagination)', 'birthday-widget-for-buddypress' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'birthdays_per_page' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'birthdays_per_page' ) ); ?>" type="number" min="1" value="<?php echo esc_attr( isset( $instance['birthdays_per_page'] ) ? $instance['birthdays_per_page'] : 10 ); ?>"/>
		</p>
		<label><?php esc_html_e( 'Select Emoji', 'birthday-widget-for-buddypress' ); ?></label>
		<p class="bbirthday_emojis">
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_none" name="<?php echo esc_attr( $this->get_field_name( 'emoji' ) ); ?>" type="radio" value="none" <?php checked( $instance['emoji'], 'none' ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_none"><?php esc_html_e( 'None', 'birthday-widget-for-buddypress' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_cake" name="<?php echo esc_attr( $this->get_field_name( 'emoji' ) ); ?>" type="radio" value="cake" <?php checked( $instance['emoji'], 'cake' ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_cake">&#x1F382;</label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_balloon" name="<?php echo esc_attr( $this->get_field_name( 'emoji' ) ); ?>" type="radio" value="balloon" <?php checked( $instance['emoji'], 'balloon' ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_balloon">&#x1F388;</label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_party" name="<?php echo esc_attr( $this->get_field_name( 'emoji' ) ); ?>" type="radio" value="party" <?php checked( $instance['emoji'], 'party' ); ?>/>
			<label for="<?php echo esc_attr( $this->get_field_id( 'emoji' ) ); ?>_party">&#127881;</label>
		</p>
		<?php
	}
}

/**
 * Register BuddyPress Birthdays widget.
 */
function buddypress_birthdays_register_widget() { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- Widget registration requires function outside class.
	if ( ! bb_birthdays_xprofile_active() ) {
		return;
	}

	register_widget( 'Widget_Buddypress_Birthdays' );
}
add_action( 'widgets_init', 'buddypress_birthdays_register_widget' );