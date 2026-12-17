<?php

use InstagramFeed\Builder\SBI_Db;

if (!defined('ABSPATH')) {
	die('-1');
}

/**
 * Class SB_Instagram_Cron_Updater
 *
 * Finds all regular feed transients saved in the database and updates
 * each cached feed in the background using WP Cron. This is set up with the
 * "sbi_cron_updater" function in the if-functions.php file. The "display_instagram"
 * function will trigger a single feed update if no transient is found
 * for the feed
 *
 * @since 2.0/5.0
 */
class SB_Instagram_Cron_Updater
{
	/**
	 * Find and loop through all feed cache transients and update the post and
	 * header caches
	 *
	 * Overwritten in the Pro version
	 *
	 * @since 2.0/5.0
	 */
	public static function do_feed_updates()
	{
		$cron_records = SBI_Db::feed_caches_query(array('cron_update' => true));

		$num = count($cron_records);
		if ($num === SBI_Db::RESULTS_PER_CRON_UPDATE) {
			wp_schedule_single_event(time() + 120, 'sbi_cron_additional_batch');
		}

		self::update_batch($cron_records);
	}

	/**
	 * @param $cron_records
	 *
	 * @since 6.0
	 */
	public static function update_batch($cron_records)
	{
		$report = array(
			'notes' => array(
				'time_ran' => date('Y-m-d H:i:s'),
				'num_found_transients' => count($cron_records),
			),
		);

		$settings = sbi_get_database_settings();

		foreach ($cron_records as $feed_cache) {
			$feed_id = $feed_cache['feed_id'];
			$report[$feed_id] = array();

			$cache = new SB_Instagram_Cache($feed_id);
			$cache->retrieve_and_set();
			$cache->update_last_updated();
			$posts_cache = $cache->get('posts');

			if ($posts_cache) {
				$feed_data = json_decode($posts_cache, true);

				$atts = isset($feed_data['atts']) ? $feed_data['atts'] : false;
				$last_retrieve = isset($feed_data['last_retrieve']) ? (int)$feed_data['last_retrieve'] : 0;
				$last_requested = isset($feed_data['last_requested']) ? (int)$feed_data['last_requested'] : false;
				$report[$feed_id]['last_retrieve'] = date('Y-m-d H:i:s', $last_retrieve);
				if ($atts !== false) { // not needed after v6?
					if (!$last_requested || $last_requested > (time() - 60 * 60 * 24 * 30)) {
						$instagram_feed_settings = new SB_Instagram_Settings($atts, $settings);

						// A feed deleted since this cache was made has no settings to update from.
						if (empty($instagram_feed_settings->get_settings())) {
							$report[$feed_id]['did_update'] = 'no - feed no longer exists';
							continue;
						}

						self::do_single_feed_cron_update($instagram_feed_settings, $feed_data, $atts);

						$report[$feed_id]['did_update'] = 'yes';
					} else {
						$report[$feed_id]['did_update'] = 'no - not recently requested';
					}
				} else {
					$report[$feed_id]['did_update'] = 'no - missing atts';
				}
			} else {
				$report[$feed_id]['did_update'] = 'no - no post cache found';
			}
		}

		update_option('sbi_cron_report', $report, false);
	}

	/**
	 * Update a single feed cache based on settings. Local image storing and
	 * resizing is done in the background here as well unless this is the initial
	 * time the feed is created and no cached data exists yet.
	 *
	 * Overwritten in the Pro version
	 *
	 * @param object $instagram_feed_settings associative array generated from
	 *  the sb_instagram_settings class
	 * @param array  $feed_data post, header, shortcode settings, and other info
	 *   associated with the feed that is saved in the cache
	 * @param array  $atts shortcode settings
	 * @param bool   $include_resize whether or not to resize images during the update since
	 *     images can also be resized with an ajax call when the feed is viewed on the frontend
	 *
	 * @return object
	 *
	 * @since 2.0/5.0
	 */
	public static function do_single_feed_cron_update($instagram_feed_settings, $feed_data, $atts, $include_resize = true)
	{
		$instagram_feed_settings->set_feed_type_and_terms();
		$instagram_feed_settings->set_transient_name();
		$transient_name = $instagram_feed_settings->get_transient_name();
		$settings = $instagram_feed_settings->get_settings();
		$feed_type_and_terms = $instagram_feed_settings->get_feed_type_and_terms();

		$instagram_feed = new SB_Instagram_Feed($transient_name);
		$instagram_feed->set_cache($instagram_feed_settings->get_cache_time_in_seconds(), $settings);

		while ($instagram_feed->need_posts($settings['num']) && $instagram_feed->can_get_more_posts()) {
			$instagram_feed->add_remote_posts($settings, $feed_type_and_terms, $instagram_feed_settings->get_connected_accounts_in_feed());
		}

		$to_cache = array(
			'atts' => $atts,
			'last_requested' => $feed_data['last_requested'],
			'last_retrieve' => time()
		);

		$instagram_feed->set_cron_cache($to_cache, $instagram_feed_settings->get_cache_time_in_seconds(), $settings['backup_cache_enabled']);

		if ($instagram_feed->need_header($settings, $feed_type_and_terms)) {
			$instagram_feed->set_remote_header_data($settings, $feed_type_and_terms, $instagram_feed_settings->get_connected_accounts_in_feed());

			$instagram_feed->cache_header_data($instagram_feed_settings->get_cache_time_in_seconds(), $settings['backup_cache_enabled']);
		}

		if ($include_resize) {
			$post_data = $instagram_feed->get_post_data();
			$post_data = array_slice($post_data, 0, $settings['num']);

			$image_sizes = array(
				'personal' => array('full' => 640, 'low' => 320, 'thumb' => 150),
				'business' => array('full' => 640, 'low' => 320, 'thumb' => 150)
			);

			$post_set = new SB_Instagram_Post_Set($post_data, $transient_name, null, $image_sizes);

			$post_set->maybe_save_update_and_resize_images_for_posts();
		}

		sbi_delete_image_cache($transient_name);

		return $instagram_feed;
	}

	/**
	 * Retrieve option name column values for all feed cache transients
	 *
	 * @return array
	 *
	 * @since 2.0/5.0
	 */
	public static function get_feed_cache_option_names()
	{
		global $wpdb;
		$feed_caches = apply_filters('sbi_feed_cache_option_names', array());

		if (!empty($feed_caches)) {
			return $feed_caches;
		}

		$results = $wpdb->get_results("
		SELECT option_name
        FROM $wpdb->options
        WHERE `option_name` LIKE ('%\_transient\_sbi\_%')
        AND `option_name` NOT LIKE ('%\_transient\_sbi\_header%');", ARRAY_A);

		if (isset($results[0])) {
			$feed_caches = $results;
		}

		return $feed_caches;
	}

	/**
	 * Converts a 12-hour clock setting to a 24-hour hour (12 am = 0, 12 pm = 12).
	 *
	 * @param string|int $hour  1 to 12.
	 * @param string     $am_pm am or pm.
	 *
	 * @return int
	 */
	public static function cron_hour_24($hour, $am_pm)
	{
		// A non-scalar stored value falls back to the default (1 am) instead of a TypeError.
		$hour = is_scalar($hour) ? $hour : '1';
		$am_pm = is_scalar($am_pm) ? $am_pm : 'am';
		return ((int)$hour % 12) + ($am_pm === 'pm' ? 12 : 0);
	}

	/**
	 * Whether the scheduled sbi_feed_update event still matches the saved schedule.
	 * A WP-cron run that started before a settings save writes back the cron array
	 * it loaded, which restores the old event (SMASH-2971).
	 *
	 * @param int|false    $next_run   timestamp of the scheduled event.
	 * @param string|false $recurrence schedule name of the scheduled event.
	 * @param string       $interval   saved sbi_cache_cron_interval.
	 * @param string       $time       saved sbi_cache_cron_time.
	 * @param string       $am_pm      saved sbi_cache_cron_am_pm.
	 * @param int          $utc_offset site offset in seconds.
	 *
	 * @return bool
	 */
	public static function schedule_matches($next_run, $recurrence, $interval, $time, $am_pm, $utc_offset)
	{
		// Runs on every admin load: a non-scalar interval falls back to the default
		// instead of a TypeError that returns 500 on every wp-admin page.
		$interval = is_scalar($interval) ? $interval : '12hours';
		$expected = array('12hours' => 'twicedaily', '24hours' => 'daily', '30mins' => 'sbi30mins');
		if ($next_run === false || $recurrence !== (isset($expected[$interval]) ? $expected[$interval] : 'hourly')) {
			return false;
		}
		if ($interval !== '12hours' && $interval !== '24hours') {
			return true;
		}
		// Same hour start_cron_job() uses; twice daily runs at that hour am and pm.
		$hour = self::cron_hour_24($time, $am_pm);
		$runs = (int)gmdate('G', $next_run + $utc_offset);
		return $interval === '12hours' ? $runs % 12 === $hour % 12 : $runs === $hour;
	}

	/**
	 * Admin load: reschedule sbi_feed_update when it no longer matches the saved
	 * settings, so a stale cron write is corrected on the next admin page.
	 */
	public static function maybe_resync_schedule()
	{
		// Admin AJAX (builder saves, previews) runs admin_init too: no cron writes there.
		if (wp_doing_ajax()) {
			return;
		}
		$settings = wp_parse_args(get_option('sb_instagram_settings', array()), sbi_defaults());
		$next_run = wp_next_scheduled('sbi_feed_update');
		// Released behaviour: admin load never creates a missing event, it only corrects one that exists.
		if ($settings['sbi_caching_type'] !== 'background' || $next_run === false) {
			return;
		}
		if (!self::schedule_matches($next_run, wp_get_schedule('sbi_feed_update'), $settings['sbi_cache_cron_interval'], $settings['sbi_cache_cron_time'], $settings['sbi_cache_cron_am_pm'], sbi_get_utc_offset())) {
			self::start_cron_job($settings['sbi_cache_cron_interval'], $settings['sbi_cache_cron_time'], $settings['sbi_cache_cron_am_pm']);
		}
	}

	/**
	 * WP-cron run: when another request rescheduled sbi_feed_update after this run
	 * loaded the cron array (a settings save), keep that schedule instead of writing
	 * the stale copy back between events (SMASH-2971).
	 *
	 * @param array $value     cron array about to be written.
	 * @param array $old_value cron array this request loaded.
	 *
	 * @return array
	 */
	public static function keep_fresh_schedule($value, $old_value)
	{
		if (!wp_doing_cron() || !is_array($value) || !is_array($old_value)) {
			return $value;
		}
		global $wpdb;
		$fresh = maybe_unserialize($wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'cron')));
		return self::merge_fresh_schedule($value, $old_value, $fresh);
	}

	/**
	 * Puts the stored sbi_feed_update events into $value when they changed since $old_value was loaded.
	 *
	 * @param array $value     cron array about to be written.
	 * @param array $old_value cron array this request loaded.
	 * @param mixed $fresh     cron array stored now.
	 *
	 * @return array
	 */
	public static function merge_fresh_schedule($value, $old_value, $fresh)
	{
		if (!is_array($fresh) || self::feed_update_events($fresh) === self::feed_update_events($old_value)) {
			return $value;
		}
		foreach ($value as $timestamp => $hooks) {
			if (is_array($hooks) && isset($hooks['sbi_feed_update'])) {
				unset($value[$timestamp]['sbi_feed_update']);
				if (empty($value[$timestamp])) {
					unset($value[$timestamp]);
				}
			}
		}
		foreach (self::feed_update_events($fresh) as $timestamp => $events) {
			$value[$timestamp]['sbi_feed_update'] = $events;
		}
		uksort($value, 'strnatcasecmp');
		return $value;
	}

	/**
	 * @param array $cron cron array.
	 *
	 * @return array timestamp => sbi_feed_update events.
	 */
	private static function feed_update_events($cron)
	{
		$found = array();
		foreach ($cron as $timestamp => $hooks) {
			if (is_array($hooks) && isset($hooks['sbi_feed_update'])) {
				$found[$timestamp] = $hooks['sbi_feed_update'];
			}
		}
		return $found;
	}

	/**
	 * Start cron jobs based on user's settings for cron cache update frequency.
	 * This is triggered when settings are saved on the "Configure" tab.
	 *
	 * @param string $sbi_cache_cron_interval arbitrary name from one of the
	 *  settings on the "Configure" tab
	 * @param string $sbi_cache_cron_time hour of the day (1 = 1:00)
	 * @param string $sbi_cache_cron_am_pm am or pm (time of day)
	 *
	 * @since 2.0/5.0
	 */
	public static function start_cron_job($sbi_cache_cron_interval, $sbi_cache_cron_time, $sbi_cache_cron_am_pm)
	{
		// Same fallback as schedule_matches(), so both agree on the schedule.
		$sbi_cache_cron_interval = is_scalar($sbi_cache_cron_interval) ? $sbi_cache_cron_interval : '12hours';
		wp_clear_scheduled_hook('sbi_feed_update');

		if ($sbi_cache_cron_interval === '12hours' || $sbi_cache_cron_interval === '24hours') {
			$relative_time_now = time() + sbi_get_utc_offset();
			$base_day = strtotime(date('Y-m-d', $relative_time_now));
			$add_time = self::cron_hour_24($sbi_cache_cron_time, $sbi_cache_cron_am_pm);
			$utc_start_time = $base_day + (($add_time * 60 * 60) - sbi_get_utc_offset());

			if ($utc_start_time < time()) {
				if ($sbi_cache_cron_interval === '12hours') {
					$utc_start_time += 60 * 60 * 12;
				} else {
					$utc_start_time += 60 * 60 * 24;
				}
			}

			if ($sbi_cache_cron_interval === '12hours') {
				wp_schedule_event($utc_start_time, 'twicedaily', 'sbi_feed_update');
			} else {
				wp_schedule_event($utc_start_time, 'daily', 'sbi_feed_update');
			}
		} else {
			if ($sbi_cache_cron_interval === '30mins') {
				wp_schedule_event(time(), 'sbi30mins', 'sbi_feed_update');
			} else {
				wp_schedule_event(time(), 'hourly', 'sbi_feed_update');
			}
		}
	}
}
