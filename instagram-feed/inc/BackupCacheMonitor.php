<?php

namespace InstagramFeed;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Tracks how long feeds have been served from the backup cache and escalates
 * an admin notice when the cached content goes stale (SMASH-1808).
 *
 * The backup cache keeps a broken feed looking normal to visitors
 * indefinitely; support data attributes roughly 8.5% of connection-failure
 * tickets to feeds that were dead for weeks before anyone noticed — almost
 * always reported by someone other than the site owner. This class closes
 * that detection gap.
 *
 * State is recorded only at the moment a feed is actually served from
 * backup, so healthy sites never accumulate entries and never see a notice.
 * A successful fresh fetch clears the feed's entry immediately.
 *
 * @since SMASH-1808
 */
class BackupCacheMonitor
{
	public const OPTION_NAME = 'sbi_backup_cache_status';

	/**
	 * The sbi_feed_caches row whose last_updated is the age of the content
	 * visitors are seeing: it is rewritten only when a fetch succeeds.
	 */
	public const BACKUP_CACHE_KEY = 'posts_backup';

	/**
	 * Notice ids. The escalated id rotates weekly so a dismissal cannot
	 * outlive a still-worsening problem (dismissals are stored per notice id).
	 */
	public const NOTICE_ID = 'backup_cache_stale';
	public const NOTICE_ID_URGENT_PREFIX = 'backup_cache_stale_urgent_';

	/**
	 * Seconds between recorded serves per feed — one write per hour is
	 * plenty for a signal measured in days.
	 */
	public const SERVE_RECORD_THROTTLE = 3600;

	/**
	 * Entries not served from backup for this long are pruned; the feed was
	 * deleted, no longer displayed, or recovered without a recorded fresh
	 * fetch. An idle feed stops alerting 14 days after it was last shown.
	 */
	public const ENTRY_RETENTION = 14 * DAY_IN_SECONDS;

	/**
	 * A feed counts as displayed when it was served from backup within this
	 * long. A feed idle for longer is capped at the first notice tier and
	 * reported as not shown on any page (SMASH-3000, option C).
	 */
	public const DISPLAY_WINDOW = 7 * DAY_IN_SECONDS;

	/**
	 * Feeds named in the notice and email before "and N more".
	 */
	public const MAX_LISTED_FEEDS = 3;

	/**
	 * Record that a feed was just served from the backup cache.
	 *
	 * Called from the backup-serve path, so it must stay cheap: one option
	 * read, and at most one indexed cache-row query + option write per
	 * feed per hour.
	 *
	 * @param string $feed_id Feed id as stored in the caches table.
	 * @param int    $post_id Page the feed is being rendered on, 0 when unknown
	 *                        (an AJAX load-more request has no current post).
	 */
	public static function record_backup_serve($feed_id, $post_id = 0)
	{
		$feed_id = (string)$feed_id;
		$post_id = max(0, (int)$post_id);
		if ('' === $feed_id || false !== strpos($feed_id, '_CUSTOMIZER') || 0 === strpos($feed_id, '*')) {
			return;
		}

		$status = self::get_status();
		$now = time();

		$known = isset($status['feeds'][ $feed_id ]) && is_array($status['feeds'][ $feed_id ]);
		$entry = $known ? $status['feeds'][ $feed_id ] : array();

		if (!empty($entry['last_serve']) && ($now - (int)$entry['last_serve']) < self::SERVE_RECORD_THROTTLE) {
			return;
		}

		$content_ts = self::content_last_updated($feed_id);

		$status['feeds'][ $feed_id ] = array(
			'first_serve' => isset($entry['first_serve']) ? (int)$entry['first_serve'] : $now,
			'last_serve' => $now,
			// Fall back to the first recorded serve when the row date is
			// unavailable — a lower bound on the real content age.
			'content_last_updated' => $content_ts > 0 ? $content_ts : (int)($entry['first_serve'] ?? $now),
			// Keep the last known page when this serve has none (SMASH-3000).
			'post_id' => $post_id > 0 ? $post_id : (int)($entry['post_id'] ?? 0),
		);

		update_option(self::OPTION_NAME, $status, false);
	}

	/**
	 * Record that a feed committed fresh content — it is healthy again.
	 *
	 * @param string $feed_id Feed id as stored in the caches table.
	 */
	public static function record_fresh_content($feed_id)
	{
		$feed_id = (string)$feed_id;
		$status = self::get_status();

		if (!isset($status['feeds'][ $feed_id ])) {
			return;
		}

		unset($status['feeds'][ $feed_id ]);
		update_option(self::OPTION_NAME, $status, false);
	}

	/**
	 * Forget every tracked feed but keep the option and its last rendered
	 * notice state. The urgent notice id rotates weekly, so deleting the
	 * option could orphan a registered notice; with no feeds the next
	 * evaluate() reports tier 0 and the notice is removed (SMASH-3000).
	 */
	public static function reset_feeds()
	{
		$status = self::get_status();
		if (empty($status['feeds'])) {
			return;
		}

		$status['feeds'] = array();
		update_option(self::OPTION_NAME, $status, false);
	}

	/**
	 * Days of staleness before the first notice. Filterable (AC 2).
	 *
	 * @return int
	 */
	public static function stale_threshold_days()
	{
		return max(1, (int)apply_filters('sbi_backup_cache_stale_threshold_days', 7));
	}

	/**
	 * Days of staleness before the notice escalates.
	 *
	 * @return int
	 */
	public static function urgent_threshold_days()
	{
		return max(self::stale_threshold_days() + 1, (int)apply_filters('sbi_backup_cache_urgent_threshold_days', 21));
	}

	/**
	 * Evaluate the current staleness state across all tracked feeds.
	 *
	 * Prunes entries that have not been served from backup recently, entries
	 * for a builder feed that no longer exists, and entries for a legacy feed
	 * when legacy support is off: a feed that no longer renders should not nag.
	 *
	 * @return array {
	 *     @type int    $tier 0 healthy, 1 stale, 2 urgent.
	 *     @type int    $worst_days Days shown in the headline: the stalest feed, or
	 *                              the stalest displayed feed at tier 2.
	 *     @type int    $feed_count Number of feeds currently stale past the threshold.
	 *     @type int    $displayed_count How many of those were served within DISPLAY_WINDOW.
	 *     @type int    $capped_count Feeds old enough to be urgent but held at tier 1
	 *                                because they are not displayed.
	 *     @type array  $feeds Those feeds, stalest first: feed_id, legacy, name,
	 *                         days, displayed, page_title, page_url.
	 *     @type string $signature Changes whenever any rendered detail changes.
	 * }
	 */
	public static function evaluate()
	{
		$status = self::get_status();
		$now = time();
		$changed = false;

		$builder_names = self::builder_feed_names(array_keys($status['feeds']));
		$legacy_supported = self::legacy_support_enabled();

		$feeds = array();

		foreach ($status['feeds'] as $feed_id => $entry) {
			$feed_id = (string)$feed_id;
			$served_recently = is_array($entry) && !empty($entry['last_serve'])
				&& ($now - (int)$entry['last_serve']) <= self::ENTRY_RETENTION;
			$legacy = !ctype_digit($feed_id);
			$exists = $legacy
				? $legacy_supported
				: (null === $builder_names || isset($builder_names[ $feed_id ]));

			if (!$served_recently || !$exists) {
				unset($status['feeds'][ $feed_id ]);
				$changed = true;
				continue;
			}

			$content_ts = isset($entry['content_last_updated']) ? (int)$entry['content_last_updated'] : 0;
			if ($content_ts <= 0) {
				continue;
			}

			$age_days = (int)floor(($now - $content_ts) / DAY_IN_SECONDS);
			if ($age_days < self::stale_threshold_days()) {
				continue;
			}

			$displayed = ($now - (int)$entry['last_serve']) <= self::DISPLAY_WINDOW;
			$page = $displayed ? self::page_for_post(isset($entry['post_id']) ? (int)$entry['post_id'] : 0) : array();

			$feeds[] = array(
				'feed_id' => $feed_id,
				'legacy' => $legacy,
				'name' => !$legacy && isset($builder_names[ $feed_id ]) ? $builder_names[ $feed_id ] : '',
				'days' => $age_days,
				'displayed' => $displayed,
				'page_title' => isset($page['title']) ? $page['title'] : '',
				'page_url' => isset($page['url']) ? $page['url'] : '',
			);
		}

		if ($changed) {
			update_option(self::OPTION_NAME, $status, false);
		}

		usort($feeds, array(__CLASS__, 'compare_feeds'));

		$urgent_days = array();
		$displayed_count = 0;
		$capped_count = 0;
		foreach ($feeds as $feed) {
			$displayed_count += $feed['displayed'] ? 1 : 0;
			if (self::counts_toward_urgent($feed)) {
				$urgent_days[] = $feed['days'];
			} elseif ($feed['days'] >= self::urgent_threshold_days()) {
				$capped_count++;
			}
		}

		$tier = 0;
		$worst_days = 0;
		if ($feeds) {
			$tier = $urgent_days ? 2 : 1;
			$worst_days = $urgent_days ? max($urgent_days) : $feeds[0]['days'];
		}

		return array(
			'tier' => $tier,
			'worst_days' => $worst_days,
			'feed_count' => count($feeds),
			'displayed_count' => $displayed_count,
			'capped_count' => $capped_count,
			'feeds' => $feeds,
			'signature' => md5((string)wp_json_encode(array($tier, $worst_days, $feeds))),
		);
	}

	/**
	 * Whether a stale feed is old enough, and still displayed, to raise the
	 * urgent notice.
	 *
	 * SMASH-3000 option C: a feed not served from backup within
	 * DISPLAY_WINDOW is capped at tier 1. This is the whole cap. To drop it,
	 * return only the first comparison, and DISPLAY_WINDOW then only decides
	 * the "not currently shown" wording.
	 *
	 * @param array $feed One entry of evaluate()['feeds'].
	 *
	 * @return bool
	 */
	private static function counts_toward_urgent(array $feed)
	{
		return $feed['days'] >= self::urgent_threshold_days() && $feed['displayed'];
	}

	/**
	 * Sort callback: stalest first, then by id for a stable order.
	 *
	 * @param array $a Feed.
	 * @param array $b Feed.
	 *
	 * @return int
	 */
	private static function compare_feeds(array $a, array $b)
	{
		if ($a['days'] !== $b['days']) {
			return $b['days'] - $a['days'];
		}

		return strcmp($a['feed_id'], $b['feed_id']);
	}

	/**
	 * Whether sbi_statuses says legacy shortcode feeds are still in use.
	 *
	 * @return bool
	 */
	private static function legacy_support_enabled()
	{
		$statuses = get_option('sbi_statuses', array());

		return is_array($statuses) && !empty($statuses['support_legacy_shortcode']);
	}

	/**
	 * Names of the builder feeds that still exist, keyed by id.
	 *
	 * @param array $feed_ids Tracked feed ids; non-numeric (legacy) ids are ignored.
	 *
	 * @return array|null Id => name, or null when the lookup failed, so a
	 *                    database error never wipes the tracked feeds.
	 */
	private static function builder_feed_names(array $feed_ids)
	{
		$ids = array();
		foreach ($feed_ids as $feed_id) {
			if (ctype_digit((string)$feed_id)) {
				$ids[] = (int)$feed_id;
			}
		}

		if (!$ids) {
			return array();
		}

		global $wpdb;
		$feeds_table_name = $wpdb->prefix . 'sbi_feeds';
		$placeholders = implode(',', array_fill(0, count($ids), '%d'));
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, feed_name FROM $feeds_table_name WHERE id IN ($placeholders)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name from $wpdb->prefix; the IN list is generated %d markers.
				$ids
			),
			ARRAY_A
		);

		if (!is_array($rows) || !empty($wpdb->last_error)) {
			return null;
		}

		$names = array();
		foreach ($rows as $row) {
			if (is_array($row) && isset($row['id'])) {
				$names[ (string)$row['id'] ] = isset($row['feed_name']) ? (string)$row['feed_name'] : '';
			}
		}

		return $names;
	}

	/**
	 * Title and link of the page a feed was last served on.
	 *
	 * @param int $post_id Stored post id, 0 when unknown.
	 *
	 * @return array title and url, empty when the post is gone or not public.
	 */
	private static function page_for_post($post_id)
	{
		if ($post_id <= 0 || 'publish' !== get_post_status($post_id)) {
			return array();
		}

		$url = get_permalink($post_id);
		if (!is_string($url) || '' === $url) {
			return array();
		}

		return array(
			'title' => wp_strip_all_tags((string)get_the_title($post_id)),
			'url' => $url,
		);
	}

	/**
	 * Escaped HTML naming each counted feed, its day count and the page it
	 * was last shown on. One builder for the admin notice and the email, so
	 * feed names and page titles are escaped in one place. Lines are joined
	 * with <br>; beyond the limit the rest are summarised as "and N more".
	 *
	 * @param array $feeds Feeds from evaluate().
	 * @param int   $limit Feeds named before "and N more".
	 *
	 * @return string
	 */
	public static function feed_lines_html(array $feeds, $limit = self::MAX_LISTED_FEEDS)
	{
		$lines = array();
		foreach (array_slice($feeds, 0, max(1, (int)$limit)) as $feed) {
			if ($feed['legacy']) {
				$label = esc_html__('Legacy feed', 'instagram-feed');
			} else {
				$name = '' !== trim($feed['name']) ? $feed['name'] : __('Feed', 'instagram-feed');
				/* translators: 1. Feed name 2. Feed ID number */
				$label = sprintf(esc_html__('%1$s (ID %2$s)', 'instagram-feed'), esc_html($name), esc_html($feed['feed_id']));
			}

			$line = sprintf(
				/* translators: 1. Feed label 2. Number of days */
				esc_html(_n('%1$s: not updated for %2$d day.', '%1$s: not updated for %2$d days.', $feed['days'], 'instagram-feed')),
				$label,
				$feed['days']
			);

			if (!$feed['displayed']) {
				$line .= ' ' . esc_html__('Not currently shown on any page.', 'instagram-feed');
			} elseif ('' !== $feed['page_url']) {
				$title = '' !== $feed['page_title'] ? $feed['page_title'] : $feed['page_url'];
				$line .= ' ' . sprintf(
					/* translators: Link to the page the feed was last shown on */
					esc_html__('Last shown on %s.', 'instagram-feed'),
					'<a href="' . esc_url($feed['page_url']) . '">' . esc_html($title) . '</a>'
				);
			} else {
				$line .= ' ' . esc_html__('Shown on your site, but the page could not be identified.', 'instagram-feed');
			}

			$lines[] = $line;
		}

		$more = count($feeds) - count($lines);
		if ($more > 0) {
			/* translators: Number of further affected feeds that are not listed */
			$lines[] = esc_html(sprintf(_n('and %d more', 'and %d more', $more, 'instagram-feed'), $more));
		}

		return implode('<br>', $lines);
	}

	/**
	 * Where the notice button should go: the stalest feed's customizer, or
	 * All Feeds when that feed is a legacy feed.
	 *
	 * @param array $feeds Feeds from evaluate().
	 *
	 * @return array text and url.
	 */
	public static function action_for_feeds(array $feeds)
	{
		if ($feeds && !$feeds[0]['legacy']) {
			return array(
				'text' => __('Open this feed', 'instagram-feed'),
				'url' => admin_url('admin.php?page=sbi-feed-builder&feed_id=' . absint($feeds[0]['feed_id'])),
			);
		}

		return array(
			'text' => __('View all feeds', 'instagram-feed'),
			'url' => admin_url('admin.php?page=sbi-feed-builder'),
		);
	}

	/**
	 * Copy for a notice or email where no counted feed is displayed.
	 *
	 * @return string
	 */
	public static function idle_message()
	{
		return __('Instagram Feed has saved posts for a feed that is not currently shown on any of your pages, and it has not been able to get new posts for it. Visitors are not seeing old posts. If you no longer use this feed, you can ignore this or delete it. If you plan to show it again, check its connection first.', 'instagram-feed');
	}

	/**
	 * Copy saying why an old, undisplayed feed is not urgent.
	 *
	 * @return string
	 */
	public static function capped_message()
	{
		return __('Feeds that are not currently shown on any page are not treated as urgent.', 'instagram-feed');
	}

	/**
	 * The notice id for a tier. Tier 2 rotates weekly: dismissing it hides
	 * it for at most a week while the feed stays dead (AC 5), and the tier 1
	 * to tier 2 jump mints a fresh id so a tier 1 dismissal never suppresses
	 * the escalation.
	 *
	 * @param int $tier Tier 1 or 2.
	 *
	 * @return string
	 */
	public static function notice_id($tier)
	{
		if ($tier >= 2) {
			return self::NOTICE_ID_URGENT_PREFIX . gmdate('oW');
		}

		return self::NOTICE_ID;
	}

	/**
	 * The stored status option, shape-healed.
	 *
	 * @return array
	 */
	public static function get_status()
	{
		$status = get_option(self::OPTION_NAME, array());
		if (!is_array($status) || !isset($status['feeds']) || !is_array($status['feeds'])) {
			$status = array('feeds' => array());
		}

		return $status;
	}

	/**
	 * Remember what was last rendered — id, day count and feed count — so a
	 * tier change or recovery can remove the right notice, and a changed day
	 * count can refresh the copy (SBNotices ignores add_notice for an
	 * existing id, so stale copy must be removed before re-adding).
	 *
	 * @param string $notice_id Currently registered id, empty when none.
	 * @param int    $worst_days Day count rendered into the copy.
	 * @param int    $feed_count Feed count rendered into the copy.
	 * @param string $signature evaluate()['signature'], so a change to any rendered
	 *                          detail (name, page, per-feed days) refreshes the copy.
	 */
	public static function set_registered_notice($notice_id, $worst_days = 0, $feed_count = 0, $signature = '')
	{
		$status = self::get_status();
		$notice = array(
			'id' => (string)$notice_id,
			'days' => (int)$worst_days,
			'feeds' => (int)$feed_count,
			'signature' => (string)$signature,
		);

		if (isset($status['notice']) && $status['notice'] === $notice) {
			return;
		}

		$status['notice'] = $notice;
		update_option(self::OPTION_NAME, $status, false);
	}

	/**
	 * The last rendered notice state.
	 *
	 * @return array { @type string $id @type int $days @type int $feeds @type string $signature }
	 */
	public static function get_registered_notice()
	{
		$status = self::get_status();
		$notice = isset($status['notice']) && is_array($status['notice']) ? $status['notice'] : array();

		return array(
			'id' => isset($notice['id']) ? (string)$notice['id'] : '',
			'days' => isset($notice['days']) ? (int)$notice['days'] : 0,
			'feeds' => isset($notice['feeds']) ? (int)$notice['feeds'] : 0,
			'signature' => isset($notice['signature']) ? (string)$notice['signature'] : '',
		);
	}

	/**
	 * When the backup content was last refreshed from live data.
	 *
	 * @param string $feed_id Feed id as stored in the caches table.
	 *
	 * @return int Unix timestamp, 0 when unavailable.
	 */
	private static function content_last_updated($feed_id)
	{
		global $wpdb;
		$cache_table_name = $wpdb->prefix . 'sbi_feed_caches';

		// CAST makes the comparison exact-string: against a bigint feed_id
		// column a non-numeric key would coerce to 0 and match a stray row.
		$last_updated = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT last_updated FROM $cache_table_name WHERE CAST(feed_id AS CHAR) = %s AND cache_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name derived from $wpdb->prefix, not user input.
				$feed_id,
				self::BACKUP_CACHE_KEY
			)
		);

		if (empty($last_updated)) {
			return 0;
		}

		$ts = strtotime($last_updated . ' UTC');

		return false !== $ts ? $ts : 0;
	}
}
