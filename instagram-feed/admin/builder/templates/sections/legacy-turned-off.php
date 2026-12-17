<?php if (\InstagramFeed\Admin\SBI_Legacy_Feeds::was_turned_off()) : ?>
<p class="sbi-fb-fs sb-caption sb-lighter"
	v-if="(feedsList == null || feedsList.length == 0 ) && (legacyFeedsList == null || legacyFeedsList.length == 0)">
	<?php esc_html_e('Legacy feeds are turned off.', 'instagram-feed'); ?>
	<a href="<?php echo esc_url(admin_url('admin.php?page=sbi-legacy-feeds')); ?>">
		<?php esc_html_e('Turn them back on', 'instagram-feed'); ?>
	</a>
</p>
<?php endif; ?>
