<?php
/**
 * SMASH-2944: plan popup shown on Next in setup step 2 when a Pro switch is on.
 * Same markup and classes as the extensions upsell popup (sections/popup/extensions-popup.php).
 */
?>
<div class="sbi-fb-extensions-pp-ctn sb-fs-boss sbi-fb-center-boss sbi-onboarding-pro-pp"
	 role="dialog" aria-modal="true" aria-labelledby="sbi-onboarding-pro-pp-title"
	 v-if="onboardingProPopup && onboardingProOffer()"
	 @click.self="onboardingProPopup = false">
	<div class="sbi-fb-extensions-popup sbi-fb-popup-inside">

		<button class="sbi-fb-popup-cls" @click.prevent.default="onboardingProPopup = false" aria-label="<?php esc_attr_e( 'Close', 'instagram-feed' ); ?>">
			<svg viewBox="0 0 14 14" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
				<path d="M1 1L13 13M1 13L13 1" stroke="#696D80" stroke-width="2" stroke-linecap="round"/>
			</svg>
		</button>

		<div class="sbi-fb-extpp-illustration">
			<img :src="onboardingProOffer().img" alt="">
		</div>

		<div class="sbi-fb-extpp-content">
			<div class="sbi-fb-extpp-title">
				<span class="sbi-fb-extpp-title-text" id="sbi-onboarding-pro-pp-title">{{onboardingProOffer().title}}</span>
			</div>
			<p class="sbi-fb-extpp-description">{{onboardingWizardStepContent['configure-features'].proPopup.discount}}</p>
		</div>

		<div class="sbi-fb-extpp-buttons sbi-onboarding-pro-pp-btns">
			<a class="sbi-fb-extpp-upgrade-btn" :href="onboardingProOffer().url" target="_blank" rel="noopener">
				<span>{{onboardingProOffer().upgrade}}</span>
				<svg viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
					<path d="M7.5 5L12.5 10L7.5 15" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
				</svg>
			</a>
			<button type="button" class="sbi-fb-extpp-demo-btn" @click.prevent.default="continueWithLite">{{onboardingWizardStepContent['configure-features'].proPopup.continue}}</button>
		</div>
	</div>
</div>
