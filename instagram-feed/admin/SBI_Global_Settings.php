<?php

/**
 * The Settings Page
 *
 * @since 6.0
 */

namespace InstagramFeed\Admin;

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

use DateTime;
use InstagramFeed\Builder\SBI_Db;
use InstagramFeed\Builder\SBI_Feed_Saver_Manager;
use InstagramFeed\Helpers\Util;
use InstagramFeed\SBI_HTTP_Request;
use InstagramFeed\SBI_Response;
use SB_Instagram_Cron_Updater;
use SB_Instagram_Feed_Locator;
use function json_decode;
use function stripslashes;

class SBI_Global_Settings
{
	/**
	 * Admin menu page slug.
	 *
	 * @since 6.0
	 *
	 * @var string
	 */
	const SLUG = 'sbi-settings';

	/**
	 * Initializing the class
	 *
	 * @since 6.0
	 */
	public function __construct()
	{
		$this->init();
	}

	/**
	 * Determining if the user is viewing the our page, if so, party on.
	 *
	 * @since 6.0
	 */
	public function init()
	{
		if (!is_admin()) {
			return;
		}

		// Opt in to the shared sb-common settings page. Runs on admin-ajax too, before admin_init.
		if (class_exists('\InstagramFeed\Vendor\Smashballoon\Framework\Packages\Settings\Takeover')) {
			\InstagramFeed\Vendor\Smashballoon\Framework\Packages\Settings\Takeover::claim('instagram');
		}

		add_action('admin_menu', [$this, 'register_menu']);
		add_action('in_admin_header', [$this, 'maybe_remove_admin_footer']);

		add_action('wp_ajax_sbi_activate_license', [$this, 'sbi_activate_license']);
		add_action('wp_ajax_sbi_deactivate_license', [$this, 'sbi_deactivate_license']);
		add_action('wp_ajax_sbi_test_connection', [$this, 'sbi_test_connection']);
		add_action('wp_ajax_sbi_recheck_connection', [$this, 'sbi_recheck_connection']);
		add_action('wp_ajax_sbi_import_settings_json', [$this, 'sbi_import_settings_json']);
		add_action('wp_ajax_sbi_export_settings_json', [$this, 'sbi_export_settings_json']);
		add_action('wp_ajax_sbi_clear_cache', [$this, 'sbi_clear_cache']);
		add_action('wp_ajax_sbi_clear_image_resize_cache', [$this, 'sbi_clear_image_resize_cache']);
		add_action('wp_ajax_sbi_clear_error_log', [$this, 'sbi_clear_error_log']);
		add_action('wp_ajax_sbi_retry_db', [$this, 'sbi_retry_db']);
		add_action('wp_ajax_sbi_dpa_reset', [$this, 'sbi_dpa_reset']);
	}

	/**
	 * SBI Get License Data from our license API
	 *
	 * @param string $license_key
	 * @param string $license_action
	 *
	 * @return void|array $sbi_license_data
	 * @since 6.0
	 */
	public function get_license_data($license_key, $license_action = 'check_license', $item_name = SBI_PLUGIN_NAME)
	{
		$sbi_api_params = array(
			'edd_action' => $license_action,
			'license' => $license_key,
			'item_name' => urlencode($item_name) // the name of our product in EDD
		);
		$url = add_query_arg($sbi_api_params, SBI_STORE_URL);
		$args = array(
			'timeout' => 60,
			'sslverify' => false
		);
		// Make the remote API request
		$request = SBI_HTTP_Request::request('GET', $url, $args);
		if (SBI_HTTP_Request::is_error($request)) {
			return;
		}
		$sbi_license_data = (array)SBI_HTTP_Request::data($request);
		return $sbi_license_data;
	}

	/**
	 * SBI Clear Cache
	 *
	 * @since 6.0
	 */
	public function sbi_clear_cache()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}

		$this->reset_caches_and_cron();

		$response = new SBI_Response(true, array(
			'cronNextCheck' => $this->get_cron_next_check()
		));
		$response->send();
	}

	/**
	 * Clear the feed caches and restart the cache cron, without sending a response.
	 *
	 * Shared by the Clear Cache AJAX handler and the Settings save, which sends
	 * its own response afterwards.
	 */
	private function reset_caches_and_cron()
	{
		// Get the updated cron schedule interval and time values
		$sbi_settings = get_option('sb_instagram_settings', array());

		$sbi_cache_cron_interval = $sbi_settings['sbi_cache_cron_interval'];
		$sbi_cache_cron_time = $sbi_settings['sbi_cache_cron_time'];
		$sbi_cache_cron_am_pm = $sbi_settings['sbi_cache_cron_am_pm'];

		// Clear the stored caches in the database
		$this->clear_stored_caches();

		delete_option('sbi_cron_report');
		SB_Instagram_Cron_Updater::start_cron_job($sbi_cache_cron_interval, $sbi_cache_cron_time, $sbi_cache_cron_am_pm);

		global $sb_instagram_posts_manager;
		$sb_instagram_posts_manager->add_action_log('Saved settings on the configure tab.');
		$sb_instagram_posts_manager->clear_api_request_delays();
	}

	/**
	 * Clear the stored caches from the database and from other caching plugins
	 *
	 * @since 6.0
	 */
	public function clear_stored_caches()
	{
		sbi_clear_all_feed_caches();
	}

	/**
	 * SBI Get cron next check time
	 *
	 * @return string $output
	 * @since 6.0
	 */
	public function get_cron_next_check()
	{
		$output = '';

		if (wp_next_scheduled('sbi_feed_update')) {
			$time_format = get_option('time_format');
			if (!$time_format) {
				$time_format = 'g:i a';
			}
			// Same labels as the Settings page interval select.
			$schedule = wp_get_schedule('sbi_feed_update');
			$labels = array(
				'sbi30mins'  => __('Every 30 minutes', 'instagram-feed'),
				'hourly'     => __('Every hour', 'instagram-feed'),
				'twicedaily' => __('Every 12 hours', 'instagram-feed'),
				'daily'      => __('Every 24 hours', 'instagram-feed'),
			);
			if (isset($labels[$schedule])) {
				$schedule = $labels[$schedule];
			}
			$sbi_next_cron_event = wp_next_scheduled('sbi_feed_update');
			$output = '<b>' . __('Next check', 'instagram-feed') . ': ' . date($time_format, $sbi_next_cron_event + sbi_get_utc_offset()) . ' (' . $schedule . ')</b> - ' . __('Note: Clicking "Clear All Caches" will reset this schedule.', 'instagram-feed');
		} else {
			$output = __('Nothing currently scheduled', 'instagram-feed');
		}

		return $output;
	}

	/**
	 * SBI Activate License Key
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_activate_license()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}
		// do the form validation to check if license_key is not empty
		if (empty($_POST['license_key'])) {
			$response = new SBI_Response(false, array(
				'message' => __('License key required!', 'instagram-feed'),
			));
			$response->send();
		}
		$license_key = sanitize_key($_POST['license_key']);
		// make the remote api call and get license data
		$sbi_license_data = $this->get_license_data($license_key, 'activate_license', SBI_PLUGIN_NAME);

		// update the license data
		if (!empty($sbi_license_data)) {
			update_option('sbi_license_data', $sbi_license_data);
		}
		// update the licnese key only when the license status is activated
		update_option('sbi_license_key', $license_key);
		// update the license status
		update_option('sbi_license_status', isset($sbi_license_data['license']) ? $sbi_license_data['license'] : null);

		// Check if there is any error in the license key then handle it
		$sbi_license_data = $this->get_license_error_message($sbi_license_data);

		// Send ajax response back to client end
		$data = array(
			'licenseStatus' => isset($sbi_license_data['license']) ? $sbi_license_data['license'] : null,
			'licenseData' => $sbi_license_data
		);
		$response = new SBI_Response(true, $data);
		$response->send();
	}

	/**
	 * Get license error message depending on license status
	 *
	 * @param array $sbi_license_data
	 *
	 * @return array $sbi_license_data
	 * @since 6.0
	 */
	public function get_license_error_message($sbi_license_data)
	{
		global $sbi_download_id;

		$license_key = null;
		if (get_option('sbi_license_key')) {
			$license_key = sanitize_key(get_option('sbi_license_key'));
		}

		$upgrade_url = sprintf('https://smashballoon.com/instagram-feed/instagram-lite-upgrade/?license_key=%s&upgrade=true&utm_campaign=instagram-free&utm_source=settings&utm_medium=upgrade-license', $license_key);
		$renew_url = sprintf('https://smashballoon.com/checkout/?license_key=%s&download_id=%s&utm_campaign=instagram-free&utm_source=settings&utm_medium=upgrade-license&utm_content=renew-license', $license_key, sanitize_key($sbi_download_id));
		$learn_more_url = 'https://smashballoon.com/doc/my-license-key-wont-activate/?utm_campaign=instagram-free&utm_source=settings&utm_medium=license&utm_content=learn-more';

		// Check if the license key reached max site installations
		if (isset($sbi_license_data['error']) && 'no_activations_left' === $sbi_license_data['error']) {
			// The store answers license_limit; stock EDD answers max_sites.
			$site_count = isset($sbi_license_data['site_count']) ? absint($sbi_license_data['site_count']) : 0;
			$max_sites = isset($sbi_license_data['license_limit']) ? absint($sbi_license_data['license_limit']) : 0;
			if (isset($sbi_license_data['max_sites'])) {
				$max_sites = absint($sbi_license_data['max_sites']);
			}
			$sbi_license_data['errorMsg'] = sprintf(__('You have reached the maximum number of sites available in your plan %s', 'instagram-feed'), '(' . $site_count . '/' . $max_sites . ')');
			$sbi_license_data['errorMsg'] .= ' ' . sprintf(__('%sLearn more about%s it or %supgrade your plan%s', 'instagram-feed'), '<a href="' . esc_url($learn_more_url) . '" target="_blank" rel="noopener">', '</a>', '<a href="' . esc_url($upgrade_url) . '" rel="noopener" target="_blank">', '</a>');
		}
		// Check if the license key has expired
		if (
			(isset($sbi_license_data['license']) && 'expired' === $sbi_license_data['license']) ||
			(isset($sbi_license_data['error']) && 'expired' === $sbi_license_data['error'])
		) {
			$sbi_license_data['error'] = true;
			$expired_date = new DateTime($sbi_license_data['expires']);
			$expired_date = $expired_date->format('F d, Y');
			$sbi_license_data['errorMsg'] = sprintf(
				'%s %s. %s <a href="%s" target="_blank">%s</a>',
				__('The license expired on ', 'instagram-feed'),
				$expired_date,
				__('Please renew it and try again.', 'instagram-feed'),
				$renew_url,
				__('Renew', 'instagram-feed')
			);
		}
		return $sbi_license_data;
	}

	/**
	 * SBI Deactivate License Key
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_deactivate_license()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}
		$license_key = sanitize_key(trim(get_option('sbi_license_key', '')));
		$sbi_license_data = $this->get_license_data($license_key, 'deactivate_license', SBI_PLUGIN_NAME);
		// update the license data
		if (!empty($sbi_license_data)) {
			update_option('sbi_license_data', $sbi_license_data);
		}
		if (!isset($sbi_license_data['success']) || !$sbi_license_data['success']) {
			$response = new SBI_Response(false, array());
			$response->send();
		}
		// remove the license keys and update license key status
		if (isset($sbi_license_data['license']) && $sbi_license_data['license'] == 'deactivated') {
			update_option('sbi_license_status', 'inactive');
			$data = array(
				'licenseStatus' => 'inactive'
			);
			$response = new SBI_Response(true, $data);
			$response->send();
		}
	}

	/**
	 * SBI Test Connection
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_test_connection()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}
		$license_key = sanitize_key(get_option('sbi_license_key', ''));
		$sbi_api_params = array(
			'edd_action' => 'check_license',
			'license' => $license_key,
			'item_name' => urlencode(SBI_PLUGIN_NAME) // the name of our product in EDD
		);
		$url = add_query_arg($sbi_api_params, SBI_STORE_URL);
		$args = array(
			'timeout' => 60,
			'sslverify' => false
		);
		// Make the remote API request
		$request = SBI_HTTP_Request::request('GET', $url, $args);
		if (SBI_HTTP_Request::is_error($request)) {
			$message = '';
			foreach ($request->errors as $key => $error) {
				$message .= esc_html($key) . ' - ' . esc_html($error[0]);
			}
			$response = new SBI_Response(false, array(
				'hasError' => true,
				'error' => $message
			));
			$response->send();
		}

		$response = new SBI_Response(true, array(
			'hasError' => false
		));
		$response->send();
	}

	/**
	 * SBI Re-Check License
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_recheck_connection()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}
		// Do the form validation
		$license_key = isset($_POST['license_key']) ? sanitize_key($_POST['license_key']) : '';
		$item_name = isset($_POST['item_name']) ? sanitize_text_field($_POST['item_name']) : '';
		$option_name = isset($_POST['option_name']) ? sanitize_text_field($_POST['option_name']) : '';
		if (empty($license_key) || empty($item_name)) {
			$response = new SBI_Response(false, array());
			$response->send();
		}

		// make the remote license check API call
		$sbi_license_data = $this->get_license_data($license_key, 'check_license', $item_name);

		// update options data
		$license_changed = $this->update_recheck_license_data($sbi_license_data, $item_name, $option_name);

		// send AJAX response back
		$response = new SBI_Response(true, array(
			'license' => isset($sbi_license_data['license']) ? $sbi_license_data['license'] : null,
			'licenseChanged' => $license_changed
		));
		$response->send();
	}

	/**
	 * Update License Data
	 *
	 * @param array  $license_data
	 * @param string $item_name
	 * @param string $option_name
	 *
	 * @return bool $license_changed
	 * @since 6.0
	 */
	public function update_recheck_license_data($license_data, $item_name, $option_name)
	{
		$license_changed = false;
		// if we are updating plugin's license data
		if (SBI_PLUGIN_NAME == $item_name) {
			// compare the old stored license status with new license status
			if (get_option('sbi_license_status') != (isset($license_data['license']) ? $license_data['license'] : null)) {
				$license_changed = true;
			}
			update_option('sbi_license_data', $license_data);
			update_option('sbi_license_status', (isset($license_data['license']) ? $license_data['license'] : null));
		}

		// If we are updating extensions license data
		if (SBI_PLUGIN_NAME != $item_name) {
			// compare the old stored license status with new license status
			if (get_option('sbi_license_status_' . $option_name) != (isset($license_data['license']) ? $license_data['license'] : null)) {
				$license_changed = true;
			}
			update_option('sbi_license_status_' . $option_name, (isset($license_data['license']) ? $license_data['license'] : null));
		}
		// if we are updating extensions license data and it's not valid
		// then remote the extensions license status
		if (SBI_PLUGIN_NAME != $item_name && 'valid' != (isset($license_data['license']) ? $license_data['license'] : null)) {
			delete_option('sbi_license_status_' . $option_name);
		}

		return $license_changed;
	}

	/**
	 * SBI Import Feed Settings JSON
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_import_settings_json()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}

		$filename = $_FILES['file']['name'];
		$ext = pathinfo($filename, PATHINFO_EXTENSION);
		if ('json' !== $ext) {
			$response = new SBI_Response(false, []);
			$response->send();
		}
		$imported_settings = file_get_contents($_FILES["file"]["tmp_name"]);
		// check if the file is empty
		if (empty($imported_settings)) {
			$response = new SBI_Response(false, []);
			$response->send();
		}
		$feed_return = SBI_Feed_Saver_Manager::import_feed($imported_settings);
		// check if there's error while importing
		if (!$feed_return['success']) {
			$response = new SBI_Response(false, ['message' => $feed_return['message']]); // the shared settings page shows data.message
			$response->send();
		}
		// Once new feed has imported lets export all the feeds to update in front end
		$exported_feeds = SBI_Db::feeds_query();
		$feeds = array();
		foreach ($exported_feeds as $feed_id => $feed) {
			$feeds[] = array(
				'id' => $feed['id'],
				'name' => $feed['feed_name']
			);
		}

		$response = new SBI_Response(true, array(
			'feeds' => $feeds
		));
		$response->send();
	}

	/**
	 * SBI Export Feed Settings JSON
	 *
	 * @return void
	 * @since 6.0
	 */
	public function sbi_export_settings_json()
	{
		if (!check_ajax_referer('sbi-admin', 'nonce', false)) {
			wp_send_json_error();
		}

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error(); // This auto-dies.
		}

		if (!isset($_GET['feed_id'])) {
			return;
		}
		$feed_id = filter_var($_GET['feed_id'], FILTER_SANITIZE_NUMBER_INT);
		$feed = SBI_Feed_Saver_Manager::get_export_json($feed_id);
		$feed_info = SBI_Db::feeds_query(array('id' => $feed_id));
		$feed_name = strtolower($feed_info[0]['feed_name']);
		$filename = sanitize_file_name('sbi-feed-' . $feed_name . '.json');
		header('Content-type: application/json');
		header('Content-disposition: attachment; filename = "' . $filename . '";');
		echo $feed; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	/**
	 * SBI Clear Image Resize Cache
	 *
	 * @since 6.0
	 */
	public function sbi_clear_image_resize_cache()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}

		global $sb_instagram_posts_manager;
		$sb_instagram_posts_manager->delete_all_sbi_instagram_posts();
		delete_option('sbi_top_api_calls');

		$sb_instagram_posts_manager->add_action_log('Reset resizing tables.');
		$this->clear_stored_caches();

		$response = new SBI_Response(true, []);
		$response->send();
	}

	/**
	 * SBI CLear Error Log
	 *
	 * @since 6.0
	 */
	public function sbi_clear_error_log()
	{
		// Security Checks
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}

		global $sb_instagram_posts_manager;
		$sb_instagram_posts_manager->remove_all_errors();

		global $sbi_notices;
		$sbi_notices->remove_notice('critical_error');
		$sbi_notices->remove_notice('database_error');

		$user_id = get_current_user_id();
		update_user_meta($user_id, 'sbi_ignore_new_user_sale_notice', 'always');
		update_user_meta($user_id, 'sb_notice_discount_dismissed', true);
		$sbi_notices->remove_notice('discount');

		$sbi_statuses_option = get_option('sbi_statuses', array());
		update_option('sbi_rating_notice', 'dismissed', false);
		$sbi_statuses_option['rating_notice_dismissed'] = sbi_get_current_time();
		update_option('sbi_statuses', $sbi_statuses_option, false);

		// remove the rating notice step 1 and step 2 from global notices
		$sbi_notices->remove_notice('review_step_1');
		$sbi_notices->remove_notice('review_step_2');
		$sbi_notices->remove_notice('review_step_1_all_pages');
		$sbi_notices->remove_notice('review_step_2_all_pages');

		wp_send_json_success();
	}

	/**
	 * SBI CLear Error Log
	 *
	 * @since 6.0
	 */
	public function sbi_retry_db()
	{
		// Security Checks
		check_ajax_referer('sbi_nonce', 'sbi_nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}
		sbi_create_database_table();
		SB_Instagram_Feed_Locator::create_table();
		SBI_Db::create_tables();

		global $wpdb;
		$table_name = $wpdb->prefix . SBI_INSTAGRAM_POSTS_TYPE;

		if ($wpdb->get_var("show tables like '$table_name'") !== $table_name) {
			wp_send_json_error(array('message' => '<div style="margin-top: 10px;">' . esc_html__('Unsuccessful. Try visiting our website.', 'instagram-feed') . '</div>'));
		}

		global $sbi_notices;
		global $sb_instagram_posts_manager;

		$sbi_notices->remove_notice('database_create');
		$sbi_notices->remove_notice('database_error');
		$sb_instagram_posts_manager->remove_error('database_error');

		wp_send_json_success(array('message' => '<div style="margin-top: 10px;">' . esc_html__('Success! Try creating a feed and connecting a source.', 'instagram-feed') . '</div>'));
	}

	/**
	 * SBI Clear Image Resize Cache
	 *
	 * @since 6.0
	 */
	public function sbi_dpa_reset()
	{
		check_ajax_referer('sbi-admin', 'nonce');

		if (!sbi_current_user_can('manage_instagram_feed_options')) {
			wp_send_json_error();
		}

		sbi_delete_all_platform_data();

		$this->clear_stored_caches();

		$response = new SBI_Response(true, []);
		$response->send();
	}

	/**
	 * Conditionally remove admin footer on plugin pages only.
	 *
	 * @since 6.11
	 */
	public function maybe_remove_admin_footer()
	{
		if (Util::isIFPage()) {
			add_filter('admin_footer_text', [$this, 'remove_admin_footer_text']);
			add_filter('update_footer', [$this, 'remove_admin_footer_text'], 11);
		}
	}

	/**
	 * Remove admin footer message
	 *
	 * @return string
	 * @since 6.0
	 */
	public function remove_admin_footer_text()
	{
		return '';
	}

	/**
	 * Register Menu.
	 *
	 * @since 6.0
	 */
	public function register_menu()
	{

		$cap = current_user_can('manage_custom_instagram_feed_options') ? 'manage_custom_instagram_feed_options' : 'manage_options';
		$cap = apply_filters('sbi_settings_pages_capability', $cap);

		global $sb_instagram_posts_manager;
		$notice = '';
		if ($sb_instagram_posts_manager->are_critical_errors()) {
			$notice = ' <span class="update-plugins sbi-error-alert sbi-notice-alert"><span>!</span></span>';
		}

		// The shared settings page (sb-common Takeover) replaces this callback; it only renders if that did not happen.
		add_submenu_page(
			'sb-instagram-feed',
			__('Settings', 'instagram-feed'),
			__('Settings', 'instagram-feed') . ' ' . $notice,
			$cap,
			'sbi-settings',
			[$this, 'render_settings_unavailable'],
			1
		);
	}

	/**
	 * Fallback body for the Settings page when the shared sb-common page did not take it over.
	 *
	 * @return void
	 */
	public function render_settings_unavailable()
	{
		echo '<div class="wrap"><h1>' . esc_html__('Settings', 'instagram-feed') . '</h1><div class="notice notice-error inline"><p>' . esc_html__('The Settings page could not be loaded. Please update Instagram Feed and any other Smash Balloon plugins, or contact support.', 'instagram-feed') . ' <a href="' . esc_url('https://smashballoon.com/instagram-feed/support/?utm_campaign=instagram-free&utm_source=settings&utm_medium=support') . '" target="_blank" rel="noopener">' . esc_html__('Get support', 'instagram-feed') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'instagram-feed') . '</span></a></p></div></div>';
	}

}
