<?php

namespace InstagramFeed\Admin;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * The Legacy Feeds screen: find pages that use a feed that does not exist,
 * and turn legacy feeds off (or back on).
 *
 * Legacy support lets `[instagram-feed]` with no feed number show the feed
 * settings from before version 6. It was never switched off, so a legacy feed
 * could stay on a site, go stale and raise alerts nobody could trace. This
 * screen lists what a legacy feed is used by before the owner confirms, and
 * keeps the legacy settings so legacy feeds can be turned back on.
 *
 * It is server-rendered on purpose: the All Feeds screen is a compiled Vue
 * bundle, and this needs no change to it.
 *
 * @since SMASH-3001
 */
class SBI_Legacy_Feeds
{
	const PAGE_SLUG = 'sbi-legacy-feeds';
	const ACTION_TURN_OFF = 'sbi_legacy_feeds_turn_off';
	const ACTION_TURN_ON = 'sbi_legacy_feeds_turn_on';
	const BACKUP_STATUS_OPTION = 'sbi_backup_cache_status';
	const SCAN_LIMIT = 500;
	const MISSING_LIMIT = 2000;
	const SCAN_BATCH = 50;
	const TITLE_LENGTH = 100;
	// The most post content, and the most Elementor data, that one scan reads: 64 MB each.
	const SCAN_BYTES = 67108864;
	// The longest shortcode or block comment that is read: 64 KB. shortcode_parse_atts() can take 250 bytes
	// of memory for each byte of a shortcode's attributes, so reading one takes about 16 MB at most.
	const TAG_BYTES = 65536;
	// The most memory that decoding one page's Elementor data may take, as decode_size() estimates it: 64 MB.
	const DECODE_BYTES = 67108864;
	// The most pages and widgets listed as not read, for the owner to check by hand.
	const UNREAD_LIMIT = 20;
	// The plugin's blocks in post content. The empty groups and \K take only positions, so no block is copied.
	const BLOCK_PATTERN = '/()<!--\s+wp:(smashballoon\/instagram-feed|sbi\/sbi-feed-block)'
		. '(?:()\s+\{.*?(\}))?\s*\/?\K-->/s';
	// The wp_posts columns read for each page that can be listed, so its edit link check sees the post as
	// get_post() gives it (can_edit()). They leave out the content, the filtered content and the excerpt,
	// which can be large.
	const POST_COLUMNS = array(
		'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_title', 'post_status', 'comment_status', 'ping_status',
		'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_parent', 'guid',
		'menu_order', 'post_type', 'post_mime_type', 'comment_count',
	);

	/**
	 * Whether the user can edit each post one scan() has checked, by post ID, so each post is checked once
	 * (can_edit()). A post can have thousands of listed items, and with a persistent object cache each
	 * check loads the whole post.
	 *
	 * @var array<int, bool>
	 */
	private static $can_edit = array();

	/**
	 * Hook the screen and its two actions.
	 */
	public function __construct()
	{
		add_action('admin_menu', array($this, 'register_menu'));
		add_action('admin_post_' . self::ACTION_TURN_OFF, array($this, 'handle_turn_off'));
		add_action('admin_post_' . self::ACTION_TURN_ON, array($this, 'handle_turn_on'));
	}

	/**
	 * The URL of the screen.
	 *
	 * @return string
	 */
	public static function page_url()
	{
		return admin_url('admin.php?page=' . self::PAGE_SLUG);
	}

	/**
	 * Whether legacy feeds are on.
	 *
	 * @return bool
	 */
	public static function is_enabled()
	{
		$statuses = get_option('sbi_statuses', array());

		return is_array($statuses) && !empty($statuses['support_legacy_shortcode']);
	}

	/**
	 * Whether the owner turned legacy feeds off here, so they can turn them back on.
	 *
	 * @return bool
	 */
	public static function was_turned_off()
	{
		$statuses = get_option('sbi_statuses', array());

		return is_array($statuses) && !empty($statuses['legacy_feeds_off']) && empty($statuses['support_legacy_shortcode']);
	}

	/**
	 * Register the screen without a menu entry.
	 */
	public function register_menu()
	{
		$cap = current_user_can('manage_instagram_feed_options') ? 'manage_instagram_feed_options' : 'manage_options';
		$cap = apply_filters('sbi_settings_pages_capability', $cap);

		$hook = add_submenu_page(
			'',
			__('Legacy Feeds', 'instagram-feed'),
			'',
			$cap,
			self::PAGE_SLUG,
			array($this, 'render_page')
		);

		// A page with no parent menu gets no title from WordPress, and admin-header.php then passes null to strip_tags().
		if ($hook) {
			add_action('load-' . $hook, array($this, 'set_page_title'));
		}
	}

	/**
	 * Give the screen its title, for the browser tab and admin-header.php.
	 */
	public function set_page_title()
	{
		global $title;
		$title = __('Legacy Feeds', 'instagram-feed');
	}

	/**
	 * Turn legacy feeds off after the owner confirmed.
	 */
	public function handle_turn_off()
	{
		$this->authorize(self::ACTION_TURN_OFF);

		self::turn_off();

		wp_safe_redirect(add_query_arg('sbi_legacy_result', 'off', self::page_url()));
		exit;
	}

	/**
	 * Turn legacy feeds back on.
	 */
	public function handle_turn_on()
	{
		$this->authorize(self::ACTION_TURN_ON);

		self::turn_on();

		wp_safe_redirect(add_query_arg('sbi_legacy_result', 'on', self::page_url()));
		exit;
	}

	/**
	 * Capability first, then the nonce, before anything changes.
	 *
	 * @param string $action The nonce action.
	 */
	private function authorize($action)
	{
		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_die(
				esc_html__('You do not have permission to do this.', 'instagram-feed'),
				'',
				array('response' => 403)
			);
		}
		check_admin_referer($action);
	}

	/**
	 * Turn legacy feeds off.
	 *
	 * Keeps the legacy settings and the old flag value, so turn_on() restores
	 * what the site had. Deletes every legacy cache row and drops legacy ids
	 * from the stale-feed status, leaving that option's other keys alone.
	 *
	 * @return array{cache_rows: int, stale_entries: int}
	 */
	public static function turn_off()
	{
		$statuses = get_option('sbi_statuses', array());
		if (!is_array($statuses)) {
			$statuses = array();
		}

		if (!empty($statuses['support_legacy_shortcode'])) {
			$statuses['legacy_feeds_off'] = array(
				'time' => time(),
				'previous' => $statuses['support_legacy_shortcode'],
			);
		}
		unset($statuses['support_legacy_shortcode']);
		update_option('sbi_statuses', $statuses);

		$result = array(
			'cache_rows' => self::delete_legacy_cache_rows(),
			'stale_entries' => self::remove_legacy_stale_entries(),
		);

		if (function_exists('sb_instagram_clear_page_caches')) {
			sb_instagram_clear_page_caches();
		}

		return $result;
	}

	/**
	 * Turn legacy feeds back on, with the flag value they had before.
	 *
	 * @return bool False when they were not turned off here.
	 */
	public static function turn_on()
	{
		$statuses = get_option('sbi_statuses', array());
		if (!is_array($statuses) || empty($statuses['legacy_feeds_off'])) {
			return false;
		}

		$previous = isset($statuses['legacy_feeds_off']['previous']) ? $statuses['legacy_feeds_off']['previous'] : true;
		$statuses['support_legacy_shortcode'] = !empty($previous) ? $previous : true;
		unset($statuses['legacy_feeds_off']);
		update_option('sbi_statuses', $statuses);

		if (function_exists('sb_instagram_clear_page_caches')) {
			sb_instagram_clear_page_caches();
		}

		return true;
	}

	/**
	 * How many legacy cache rows exist.
	 *
	 * @return int
	 */
	public static function count_legacy_cache_rows()
	{
		global $wpdb;
		$table = $wpdb->prefix . 'sbi_feed_caches';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a constant.
		return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE feed_id LIKE %s", $wpdb->esc_like('sbi_') . '%'));
	}

	/**
	 * Delete every cache row of a legacy feed, backups included.
	 *
	 * Legacy feed ids start with `sbi_`. Builder feed ids are bare digits in the cache, which strips
	 * the `*` from a builder feed's name, so the `sbi_` prefix never matches a builder row.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_legacy_cache_rows()
	{
		global $wpdb;
		$table = $wpdb->prefix . 'sbi_feed_caches';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a constant.
		$deleted = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE feed_id LIKE %s", $wpdb->esc_like('sbi_') . '%'));

		return is_int($deleted) ? $deleted : 0;
	}

	/**
	 * The legacy ids in the stale-feed status.
	 *
	 * @return string[]
	 */
	public static function legacy_stale_entries()
	{
		$status = get_option(self::BACKUP_STATUS_OPTION, array());
		if (!is_array($status) || empty($status['feeds']) || !is_array($status['feeds'])) {
			return array();
		}

		$ids = array();
		foreach (array_keys($status['feeds']) as $feed_id) {
			if (0 === strpos((string)$feed_id, 'sbi_')) {
				$ids[] = (string)$feed_id;
			}
		}

		return $ids;
	}

	/**
	 * Remove legacy ids from the stale-feed status.
	 *
	 * Reads and writes the option directly and leaves its other keys, such as
	 * the registered notice, as they were.
	 *
	 * @return int Entries removed.
	 */
	public static function remove_legacy_stale_entries()
	{
		$ids = self::legacy_stale_entries();
		if (empty($ids)) {
			return 0;
		}

		$status = get_option(self::BACKUP_STATUS_OPTION, array());
		foreach ($ids as $feed_id) {
			unset($status['feeds'][$feed_id]);
		}
		update_option(self::BACKUP_STATUS_OPTION, $status, false);

		return count($ids);
	}

	/**
	 * Find every shortcode, block and widget in a piece of content that has no
	 * feed number or a feed ID that does not exist.
	 *
	 * @param string     $content      Post content or widget text.
	 * @param int[]      $existing_ids IDs of the feeds that exist.
	 * @param array|null $room         How many findings of each reason the caller can still list, as
	 *                                 `missing_feed` and `no_feed`. The function keeps one more of each
	 *                                 than that, so the caller can tell a list was cut, and stops once
	 *                                 both kinds are past it. An item that can only be a kind past its
	 *                                 room is not classified. Null keeps every finding.
	 * @param int        $too_large    Counts the shortcodes and blocks too large to read (TAG_BYTES), and each
	 *                                 place where PCRE stopped before it could read them (next_block(), tags()).
	 *
	 * Each item is read as the plugin reads it when the page renders. Its tags are found the way
	 * do_shortcode() finds them (tags()), their attributes are parsed by WordPress's
	 * shortcode_parse_atts(), and they are classified as SB_Instagram_Settings::__construct() reads them
	 * (classify_atts()).
	 *
	 * @return array[] Each: kind (shortcode|block|divi), feed_id (int), feed_label (string), reason (no_feed|missing_feed), empty (true) for a feed ID with nothing in it, and legacy_feed (true) for feed=legacy.
	 */
	public static function find_in_content($content, array $existing_ids, $room = null, &$too_large = 0)
	{
		$found = array();
		$taken = array();
		if (!is_string($content) || $content === '') {
			return $found;
		}

		// Blocks first. WordPress renders them before the shortcodes, so the shortcode text in a block's
		// comment is skipped when the shortcodes are read (tags()), and isn't counted twice.
		for ($block = self::next_block($content, 0); $block; $block = self::next_block($content, $block['end'])) {
			$attrs = array();
			if ($block['attrs']) {
				list($from, $to) = $block['attrs'];
				if ($to - $from > self::TAG_BYTES) {
					$too_large++;
					continue;
				}
				$attrs = json_decode(trim(substr($content, $from, $to - $from)), true);
				$attrs = is_array($attrs) ? $attrs : array();
			}

			if ('sbi/sbi-feed-block' === $block['name']) {
				$shortcode = isset($attrs['shortcodeSettings']) && is_string($attrs['shortcodeSettings']) ? $attrs['shortcodeSettings'] : '';
				// The block removes "[instagram-feed" and every "]" from the settings, then hands do_shortcode()
				// what is left in a tag (SBI_Blocks::get_feed_html()), so a pasted [instagram-feed feed=0] is
				// feed 0, not "0]".
				$atts = null;
				$text = '[instagram-feed ' . str_replace(array('[instagram-feed', ']'), '', $shortcode) . ']';
				foreach (self::tags($text, 'instagram-feed', $too_large) as $args) {
					$atts = self::parse_atts($args);
				}
				if (null === $atts) {
					continue;
				}
			} elseif (!empty($attrs['feedId'])) {
				// The newer block shows nothing without a feed. Otherwise SB_Feed_Block::render_block()
				// renders [instagram-feed feed=(int)feedId], so a value that is not a number is feed 0.
				$atts = array('feed' => (string)(int)$attrs['feedId']);
			} else {
				continue;
			}
			if ($taken && self::only_past_kind($atts, $room, $taken)) {
				continue;
			}

			$finding = self::classify_atts($atts, $existing_ids);
			if ($finding) {
				$finding['kind'] = 'block';
				if ('sbi/sbi-feed-block' === $block['name'] && strpos($shortcode, 'feed=') === false) {
					// Pro's legacy block puts the first feed in a shortcode that has no feed= at all.
					$finding['block_without_feed'] = true;
				}
				if (self::add_finding($found, $finding, $room, $taken)) {
					return $found;
				}
			}
		}
		// PCRE stopped before it could find the next block, so the blocks after it are not read.
		if (false === $block) {
			$too_large++;
		}

		// A draft can hold tens of thousands of these, so whether each kind is past its room is kept here
		// and read again only after a finding is kept.
		$no_feed_past = self::past_room('no_feed', $room, $taken);
		$missing_past = self::past_room('missing_feed', $room, $taken);
		foreach (self::tags($content, 'instagram-feed', $too_large, true) as $args) {
			// Arguments without "feed" have no feed attribute, so the shortcode has no feed number. This is
			// only_past_kind() without the parse.
			if ($no_feed_past && stripos($args, 'feed') === false) {
				continue;
			}
			$atts = self::parse_atts($args);
			if (($no_feed_past || $missing_past) && self::only_past_kind($atts, $room, $taken)) {
				continue;
			}
			$finding = self::classify_atts($atts, $existing_ids);
			if ($finding) {
				$finding['kind'] = 'shortcode';
				if (self::add_finding($found, $finding, $room, $taken)) {
					return $found;
				}
				$no_feed_past = self::past_room('no_feed', $room, $taken);
				$missing_past = self::past_room('missing_feed', $room, $taken);
			}
		}

		// The Divi module registers its slug, sb_instagram_feed, as its shortcode (SBInstagramFeed::$slug in
		// both editions). It shows nothing without a feed. Otherwise SBInstagramFeed::render() renders
		// [instagram-feed feed="absint(feed_id)"], so only a feed ID can be wrong.
		foreach (self::tags($content, 'sb_instagram_feed', $too_large, true) as $args) {
			$module = self::parse_atts($args);
			if (empty($module['feed_id'])) {
				continue;
			}
			$atts = array('feed' => (string)absint($module['feed_id']));
			if ($taken && self::only_past_kind($atts, $room, $taken)) {
				continue;
			}
			$finding = self::classify_atts($atts, $existing_ids);
			if ($finding) {
				$finding['kind'] = 'divi';
				if (self::add_finding($found, $finding, $room, $taken)) {
					return $found;
				}
			}
		}

		return $found;
	}

	/**
	 * Find the Elementor widgets in a page's Elementor data that have no feed number or a missing feed ID.
	 *
	 * Both Elementor widgets show nothing when no feed is chosen. Each one then renders a shortcode
	 * its own way (elementor_atts()).
	 *
	 * @param string     $json         The `_elementor_data` meta value.
	 * @param int[]      $existing_ids IDs of the feeds that exist.
	 * @param array|null $room         As for find_in_content().
	 * @param int        $too_large    Counts the pages too large to decode (DECODE_BYTES) and the widget
	 *                                 shortcodes too long to read.
	 *
	 * @return array[]
	 */
	public static function find_in_elementor_data($json, array $existing_ids, $room = null, &$too_large = 0)
	{
		$found = array();
		$taken = array();
		$done = false;
		if (!is_string($json)) {
			return $found;
		}
		// json_decode() can take nearly 60 times the text's size, so a page that would take too much is not read.
		if (self::decode_size($json) > self::DECODE_BYTES) {
			$too_large++;
			return $found;
		}
		$data = json_decode($json, true);
		if (!is_array($data)) {
			return $found;
		}

		$walk = function ($elements) use (&$walk, &$found, &$taken, &$done, &$too_large, $existing_ids, $room) {
			foreach ($elements as $element) {
				if ($done) {
					return;
				}
				if (!is_array($element)) {
					continue;
				}
				if (isset($element['widgetType'], $element['settings']) && is_array($element['settings'])) {
					foreach (self::elementor_atts($element['widgetType'], $element['settings'], $too_large) as $atts) {
						if ($done || ($taken && self::only_past_kind($atts, $room, $taken))) {
							continue;
						}
						$finding = self::classify_atts($atts, $existing_ids);
						if ($finding) {
							$finding['kind'] = 'elementor';
							$done = self::add_finding($found, $finding, $room, $taken);
						}
					}
				}
				if (!empty($element['elements']) && is_array($element['elements'])) {
					$walk($element['elements']);
				}
			}
		};
		$walk($data);

		return $found;
	}

	/**
	 * Find the Instagram Feed widget instances that have no feed number or a missing feed ID.
	 *
	 * @param array      $instances    One widget's option value: instance number => settings.
	 * @param int[]      $existing_ids IDs of the feeds that exist.
	 * @param array|null $room         As for find_in_content().
	 * @param int        $too_large    As for find_in_content().
	 *
	 * @return array[]
	 */
	public static function find_in_widget_instances($instances, array $existing_ids, $room = null, &$too_large = 0)
	{
		$found = array();
		$taken = array();
		if (!is_array($instances)) {
			return $found;
		}

		foreach ($instances as $instance) {
			$text = is_array($instance) ? self::widget_text($instance) : null;
			if (null === $text) {
				continue;
			}
			if (self::past_room('missing_feed', $room, $taken) && self::past_room('no_feed', $room, $taken)) {
				break;
			}
			// The instance's text is read like any other content, with the room this list has left.
			$in_text = self::find_in_content($text, $existing_ids, self::room_after($room, $taken), $too_large);
			foreach ($in_text as $finding) {
				$finding['kind'] = 'widget';
				self::add_finding($found, $finding, $room, $taken);
			}
		}

		return $found;
	}

	/**
	 * The argument text of each [$tag] in a text that WordPress runs, in order, as do_shortcode() finds them.
	 *
	 * No tag runs unless the name is in the text on its own (name_runs()). Then WordPress's
	 * get_shortcode_regex() matches each tag: the name exactly as registered, then anything but a letter,
	 * digit, "_" or "-". A tag in double brackets is printed as text (do_shortcode_tag()). A "/" before the
	 * bracket closes the tag. A tag with [/$tag] after it wraps the text up to the first one, so no tag
	 * inside that runs. The regex is handed each tag with the character after it: given the rest of the
	 * text, it would read to the end for every tag, looking for a [/$tag], which takes seconds for a draft
	 * of thousands. The closing tag is looked up here instead, the way the regex finds it. A tag longer
	 * than TAG_BYTES is counted in $too_large and not read.
	 *
	 * @param string $text       The text.
	 * @param string $tag        The shortcode name.
	 * @param int    $too_large  Counts the tags too long to read, and the tags PCRE stopped on.
	 * @param bool   $in_content Whether the text is post content. WordPress renders the plugin's blocks
	 *                           before its shortcodes, so a tag inside a block's comment does not run.
	 *
	 * @return \Generator The text between the tag name and the closing bracket, for each tag that runs.
	 */
	private static function tags($text, $tag, &$too_large, $in_content = false)
	{
		// Built once for each name: the screen calls this for every block and Elementor widget too.
		static $patterns = array();
		if (!isset($patterns[$tag])) {
			$patterns[$tag] = '/' . get_shortcode_regex(array($tag)) . '/';
		}
		$pattern = $patterns[$tag];
		if (!self::name_runs($text, $tag, $in_content)) {
			return;
		}
		$opening = '[' . $tag;
		$closing = '[/' . $tag . ']';
		$last_closing = strrpos($text, $closing);
		$block = $in_content ? self::next_block($text, 0) : null;
		$offset = 0;
		$close = false;
		for ($open = strpos($text, $opening); false !== $open; $open = strpos($text, $opening, $offset)) {
			while ($block && $block['end'] <= $open) {
				$block = self::next_block($text, $block['end']);
			}
			if ($block && $block['start'] <= $open) {
				$offset = $block['end'];
				continue;
			}
			// The first "]" after the tag. Kept while later tags start before it, so the text is read once.
			if (false === $close || $close < $open) {
				$close = strpos($text, ']', $open);
				if (false === $close) {
					return;
				}
			}
			// A "[" just before the tag can make a pair of brackets, which keeps the tag from running.
			$start = $open > $offset && '[' === $text[$open - 1] ? $open - 1 : $open;
			if ($close - $open > self::TAG_BYTES) {
				// The start of the tag says whether WordPress runs it. One that does not, such as
				// [instagram-feed-pro, ends nothing, so the next tag can start inside it.
				// PCRE stopping (false) is read as a tag that runs, so it is counted.
				if (0 === preg_match($pattern, substr($text, $start, $open + strlen($opening) + 1 - $start) . ']')) {
					$offset = $open + 1;
					continue;
				}
				// One that does is counted, and wraps any text up to a later [/$tag] unless it closes itself.
				$too_large++;
				if ('/' !== $text[$close - 1] && false !== $last_closing && $last_closing > $close) {
					$close = strpos($text, $closing, $close + 1) + strlen($closing) - 1;
				}
				$offset = $close + 1;
				continue;
			}
			$matched = preg_match($pattern, substr($text, $start, $close + 2 - $start), $match);
			if (!$matched) {
				// PCRE can stop (false) on a tag WordPress might still run, such as one with thousands of
				// slashes: it is counted as too large to read.
				if (false === $matched) {
					$too_large++;
				}
				$offset = $close + 1;
				continue;
			}
			$after = $match[6];
			$end = $close + 1 + strlen($after);
			if ('' === $match[4] && false !== $last_closing && $last_closing > $close) {
				// The tag does not close itself and a [/$tag] comes later: it wraps the text up to the first one.
				$end = strpos($text, $closing, $close + 1) + strlen($closing);
				$after = ']' === substr($text, $end, 1) ? ']' : '';
				$end += strlen($after);
			}
			$offset = $end;
			if ('[' === $match[1] && ']' === $after) {
				continue;
			}
			yield $match[3];
		}
	}

	/**
	 * Whether do_shortcode() runs [$tag] in a text at all. It first collects the name after each "[", which
	 * ends at one of <>&/[]=, a space or a control character, and runs only the registered names it found
	 * (shortcodes.php:255-260). So no tag runs unless some "[$tag" is followed by one of those or by the
	 * end of the text, even where the regex would match it: alone, [instagram-feed"feed=7"] prints as text.
	 * In post content the plugin's blocks are rendered first, so a name inside one does not count.
	 *
	 * @param string $text       The text.
	 * @param string $tag        The shortcode name.
	 * @param bool   $in_content Whether the text is post content.
	 *
	 * @return bool
	 */
	private static function name_runs($text, $tag, $in_content)
	{
		$opening = '[' . $tag;
		$block = $in_content ? self::next_block($text, 0) : null;
		for ($open = strpos($text, $opening); false !== $open; $open = strpos($text, $opening, $open + 1)) {
			while ($block && $block['end'] <= $open) {
				$block = self::next_block($text, $block['end']);
			}
			if ($block && $block['start'] <= $open) {
				continue;
			}
			$next = $open + strlen($opening);
			if (!isset($text[$next]) || ord($text[$next]) <= 32 || false !== strpos('<>&/[]=', $text[$next])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The next of the plugin's blocks in post content, from an offset, by its positions only.
	 *
	 * @param string $content The post content.
	 * @param int    $offset  Where to look from.
	 *
	 * @return array|false|null name, start and end of the comment, and attrs: the start and end of its JSON,
	 *                          or null when it has none. Null when there is no block. False when PCRE stopped
	 *                          before it could tell, as it does at an unclosed opener followed by a long text.
	 */
	private static function next_block($content, $offset)
	{
		$matched = preg_match(self::BLOCK_PATTERN, $content, $match, PREG_OFFSET_CAPTURE, $offset);
		if (false === $matched) {
			return false;
		}
		if (!$matched) {
			return null;
		}

		return array(
			'name' => $match[2][0],
			'start' => $match[1][1],
			'end' => $match[0][1] + 3,
			'attrs' => isset($match[4]) ? array($match[3][1], $match[4][1] + 1) : null,
		);
	}

	/**
	 * An upper estimate of the memory json_decode() takes for a JSON text: its length, for the strings, then
	 * 512 bytes for each array or object and 192 for each comma, for the values. Measured on PHP 8.2 to 8.4
	 * for long lists, objects of many keys and deep nesting, the peak is at most 0.8 of this.
	 *
	 * @param string $json A JSON text.
	 *
	 * @return int
	 */
	private static function decode_size($json)
	{
		$arrays = substr_count($json, '{') + substr_count($json, '[');

		return strlen($json) + 512 * $arrays + 192 * substr_count($json, ',');
	}

	/**
	 * The attributes WordPress hands the shortcode handler for a tag's arguments, as its own
	 * shortcode_parse_atts() reads them.
	 *
	 * @param string $args The text between the tag name and the closing bracket, as tags() gives it.
	 *
	 * @return array
	 */
	private static function parse_atts($args)
	{
		$atts = shortcode_parse_atts((string)$args);

		// Before WordPress 6.5 a text with no attributes comes back as a string.
		return is_array($atts) ? $atts : array();
	}

	/**
	 * The attributes an Elementor widget renders its shortcode with: none, one set, or one for each
	 * [instagram-feed] tag its feed_id puts in the text.
	 *
	 * SB_Elementor_Feed_Widget::render() (sb-instagram-feed) renders feed=(int)feed_id.
	 * SBI_Elementor_Widget::render() (sbi-widget) puts feed_id into [instagram-feed feed=...] as it is,
	 * and Free's also shows nothing for a value equal to 0.
	 *
	 * @param string $type      The widget type.
	 * @param array  $settings  The widget settings.
	 * @param int    $too_large As for tags().
	 *
	 * @return array[]
	 */
	private static function elementor_atts($type, array $settings, &$too_large)
	{
		$feed_id = isset($settings['feed_id']) ? $settings['feed_id'] : null;
		if (empty($feed_id) || !is_scalar($feed_id)) {
			return array();
		}
		if ('sb-instagram-feed' === $type) {
			return array(array('feed' => (string)(int)$feed_id));
		}
		// The loose compare is Free's own: '0.0' and ' 0' equal 0 there.
		if ('sbi-widget' !== $type || (!self::is_pro() && $feed_id == 0)) {
			return array();
		}
		// The tags are found as in post content: a bracket in the value ends the tag early or starts another.
		$all = array();
		foreach (self::tags('[instagram-feed feed=' . $feed_id . ']', 'instagram-feed', $too_large) as $args) {
			$all[] = self::parse_atts($args);
		}

		return $all;
	}

	/**
	 * The text the plugin's own widget hands do_shortcode() for an instance, or null when it shows nothing.
	 *
	 * Both editions strip tags from the text first. Free's SbiWidget (widget.php) shows its content, or
	 * [instagram-feed] when it has none. Pro's SBI_Widget (inc/class-sb-instagram-widget.php) shows its
	 * content, else [instagram-feed feed=...] built from feed_id, else nothing.
	 *
	 * @param array $instance The widget instance.
	 *
	 * @return string|null
	 */
	private static function widget_text(array $instance)
	{
		if (isset($instance['content'])) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- the widget uses strip_tags(), so the screen must too.
			return is_scalar($instance['content']) ? strip_tags((string)$instance['content']) : null;
		}
		if (!self::is_pro()) {
			return '[instagram-feed]';
		}
		if (isset($instance['feed_id']) && is_scalar($instance['feed_id'])) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- the widget uses strip_tags(), so the screen must too.
			return sprintf('[instagram-feed feed=%s]', strip_tags((string)$instance['feed_id']));
		}

		return null;
	}

	/**
	 * Whether this is Pro, whose widget and Elementor widget read a feed differently from Free's.
	 *
	 * @return bool
	 */
	private static function is_pro()
	{
		return function_exists('sbi_builder_pro');
	}

	/**
	 * Keep a finding, unless the caller has no room for its kind and one more.
	 *
	 * @param array      $found   The findings so far.
	 * @param array      $finding The finding.
	 * @param array|null $room    How many of each reason the caller can still list, or null for no limit.
	 * @param array      $taken   How many of each reason were kept so far.
	 *
	 * @return bool True when both kinds are past their room, so nothing more is worth looking for.
	 */
	private static function add_finding(array &$found, array $finding, $room, array &$taken)
	{
		if (null === $room) {
			$found[] = $finding;
			return false;
		}

		$key = 'missing_feed' === $finding['reason'] ? 'missing_feed' : 'no_feed';
		$taken[$key] = isset($taken[$key]) ? $taken[$key] : 0;
		if ($taken[$key] <= (int)$room[$key]) {
			$taken[$key]++;
			$found[] = $finding;
		}

		return self::past_room('missing_feed', $room, $taken) && self::past_room('no_feed', $room, $taken);
	}

	/**
	 * Whether a finder already keeps one more finding of a kind than the caller has room for, so it
	 * would drop any other finding of that kind.
	 *
	 * @param string     $kind  missing_feed or no_feed.
	 * @param array|null $room  As for add_finding().
	 * @param array      $taken As for add_finding().
	 *
	 * @return bool
	 */
	private static function past_room($kind, $room, array $taken)
	{
		return null !== $room && (isset($taken[$kind]) ? $taken[$kind] : 0) > (int)$room[$kind];
	}

	/**
	 * The room a list has left after the findings already kept: -1 for a kind past its room.
	 *
	 * @param array|null $room  As for add_finding().
	 * @param array      $taken As for add_finding().
	 *
	 * @return array|null
	 */
	private static function room_after($room, array $taken)
	{
		if (null === $room) {
			return null;
		}
		foreach (array('missing_feed', 'no_feed') as $kind) {
			$room[$kind] = (int)$room[$kind] - (isset($taken[$kind]) ? $taken[$kind] : 0);
		}

		return $room;
	}

	/**
	 * Whether a shortcode's attributes can only give a finding of a kind that is past its room, so
	 * classifying them can add nothing. No kind is past its room before a finding is kept, so callers
	 * test an empty $taken first: it saves the calls for each item on most pages.
	 *
	 * @param array      $atts  The shortcode attributes.
	 * @param array|null $room  As for add_finding().
	 * @param array      $taken As for add_finding().
	 *
	 * @return bool
	 */
	private static function only_past_kind(array $atts, $room, array $taken)
	{
		$no_feed = !self::feed_att_is_empty($atts)
			&& (empty($atts['feed']) || 'legacy' === $atts['feed'] || self::customizer_shows_legacy($atts));

		return self::past_room($no_feed ? 'no_feed' : 'missing_feed', $room, $taken);
	}

	/**
	 * Whether the plugin reads the attributes as a feed attribute with nothing in it, as
	 * SB_Instagram_Settings::__construct() does outside the customizer.
	 *
	 * @param array $atts The shortcode attributes.
	 *
	 * @return bool
	 */
	private static function feed_att_is_empty(array $atts)
	{
		return empty($atts['customizer']) && \SB_Instagram_Settings::has_empty_feed_att($atts);
	}

	/**
	 * Whether a feed ID that does not exist shows the legacy feed, as a shortcode with no feed number does.
	 * Pro's SB_Instagram_Settings_Pro::__construct() returns the missing-feed error only outside the
	 * customizer, so with a customizer attribute it goes on to the legacy settings. Free's returns the error.
	 *
	 * @param array $atts The shortcode attributes.
	 *
	 * @return bool
	 */
	private static function customizer_shows_legacy(array $atts)
	{
		return self::is_pro() && !empty($atts['customizer']);
	}

	/**
	 * Say what the plugin shows for a shortcode's attributes, or nothing when it shows a feed that exists.
	 *
	 * The order is SB_Instagram_Settings::__construct()'s, the same in both editions: a feed attribute
	 * with nothing in it, then no feed number (none, empty or 0), then the legacy feed by name, then a
	 * feed ID, which get_settings_by_feed_id() reads as intval(). In Pro a feed ID that does not exist
	 * with a customizer attribute shows the legacy feed (customizer_shows_legacy()).
	 *
	 * @param array $atts         The shortcode attributes.
	 * @param int[] $existing_ids IDs of the feeds that exist.
	 *
	 * @return array|null
	 */
	private static function classify_atts(array $atts, array $existing_ids)
	{
		if (self::feed_att_is_empty($atts)) {
			// `feed=`, `feed=""` and `feed= num=6` (read as feed "num=6") are a feed ID with nothing in it.
			return array(
				'feed_id' => 0,
				'feed_label' => '',
				'reason' => 'missing_feed',
				'empty' => true,
			);
		}

		$feed = isset($atts['feed']) ? $atts['feed'] : null;
		if (empty($feed)) {
			return array(
				'feed_id' => 0,
				'feed_label' => '',
				'reason' => 'no_feed',
			);
		}

		if ('legacy' === $feed) {
			// Asks for the legacy feed by name. The compare is case-sensitive, so feed=Legacy is a feed ID
			// that does not exist. With legacy feeds off nothing takes its place.
			return array(
				'feed_id' => 0,
				'feed_label' => '',
				'reason' => 'no_feed',
				'legacy_feed' => true,
			);
		}

		$feed_id = intval($feed);
		if ($feed_id > 0 && in_array($feed_id, $existing_ids, true)) {
			return null;
		}

		if (self::customizer_shows_legacy($atts)) {
			// With legacy feeds off nothing takes its place: the feed ID keeps the default feed 1 out.
			return array(
				'feed_id' => 0,
				'feed_label' => '',
				'reason' => 'no_feed',
				'legacy_feed' => true,
			);
		}

		return array(
			'feed_id' => max(0, $feed_id),
			'feed_label' => substr(preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$feed), 0, 40),
			'reason' => 'missing_feed',
		);
	}

	/**
	 * IDs of the feeds that exist.
	 *
	 * @return int[]
	 */
	public static function existing_feed_ids()
	{
		global $wpdb;
		$table = $wpdb->prefix . 'sbi_feeds';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a constant.
		$ids = $wpdb->get_col("SELECT id FROM {$table}");

		return array_map('intval', is_array($ids) ? $ids : array());
	}

	/**
	 * Find every use of a feed with no number or a missing ID across the site's content.
	 *
	 * Looks in posts and pages of every type except trash and revisions, in
	 * Elementor data, and in widget settings. Shortcodes in theme template
	 * files and in other plugins' data can't be found this way.
	 *
	 * Items with a missing or empty feed ID are kept up to MISSING_LIMIT, items with no feed number up to
	 * SCAN_LIMIT, each with its own truncated flag. rows_truncated says more posts or Elementor pages
	 * matched than were read. Once both lists are full and flagged, no more post or Elementor content
	 * is read: nothing in it could change the lists or their flags. Each of the two reads stops before
	 * SCAN_BYTES of content, and bytes_truncated says one of them stopped there. large_truncated says a
	 * shortcode, block or Elementor page was too large to read (TAG_BYTES, DECODE_BYTES). unread lists the
	 * pages and widgets either limit kept from being read, in full or in part, up to UNREAD_LIMIT, and
	 * unread_truncated says there were more.
	 *
	 * @param int $max_bytes The most content each of the two reads takes. Tests pass a small one.
	 *
	 * @return array{items: array[], truncated: bool, missing_truncated: bool, no_feed_truncated: bool, rows_truncated: bool, bytes_truncated: bool, large_truncated: bool, unread: array[], unread_truncated: bool}
	 */
	public static function scan($max_bytes = self::SCAN_BYTES)
	{
		global $wpdb;

		self::$can_edit = array();
		$existing = self::existing_feed_ids();
		$items = array();
		// How many of each kind are in the list, and what was cut. Pages with a missing or empty feed ID
		// are the point of the screen and are few, so they have their own, larger bound.
		$counts = array('missing_feed' => 0, 'no_feed' => 0);
		$flags = array('missing' => false, 'no_feed' => false, 'rows' => false, 'bytes' => false);
		$too_large = 0;
		// What was not read, for the owner to check by hand: up to UNREAD_LIMIT pages and widgets, and whether
		// there were more.
		$unread = array('items' => array(), 'more' => false);
		$limit = self::SCAN_LIMIT;

		$like = function ($text) use ($wpdb) {
			return '%' . $wpdb->esc_like($text) . '%';
		};

		// Select the matching IDs and the size of their content first, then read the content a batch at a time,
		// each batch within what is left of the byte budget (next_batch()). So the page and Elementor content
		// of up to 1,000 posts is never in memory at once, nor more of it than the budget.
		list($post_ids, $post_sizes) = self::ids_and_sizes($wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, LENGTH(post_content) AS bytes FROM {$wpdb->posts}
				WHERE post_status NOT IN ('trash', 'auto-draft', 'inherit')
				AND post_type NOT IN ('revision', 'nav_menu_item')
				AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)
				ORDER BY ID DESC LIMIT %d",
				$like('[instagram-feed'),
				$like('wp:smashballoon/instagram-feed'),
				$like('wp:sbi/sbi-feed-block'),
				$like('sb_instagram_feed'),
				$limit + 1
			),
			ARRAY_A
		));
		if (count($post_ids) > $limit) {
			$flags['rows'] = true;
			$post_ids = array_slice($post_ids, 0, $limit);
		}
		$bytes = 0;
		$cut = false;
		$columns = self::post_columns();
		$total = count($post_ids);
		for ($next = 0; !$cut && !self::lists_closed($flags) && $next < $total; $next += count($batch)) {
			$batch = self::next_batch($post_ids, $post_sizes, $next, $max_bytes - $bytes);
			if (!$batch) {
				// The next post alone is past what is left of the budget: the read ends there, as at within_budget().
				$flags['bytes'] = true;
				self::note_unread_after_cut($unread, array(), array_slice($post_ids, $next));
				break;
			}
			$placeholders = implode(', ', array_fill(0, count($batch), '%d'));
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the columns are a constant and the placeholders are generated %d.
			$posts = $wpdb->get_results($wpdb->prepare("SELECT {$columns}, post_content FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) ORDER BY ID DESC", $batch), ARRAY_A);
			$posts = is_array($posts) ? $posts : array();
			foreach ($posts as $i => $post) {
				if (self::lists_closed($flags)) {
					break;
				}
				// The database's size can be short of the bytes PHP gets, so each row is still counted.
				if (!self::within_budget($bytes, $post['post_content'], $max_bytes, $flags)) {
					$cut = true;
					$later = array_slice($post_ids, $next + count($batch));
					self::note_unread_after_cut($unread, array_slice($posts, $i), $later);
					break;
				}
				$before = $too_large;
				$findings = self::find_in_content($post['post_content'], $existing, self::room_left($counts), $too_large);
				if ($too_large > $before) {
					// Only part of the post was not read: a shortcode or block too large, or what followed a
					// block PCRE could not read. The rest of it was read.
					self::note_unread($unread, self::unread_post('partial', $post));
				}
				foreach ($findings as $finding) {
					if (self::list_has_room($counts, $flags, $finding)) {
						self::push_item($items, $counts, self::with_post($finding, $post));
					}
				}
			}
			unset($posts);
		}

		// Each page's size is that of all its _elementor_data rows, as the batch reads them. A GROUP BY with the
		// size took seconds on SQLite for 500 pages of 1 MB; this takes a fraction of one.
		list($elementor_ids, $elementor_sizes) = self::ids_and_sizes($wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, (SELECT SUM(LENGTH(m.meta_value)) FROM {$wpdb->postmeta} m
				WHERE m.post_id = p.ID AND m.meta_key = '_elementor_data') AS bytes FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_elementor_data'
				AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')
				AND p.post_type NOT IN ('revision', 'nav_menu_item')
				AND (pm.meta_value LIKE %s OR pm.meta_value LIKE %s)
				ORDER BY p.ID DESC LIMIT %d",
				$like('sbi-widget'),
				$like('sb-instagram-feed'),
				$limit + 1
			),
			ARRAY_A
		));
		if (count($elementor_ids) > $limit) {
			$flags['rows'] = true;
			$elementor_ids = array_slice($elementor_ids, 0, $limit);
		}
		$bytes = 0;
		$cut = false;
		$columns = self::post_columns('p');
		$total = count($elementor_ids);
		for ($next = 0; !$cut && !self::lists_closed($flags) && $next < $total; $next += count($batch)) {
			$batch = self::next_batch($elementor_ids, $elementor_sizes, $next, $max_bytes - $bytes);
			if (!$batch) {
				// The next page alone is past what is left of the budget: the read ends there, as at within_budget().
				$flags['bytes'] = true;
				self::note_unread_after_cut($unread, array(), array_slice($elementor_ids, $next));
				break;
			}
			$placeholders = implode(', ', array_fill(0, count($batch), '%d'));
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the columns are a constant and the placeholders are generated %d.
			$posts = $wpdb->get_results($wpdb->prepare("SELECT {$columns}, pm.meta_value AS elementor_data FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_elementor_data' AND p.ID IN ({$placeholders}) ORDER BY p.ID DESC", $batch), ARRAY_A);
			$posts = is_array($posts) ? $posts : array();
			foreach ($posts as $i => $post) {
				if (self::lists_closed($flags)) {
					break;
				}
				// The database's size can be short of the bytes PHP gets, so each row is still counted.
				if (!self::within_budget($bytes, $post['elementor_data'], $max_bytes, $flags)) {
					$cut = true;
					$later = array_slice($elementor_ids, $next + count($batch));
					self::note_unread_after_cut($unread, array_slice($posts, $i), $later);
					break;
				}
				$before = $too_large;
				$findings = self::find_in_elementor_data($post['elementor_data'], $existing, self::room_left($counts), $too_large);
				if ($too_large > $before) {
					// A page too large to decode was not read at all. Otherwise only a widget's shortcode was too long.
					$why = self::decode_size($post['elementor_data']) > self::DECODE_BYTES ? 'large' : 'partial';
					self::note_unread($unread, self::unread_post($why, $post));
				}
				foreach ($findings as $finding) {
					if (self::list_has_room($counts, $flags, $finding)) {
						self::push_item($items, $counts, self::with_post($finding, $post));
					}
				}
			}
			unset($posts);
		}

		foreach (array('widget_instagram-feed-widget', 'widget_text', 'widget_custom_html', 'widget_block') as $option) {
			$instances = get_option($option, array());
			$before = $too_large;
			if ('widget_instagram-feed-widget' === $option) {
				$found = self::find_in_widget_instances($instances, $existing, self::room_left($counts), $too_large);
			} else {
				$found = array();
				if (is_array($instances)) {
					foreach ($instances as $instance) {
						$text = is_array($instance) ? (isset($instance['text']) ? $instance['text'] : (isset($instance['content']) ? $instance['content'] : '')) : '';
						$findings = self::find_in_content($text, $existing, self::room_left($counts), $too_large);
						foreach ($findings as $finding) {
							$finding['kind'] = 'widget';
							$found[] = $finding;
						}
					}
				}
			}
			foreach ($found as $finding) {
				if (!self::list_has_room($counts, $flags, $finding)) {
					continue;
				}
				$finding['post_id'] = 0;
				$finding['title'] = __('A widget', 'instagram-feed');
				$finding['post_type'] = '';
				$finding['edit_url'] = admin_url('widgets.php');
				self::push_item($items, $counts, $finding);
			}
			if ($too_large > $before) {
				// Only a shortcode or block in a widget was too large. The rest of the widgets were read.
				$widget = array('why' => 'partial', 'post_id' => 0, 'title' => __('A widget', 'instagram-feed'), 'post_type' => '');
				self::note_unread($unread, $widget + array('edit_url' => admin_url('widgets.php')));
			}
		}

		return array(
			'items' => $items,
			'truncated' => $flags['missing'] || $flags['no_feed'] || $flags['rows'] || $flags['bytes']
				|| $too_large > 0,
			'missing_truncated' => $flags['missing'],
			'no_feed_truncated' => $flags['no_feed'],
			'rows_truncated' => $flags['rows'],
			'bytes_truncated' => $flags['bytes'],
			'large_truncated' => $too_large > 0,
			'unread' => $unread['items'],
			'unread_truncated' => $unread['more'],
		);
	}

	/**
	 * The IDs a scan reads, in order, and the size of each one's content, from rows of ID and bytes.
	 *
	 * @param array|null $rows The rows, as $wpdb->get_results() gives them.
	 *
	 * @return array{0: int[], 1: int[]} The IDs, and the sizes by ID.
	 */
	private static function ids_and_sizes($rows)
	{
		$ids = array();
		$sizes = array();
		foreach (is_array($rows) ? $rows : array() as $row) {
			$id = (int)$row['ID'];
			$ids[] = $id;
			$sizes[$id] = (int)$row['bytes'];
		}

		return array($ids, $sizes);
	}

	/**
	 * The next batch to read: up to SCAN_BATCH of the IDs from $next on, as long as their content fits in
	 * what is left of the budget. Empty when the first of them alone does not fit.
	 *
	 * @param int[] $ids   The IDs, in the order they are read.
	 * @param int[] $sizes The size of each ID's content, by ID.
	 * @param int   $next  The place in $ids of the first one not read.
	 * @param int   $room  The bytes left in the budget.
	 *
	 * @return int[]
	 */
	private static function next_batch(array $ids, array $sizes, $next, $room)
	{
		$batch = array();
		$total = count($ids);
		for ($i = $next; $i < $total && $i < $next + self::SCAN_BATCH; $i++) {
			$room -= $sizes[$ids[$i]];
			if ($room < 0) {
				break;
			}
			$batch[] = $ids[$i];
		}

		return $batch;
	}

	/**
	 * Keep a page or widget that was not read, unless the list is full.
	 *
	 * @param array $unread items and more, as scan() keeps them.
	 * @param array $item   why (partial|large|budget), post_id, title, post_type and edit_url.
	 *
	 * @return bool False when the list is full.
	 */
	private static function note_unread(array &$unread, array $item)
	{
		if (count($unread['items']) >= self::UNREAD_LIMIT) {
			$unread['more'] = true;
			return false;
		}
		$unread['items'][] = $item;

		return true;
	}

	/**
	 * Keep the rows a read stopped before at its byte budget: the rest of its batch, then the IDs after it,
	 * read without their content (POST_COLUMNS), with one query for as many as the list has room for.
	 *
	 * @param array $unread    As for note_unread().
	 * @param array $rows      The rows of the batch from the first one not read, as edit_link() reads them.
	 * @param int[] $later_ids The IDs of the later batches.
	 */
	private static function note_unread_after_cut(array &$unread, array $rows, array $later_ids)
	{
		global $wpdb;

		foreach ($rows as $row) {
			if (!self::note_unread($unread, self::unread_post('budget', $row))) {
				return;
			}
		}
		$room = self::UNREAD_LIMIT - count($unread['items']);
		if (!$later_ids) {
			return;
		}
		if (count($later_ids) > $room) {
			$unread['more'] = true;
		}
		if ($room < 1) {
			return;
		}
		$ids = array_slice($later_ids, 0, $room);
		$placeholders = implode(', ', array_fill(0, count($ids), '%d'));
		$columns = self::post_columns();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the columns are a constant and the placeholders are generated %d.
		$titles = $wpdb->get_results($wpdb->prepare("SELECT {$columns} FROM {$wpdb->posts} WHERE ID IN ({$placeholders}) ORDER BY ID DESC", $ids), ARRAY_A);
		foreach (is_array($titles) ? $titles : array() as $row) {
			self::note_unread($unread, self::unread_post('budget', $row));
		}
	}

	/**
	 * How many more items of each kind the list can take.
	 *
	 * @param array $counts How many items of each reason are in the list.
	 *
	 * @return array
	 */
	private static function room_left(array $counts)
	{
		return array(
			'missing_feed' => max(0, self::MISSING_LIMIT - $counts['missing_feed']),
			'no_feed' => max(0, self::SCAN_LIMIT - $counts['no_feed']),
		);
	}

	/**
	 * Whether the list has room for a finding's kind. Sets that kind's flag when it has none, so a
	 * dropped finding is never built into an item (a post lookup and a link each).
	 *
	 * @param array $counts  How many items of each reason are in the list.
	 * @param array $flags   Truncated flags.
	 * @param array $finding The finding.
	 *
	 * @return bool
	 */
	private static function list_has_room(array $counts, array &$flags, array $finding)
	{
		$missing = 'missing_feed' === $finding['reason'];
		if ($counts[$missing ? 'missing_feed' : 'no_feed'] >= ($missing ? self::MISSING_LIMIT : self::SCAN_LIMIT)) {
			$flags[$missing ? 'missing' : 'no_feed'] = true;
			return false;
		}

		return true;
	}

	/**
	 * Whether both lists are full and flagged as cut. A flag is set only when its list is full, so after
	 * that the scan can add no item and change no flag.
	 *
	 * @param array $flags Truncated flags.
	 *
	 * @return bool
	 */
	private static function lists_closed(array $flags)
	{
		return $flags['missing'] && $flags['no_feed'];
	}

	/**
	 * Count one row's content against a read's budget. A row that would go past it is not read, and the
	 * bytes flag is set. A budget in bytes, not in seconds, gives the same list on every run.
	 *
	 * @param int    $bytes     The bytes this read has taken so far.
	 * @param string $text      The row's content.
	 * @param int    $max_bytes The read's budget.
	 * @param array  $flags     Truncated flags.
	 *
	 * @return bool Whether the row is within the budget.
	 */
	private static function within_budget(&$bytes, $text, $max_bytes, array &$flags)
	{
		$size = is_string($text) ? strlen($text) : 0;
		if ($bytes + $size > $max_bytes) {
			$flags['bytes'] = true;
			return false;
		}
		$bytes += $size;

		return true;
	}

	/**
	 * Add an item to the list. The caller has already checked list_has_room() for it.
	 *
	 * One draft can hold tens of thousands of shortcodes, so each kind is capped, not only the rows read.
	 * Items with a missing or empty feed ID have MISSING_LIMIT, items with no feed number SCAN_LIMIT.
	 *
	 * @param array $items  The list so far.
	 * @param array $counts How many items of each reason are in the list.
	 * @param array $item   The item.
	 */
	private static function push_item(array &$items, array &$counts, array $item)
	{
		$counts['missing_feed' === $item['reason'] ? 'missing_feed' : 'no_feed']++;
		$items[] = $item;
	}

	/**
	 * Add the page a finding was found on.
	 *
	 * @param array $finding A finding.
	 * @param array $post    A row, as edit_link() reads it.
	 *
	 * @return array
	 */
	private static function with_post(array $finding, array $post)
	{
		$finding = self::with_title($finding, $post);
		$finding['edit_url'] = self::edit_link($post);

		return $finding;
	}

	/**
	 * Add a post's ID, short title and post type.
	 *
	 * @param array $item An item.
	 * @param array $post A row with ID, post_title and post_type.
	 *
	 * @return array
	 */
	private static function with_title(array $item, array $post)
	{
		$item['post_id'] = (int)$post['ID'];
		$item['title'] = $post['post_title'] !== '' ? self::short_title($post['post_title']) : sprintf(
			/* translators: %d: post ID */
			__('(no title) #%d', 'instagram-feed'),
			(int)$post['ID']
		);
		$item['post_type'] = $post['post_type'];

		return $item;
	}

	/**
	 * A post that was not read, or not read in full, for the list under the footnote.
	 *
	 * @param string $why  partial (part of it was too large), large (all of it was) or budget.
	 * @param array  $post A row, as edit_link() reads it.
	 *
	 * @return array why, post_id, title, post_type and edit_url.
	 */
	private static function unread_post($why, array $post)
	{
		$item = self::with_title(array('why' => $why), $post);
		$item['edit_url'] = self::edit_link($post);

		return $item;
	}

	/**
	 * A post's edit link, as get_edit_post_link() gives it in its raw form (WordPress 6.5.2,
	 * link-template.php:1453-1500), from the row the scan read. can_edit() says how the capability check
	 * reads the post.
	 *
	 * @param array $row The POST_COLUMNS of a post, as the scan read them.
	 *
	 * @return string|null Null when the user cannot edit the post, as from get_edit_post_link().
	 */
	private static function edit_link(array $row)
	{
		$post = (object)array('filter' => 'raw');
		foreach (self::POST_COLUMNS as $key) {
			$post->$key = isset($row[$key]) ? (string)$row[$key] : '';
		}
		// As sanitize_post() keeps them for get_post().
		foreach (array('ID', 'post_parent', 'menu_order') as $key) {
			$post->$key = (int)$post->$key;
		}
		$type = get_post_type_object($post->post_type);
		if (!$type || !self::can_edit($post)) {
			return null;
		}
		$link = '';
		if ('wp_template' === $post->post_type || 'wp_template_part' === $post->post_type) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- get_edit_post_link() uses urlencode(), and the link must match it.
			$link = admin_url(sprintf($type->_edit_link, $post->post_type, urlencode(get_stylesheet() . '//' . $post->post_name)));
		} elseif ('wp_navigation' === $post->post_type) {
			$link = admin_url(sprintf($type->_edit_link, (string)$post->ID));
		} elseif ($type->_edit_link) {
			$link = admin_url(sprintf($type->_edit_link . '&action=edit', $post->ID));
		}

		return apply_filters('get_edit_post_link', $link, $post->ID, 'raw');
	}

	/**
	 * Whether the user can edit a post, checked as get_edit_post_link() checks it: current_user_can() with
	 * the post's ID, which is what map_meta_cap and user_has_cap filters get from WordPress.
	 *
	 * The check reads the post with get_post(), which on a cache miss loads the whole row, content
	 * included, and keeps it in the object cache. So the row the scan read, with every column but the
	 * content, the filtered content and the excerpt, is put in the cache first, as the raw post get_post()
	 * keeps, and no post is read from the database. Only a cache that this request alone holds gets it,
	 * and the entry is deleted after the check, so it keeps no post in memory.
	 *
	 * A persistent object cache is shared with other requests, which could read a post with no content.
	 * There, get_post() loads the post as for get_edit_post_link(), and the entry is deleted after the
	 * check. A post that was already in that cache stays there for the other requests, and this request
	 * keeps its copy, as with get_edit_post_link().
	 *
	 * @param object $post A raw post made from the row (edit_link()).
	 *
	 * @return bool
	 */
	private static function can_edit($post)
	{
		if (isset(self::$can_edit[$post->ID])) {
			return self::$can_edit[$post->ID];
		}
		$shared = wp_using_ext_object_cache();
		$found = false;
		if ($shared) {
			wp_cache_get($post->ID, 'posts', false, $found);
		}
		// wp_cache_add() leaves a post that is already in the cache as it is.
		$added = !$shared && wp_cache_add($post->ID, $post, 'posts');
		try {
			$can = current_user_can('edit_post', $post->ID);
		} finally {
			// Also when a capability filter throws, so no post without its content stays in the cache, and
			// nothing is kept for the post.
			if ($added || ($shared && !$found)) {
				// Not clean_post_cache(): it loads the post, runs hooks that purge page caches, and resets every
				// post query's cache.
				wp_cache_delete($post->ID, 'posts');
			}
		}
		self::$can_edit[$post->ID] = $can;

		return $can;
	}

	/**
	 * The POST_COLUMNS for a SELECT, each with a table alias when one is given.
	 *
	 * @param string $alias The table alias, or '' for none.
	 *
	 * @return string
	 */
	private static function post_columns($alias = '')
	{
		$prefix = '' === $alias ? '' : $alias . '.';

		return $prefix . implode(', ' . $prefix, self::POST_COLUMNS);
	}

	/**
	 * A post title cut to TITLE_LENGTH characters, with an ellipsis.
	 *
	 * A title can be tens of KB, and the screen prints one for every row. WordPress stores a
	 * Contributor's & as &amp;, and on a utf8 posts table an emoji as &#x1f600;, so a cut can land
	 * inside an entity. The part of it that is left is dropped with wp_html_excerpt()'s pattern,
	 * with the bound raised from 6 to 8 characters after the &. kses keeps no entity longer than
	 * that (&thetasym;, &#1114111; and &#x10ffff; have 8), because it strips leading zeros from
	 * numeric ones. A title saved without kses can keep those zeros, and no bound covers them.
	 * wp_html_excerpt() is not called because it also strips tags, and this screen prints a
	 * title's tags as text, as the WordPress post list does.
	 *
	 * @param string $title The post title.
	 *
	 * @return string
	 */
	private static function short_title($title)
	{
		$title = (string)$title;
		if (mb_strlen($title) <= self::TITLE_LENGTH) {
			return $title;
		}

		return preg_replace('/&[^;\s]{0,8}$/', '', mb_substr($title, 0, self::TITLE_LENGTH - 1)) . "\u{2026}";
	}

	/**
	 * The name of a place a feed is used, for the list.
	 *
	 * @param string $kind A finding kind.
	 *
	 * @return string
	 */
	private static function kind_label($kind)
	{
		switch ($kind) {
			case 'block':
				return __('Block', 'instagram-feed');
			case 'elementor':
				return __('Elementor widget', 'instagram-feed');
			case 'divi':
				return __('Divi module', 'instagram-feed');
			case 'widget':
				return __('Widget', 'instagram-feed');
			default:
				return __('Shortcode', 'instagram-feed');
		}
	}

	/**
	 * Render the screen.
	 */
	public function render_page()
	{
		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_die(esc_html__('You do not have permission to do this.', 'instagram-feed'), '', array('response' => 403));
		}

		$scan = self::scan();
		$missing = array();
		$no_feed = array();
		foreach ($scan['items'] as $item) {
			if ('missing_feed' === $item['reason']) {
				$missing[] = $item;
			} else {
				$no_feed[] = $item;
			}
		}

		$enabled = self::is_enabled();
		$result = isset($_GET['sbi_legacy_result']) && is_string($_GET['sbi_legacy_result']) ? sanitize_key($_GET['sbi_legacy_result']) : '';
		$existing = self::existing_feed_ids();
		sort($existing);
		?>
		<div class="wrap">
			<h1><?php esc_html_e('Legacy Feeds', 'instagram-feed'); ?></h1>

			<?php if ('off' === $result) : ?>
				<div class="notice notice-success"><p><?php esc_html_e('Legacy feeds are turned off. You can turn them back on from this page.', 'instagram-feed'); ?></p></div>
			<?php elseif ('on' === $result) : ?>
				<div class="notice notice-success"><p><?php esc_html_e('Legacy feeds are turned back on.', 'instagram-feed'); ?></p></div>
			<?php endif; ?>

			<p>
				<?php
				echo $enabled
					? esc_html__('Legacy feeds are on. A shortcode with no feed number shows the feed settings from before version 6.', 'instagram-feed')
					: esc_html__('Legacy feeds are off. A shortcode with no feed number shows your first feed.', 'instagram-feed');
				?>
			</p>

			<h2><?php esc_html_e('Pages that use a feed that does not exist or has no feed ID', 'instagram-feed'); ?></h2>
			<?php self::render_truncation_note(
				$scan['missing_truncated'],
				/* translators: %d: the most items the list holds */
				__('There are more of these than the list shows: it holds the first %d.', 'instagram-feed'),
				self::MISSING_LIMIT
			); ?>
			<?php $this->render_items($missing, true, $existing); ?>

			<?php if ($enabled) : ?>
				<h2><?php esc_html_e('What turning off legacy feeds would change', 'instagram-feed'); ?></h2>
				<p><?php esc_html_e('These show the legacy feed today because they have no feed number. Once legacy feeds are off, the last column says what each one shows.', 'instagram-feed'); ?></p>
				<?php self::render_truncation_note(
					$scan['no_feed_truncated'],
					/* translators: %d: the most items the list holds */
					__('There are more of these than the list shows: it holds the first %d.', 'instagram-feed'),
					self::SCAN_LIMIT
				); ?>
				<?php $this->render_items($no_feed, false, $existing); ?>

				<ul class="ul-disc">
					<li>
						<?php
						printf(
							/* translators: %d: number of cache rows */
							esc_html(_n('%d legacy cache row would be deleted.', '%d legacy cache rows would be deleted.', self::count_legacy_cache_rows(), 'instagram-feed')),
							(int)self::count_legacy_cache_rows()
						);
						?>
					</li>
					<li>
						<?php
						printf(
							/* translators: %d: number of feeds */
							esc_html(_n('%d legacy feed would be removed from the stale feed alert.', '%d legacy feeds would be removed from the stale feed alert.', count(self::legacy_stale_entries()), 'instagram-feed')),
							(int)count(self::legacy_stale_entries())
						);
						?>
					</li>
					<li><?php esc_html_e('The Legacy Feeds row would no longer show on the All Feeds page.', 'instagram-feed'); ?></li>
					<li><?php esc_html_e('Your legacy feed settings are kept, so you can turn legacy feeds back on.', 'instagram-feed'); ?></li>
				</ul>

				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_TURN_OFF); ?>">
					<?php wp_nonce_field(self::ACTION_TURN_OFF); ?>
					<?php submit_button(__('Turn off legacy feeds', 'instagram-feed'), 'primary', 'submit', false); ?>
					<a class="button" href="<?php echo esc_url(admin_url('admin.php?page=sbi-feed-builder')); ?>"><?php esc_html_e('Cancel', 'instagram-feed'); ?></a>
				</form>
			<?php elseif (self::was_turned_off()) : ?>
				<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION_TURN_ON); ?>">
					<?php wp_nonce_field(self::ACTION_TURN_ON); ?>
					<?php submit_button(__('Turn legacy feeds back on', 'instagram-feed'), 'secondary', 'submit', false); ?>
				</form>
			<?php endif; ?>

			<p class="description"><?php self::render_footnote($scan); ?></p>
			<?php self::render_unread($scan); ?>
		</div>
		<?php
	}

	/**
	 * Print the footnote under the lists: what each list covers, and any limit the scan reached.
	 *
	 * @param array $scan The scan() result.
	 */
	private static function render_footnote(array $scan)
	{
		echo esc_html(
			sprintf(
				/* translators: 1: most items listed with a missing or empty feed ID, 2: most items listed with no feed number, 3: most posts and Elementor pages read */
				__('Each list is built from the first %3$d matching posts and pages, the first %3$d Elementor pages, and the widgets. It shows up to %1$d items with a feed ID that does not exist or is empty, and up to %2$d items with no feed number. Shortcodes in theme template files are not listed.', 'instagram-feed'),
				self::MISSING_LIMIT,
				self::SCAN_LIMIT,
				self::SCAN_LIMIT
			)
		);
		if ($scan['rows_truncated']) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %d: most posts and Elementor pages read */
					__('More posts or Elementor pages matched than the %d that were read, so either list can be missing items.', 'instagram-feed'),
					self::SCAN_LIMIT
				)
			);
		}
		if ($scan['bytes_truncated']) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %d: most megabytes read of post content, and of Elementor data */
					__('The scan reads up to %1$d MB of post content and %1$d MB of Elementor data. This site has more, so either list can be missing items.', 'instagram-feed'),
					(int)(self::SCAN_BYTES / 1048576)
				)
			);
		}
		if (!empty($scan['large_truncated'])) {
			echo ' ' . esc_html__(
				'Some shortcodes, blocks or Elementor pages are too large to read, so either list can be missing items.',
				'instagram-feed'
			);
		}
	}

	/**
	 * Print the pages and widgets the scan did not read, so the owner can check them by hand.
	 *
	 * @param array $scan The scan() result.
	 */
	private static function render_unread(array $scan)
	{
		if (empty($scan['unread'])) {
			return;
		}
		?>
		<h2><?php esc_html_e('Pages and widgets that were not fully read', 'instagram-feed'); ?></h2>
		<p><?php esc_html_e('Either list can be missing what these hold. Check them by hand.', 'instagram-feed'); ?></p>
		<?php self::render_truncation_note(
			!empty($scan['unread_truncated']),
			/* translators: %d: the most items the list holds */
			__('There are more of these than the list shows: it holds the first %d.', 'instagram-feed'),
			self::UNREAD_LIMIT
		); ?>
		<table class="widefat striped">
			<thead>
			<tr>
				<th><?php esc_html_e('Page', 'instagram-feed'); ?></th>
				<th><?php esc_html_e('Why it was not read', 'instagram-feed'); ?></th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ($scan['unread'] as $item) : ?>
				<tr>
					<td>
						<?php if (!empty($item['edit_url'])) : ?>
							<a href="<?php echo esc_url($item['edit_url']); ?>"><?php echo esc_html($item['title']); ?></a>
						<?php else : ?>
							<?php echo esc_html($item['title']); ?>
						<?php endif; ?>
					</td>
					<td>
						<?php
						if ('partial' === $item['why']) {
							esc_html_e('Partly read: part of it is too large to read', 'instagram-feed');
						} elseif ('large' === $item['why']) {
							esc_html_e('Too large to read', 'instagram-feed');
						} else {
							echo esc_html(
								sprintf(
									/* translators: %d: most megabytes the scan reads of post content, and of Elementor data */
									__('After the first %d MB, which is all the scan reads', 'instagram-feed'),
									(int)(self::SCAN_BYTES / 1048576)
								)
							);
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Print the note that says a list was cut.
	 *
	 * @param bool   $truncated Whether the list was cut.
	 * @param string $text      The translated text, with one %d for the limit.
	 * @param int    $limit     The limit.
	 */
	private static function render_truncation_note($truncated, $text, $limit)
	{
		if ($truncated) {
			echo '<p><strong>' . esc_html(sprintf($text, $limit)) . '</strong></p>';
		}
	}

	/**
	 * Whether the legacy block shows the first feed when its shortcode has no feed= and legacy is off.
	 *
	 * Only Pro's block does that (`SB_Instagram_Blocks::get_feed_html()`); the free plugin's block
	 * passes the shortcode on, so the plugin's default of feed 1 applies.
	 *
	 * @return bool
	 */
	public static function legacy_block_uses_first_feed()
	{
		return function_exists('sbi_builder_pro');
	}

	/**
	 * What an item with no feed number shows once legacy feeds are off.
	 *
	 * The first feed of a Pro legacy block is taken to be the lowest ID: `SBI_Db::feeds_query()` has
	 * no ORDER BY, and InnoDB returns rows in primary-key order.
	 *
	 * @param array $item     A finding.
	 * @param int[] $existing IDs of the feeds that exist.
	 *
	 * @return string
	 */
	public static function after_turn_off_text(array $item, array $existing)
	{
		if (!empty($item['legacy_feed'])) {
			// feed=legacy skips the default of feed 1 in both editions, so no feed is built.
			return __('Shows no feed: legacy feeds are off', 'instagram-feed');
		}

		if (!empty($item['block_without_feed']) && self::legacy_block_uses_first_feed()) {
			if (empty($existing)) {
				return __('Shows nothing: there are no feeds', 'instagram-feed');
			}
			/* translators: %d: feed ID */
			return sprintf(__('Shows feed %d, the first feed', 'instagram-feed'), min($existing));
		}

		if (in_array(1, $existing, true)) {
			return __('Shows feed 1', 'instagram-feed');
		}

		return __('Shows an error to admins: feed 1 does not exist', 'instagram-feed');
	}

	/**
	 * Render a table of findings.
	 *
	 * @param array[] $items        Findings.
	 * @param bool    $show_feed_id Whether to show the missing feed ID column.
	 * @param int[]   $existing     IDs of the feeds that exist.
	 */
	private function render_items(array $items, $show_feed_id, array $existing)
	{
		if (empty($items)) {
			echo '<p>' . esc_html__('None found.', 'instagram-feed') . '</p>';
			return;
		}
		?>
		<table class="widefat striped">
			<thead>
			<tr>
				<th><?php esc_html_e('Page', 'instagram-feed'); ?></th>
				<th><?php esc_html_e('Used as', 'instagram-feed'); ?></th>
				<th>
					<?php
					echo $show_feed_id
						? esc_html__('Feed ID that does not exist', 'instagram-feed')
						: esc_html__('After turning off', 'instagram-feed');
					?>
				</th>
			</tr>
			</thead>
			<tbody>
			<?php foreach ($items as $item) : ?>
				<tr>
					<td>
						<?php if (!empty($item['edit_url'])) : ?>
							<a href="<?php echo esc_url($item['edit_url']); ?>"><?php echo esc_html($item['title']); ?></a>
						<?php else : ?>
							<?php echo esc_html($item['title']); ?>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html(self::kind_label($item['kind'])); ?></td>
					<td>
						<?php
						if ($show_feed_id) {
							if (!empty($item['empty'])) {
								esc_html_e('No feed ID (feed= with nothing after it)', 'instagram-feed');
							} else {
								echo esc_html($item['feed_id'] > 0 ? (string)$item['feed_id'] : $item['feed_label']);
							}
						} else {
							echo esc_html(self::after_turn_off_text($item, $existing));
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
