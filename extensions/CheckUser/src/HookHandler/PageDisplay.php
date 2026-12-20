<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\HookHandler;

use GlobalPreferences\GlobalPreferencesFactory;
use MediaWiki\Config\Config;
use MediaWiki\Extension\CheckUser\Services\CheckUserIPRevealManager;
use MediaWiki\Extension\CheckUser\Services\CheckUserPermissionManager;
use MediaWiki\Extension\CheckUser\Services\UserInfoCardButtonRenderer;
use MediaWiki\Extension\CheckUser\SuggestedInvestigations\Instrumentation\ISuggestedInvestigationsInstrumentationClient;
use MediaWiki\IPInfo\HookHandler\AbstractPreferencesHandler;
use MediaWiki\Output\Hook\BeforePageDisplayHook;
use MediaWiki\Output\Hook\OutputPageParserOutputHook;
use MediaWiki\Output\OutputPage;
use MediaWiki\Preferences\PreferencesFactory;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Skin\Skin;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityUtils;
use Psr\Log\LoggerInterface;

class PageDisplay implements BeforePageDisplayHook, OutputPageParserOutputHook {

	/**
	 * Allows for re-use of this value across hooks in case two features independently need it
	 */
	private ?bool $canViewSuggestedInvestigations = null;

	/**
	 * Names of the users for whom the UserInfoCard has already been enabled on the output.
	 *
	 * @var list<string>
	 */
	private array $userInfoCardTargetsHandled = [];

	public function __construct(
		private readonly Config $config,
		private readonly CheckUserPermissionManager $checkUserPermissionManager,
		private readonly CheckUserIPRevealManager $checkUserIPRevealManager,
		private readonly TempUserConfig $tempUserConfig,
		private readonly UserOptionsLookup $userOptionsLookup,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly UserIdentityUtils $userIdentityUtils,
		private readonly PreferencesFactory $preferencesFactory,
		private readonly ISuggestedInvestigationsInstrumentationClient $siInstrumentationClient,
		private readonly LoggerInterface $checkUserLogger,
		private readonly UserInfoCardButtonRenderer $uicButtonRenderer,
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function onBeforePageDisplay( $out, $skin ): void {
		$this->loadIPInfoGlobalContributionsLink( $out, $skin );
		$this->addUserInfoCardConfigVars( $out );
		$this->addUserInfoCardForInterfaceMessages( $out );
		$this->addTemporaryAccountsOnboardingDialog( $out );
		$this->addIPRevealButtons( $out );
		$this->instrumentSuggestedInvestigations( $out );
		$this->addSuggestedInvestigationsFeatures( $out );
	}

	private function addSuggestedInvestigationsFeatures( OutputPage $out ): void {
		// Add SI case heads-up to Special:Block
		$title = $out->getTitle();
		if ( !$title->isSpecial( 'Block' ) ) {
			return;
		}
		$siEnabled = $this->config->get( 'CheckUserSuggestedInvestigationsEnabled' );
		if ( !is_bool( $this->canViewSuggestedInvestigations ) ) {
			$this->canViewSuggestedInvestigations = $siEnabled &&
				$out->getAuthority()->isAllowed( 'checkuser-suggested-investigations' );
		}

		if ( $siEnabled && $this->canViewSuggestedInvestigations ) {
			$out->addJsConfigVars( [
				'wgCheckUserSuggestedInvestigationsEnabled' => $siEnabled,
				'wgCheckUserCanViewSuggestedInvestigations' => $this->canViewSuggestedInvestigations,
			] );
			$out->addModules( 'ext.checkUser.suggestedInvestigations' );
		}
	}

	/**
	 * Add IP reveal buttons to certain pages if the user has the necessary permissions.
	 *
	 * @param OutputPage $out
	 * @return void
	 */
	private function addIPRevealButtons( OutputPage $out ) {
		if ( !$this->checkUserIPRevealManager->shouldAddIPRevealButtons( $out ) ) {
			return;
		}

		$permStatus = $this->checkUserPermissionManager->canAccessTemporaryAccountIPAddresses(
			$out->getAuthority()
		);

		// Config needed for a js features on Special:Block
		$title = $out->getTitle();
		if ( $title->isSpecial( 'Block' ) ) {
			$out->addJsConfigVars( [
				'wgCUDMaxAge' => $this->config->get( 'CUDMaxAge' ),
				'wgTemporaryAccountIPRevealAllowed' => $permStatus->isGood(),
			] );
		}

		$out->addModules( 'ext.checkUser.tempAccounts' );
		$out->addModuleStyles( 'ext.checkUser.styles' );

		$out->addJSConfigVars( [
			'wgCheckUserAbuseFilterExtensionLoaded' =>
				$this->extensionRegistry->isLoaded( 'Abuse Filter' ),
			'wgCheckUserIsPerformerBlocked' => $permStatus->getBlock() !== null,
			'wgCheckUserTemporaryAccountMaxAge' => $this->config->get( 'CheckUserTemporaryAccountMaxAge' ),
			// Unconditionally set to true as CheckUserIPRevealManager already checked
			// the user's access to this tool. This config is needed for client-side code
			// to decide whether to add the buttons (T399994)
			'wgCheckUserTemporaryAccountIPRevealAllowed' => true,
			'wgCheckUserSpecialPagesWithoutIPRevealButtons' =>
				$this->config->get( 'CheckUserSpecialPagesWithoutIPRevealButtons' ),
			'wgCheckUserContribsPageLocalName' => SpecialPage::getTitleValueFor( 'Contributions' )->getText(),
		] );
	}

	/**
	 * Export JS config variables for UserInfoCard to determine permissions.
	 *
	 * @param OutputPage $out
	 * @return void
	 */
	private function addUserInfoCardConfigVars( OutputPage $out ) {
		if ( !$this->uicButtonRenderer->isUicEnabledForUser( $out->getUser() ) ) {
			return;
		}

		$authority = $out->getAuthority();

		if ( !is_bool( $this->canViewSuggestedInvestigations ) ) {
			$this->canViewSuggestedInvestigations = $authority
				->isAllowed( 'checkuser-suggested-investigations' ) &&
				$this->config->get( 'CheckUserSuggestedInvestigationsEnabled' );
		}

		$isSitewideBlocked = (bool)$authority->getBlock()?->isSitewide();
		$out->addJsConfigVars( [
			'wgCUDMaxAge' => $this->config->get( 'CUDMaxAge' ),
			'wgCheckUserCanViewCheckUserLog' => $authority->isAllowed( 'checkuser-log' ) && !$isSitewideBlocked,
			'wgCheckUserCanBlock' =>
				$authority->isAllowed( 'block' ),
			'wgCheckUserCanPerformCheckUser' => $authority->isAllowed( 'checkuser' ) && !$isSitewideBlocked,
			'wgCheckUserCanAccessTemporaryAccountLog' =>
				$authority->isAllowed( 'checkuser-temporary-account-log' ),
			'wgCheckUserCanViewSuggestedInvestigations' =>
				$this->canViewSuggestedInvestigations,
		] );
	}

	/** @inheritDoc */
	public function onOutputPageParserOutput( $outputPage, $parserOutput ): void {
		$targets = $parserOutput->getExtensionData(
			ParserFunctionsHandler::TARGETS_EXTENSION_DATA_KEY
		);
		if ( !is_array( $targets ) || $targets === [] ) {
			return;
		}

		$this->enableUserInfoCardForTargets(
			$outputPage,
			array_map( 'strval', array_keys( $targets ) )
		);
	}

	/**
	 * Support {{#uic:}} in interface messages. They are outside the main ParserOutput, so we need to process
	 * them separately from the in-content buttons.
	 */
	private function addUserInfoCardForInterfaceMessages( OutputPage $out ): void {
		$targets = ParserFunctionsHandler::getRecordedUserInfoCardTargets();
		if ( $targets === [] ) {
			return;
		}

		// Every viewer needs the styles, not only the ones who enabled the card
		$out->addModuleStyles( 'ext.checkUser.styles' );
		$this->enableUserInfoCardForTargets( $out, $targets );

		// The list of cached targets is no longer needed
		ParserFunctionsHandler::clearRecordedUserInfoCardTargets();
	}

	/**
	 * Load what the UserInfoCard trigger buttons on the page need, if the viewer wants the card.
	 *
	 * Safe to call more than once per request: a page can be built from more than one parser
	 * output, and the same target can be reported by more than one caller.
	 *
	 * @param OutputPage $outputPage
	 * @param list<string> $targetNames Users for whom a button was rendered
	 */
	private function enableUserInfoCardForTargets( OutputPage $outputPage, array $targetNames ): void {
		$newTargets = array_values( array_diff( $targetNames, $this->userInfoCardTargetsHandled ) );
		if ( $newTargets === [] || !$this->uicButtonRenderer->isUicEnabledForUser( $outputPage->getUser() ) ) {
			return;
		}

		$this->uicButtonRenderer->addModules( $outputPage );
		if ( $this->userInfoCardTargetsHandled === [] ) {
			$outputPage->addBodyClasses( 'ext-checkuser-userinfocard-enabled' );
		}
		$this->userInfoCardTargetsHandled = array_merge( $this->userInfoCardTargetsHandled, $newTargets );

		// The icon baked into the parser output cannot reflect the uncacheable account status (e.g., is blocked),
		// as that changes without the page being reparsed. Tell the client which of this page's targets need
		// a custom icon, so that it can swap the icon at run time.
		// Non-custom icons are userAvatar and userTemporary, as they can be determined at parse time.
		$targetIcons = $this->uicButtonRenderer->getIconNamesForUsers(
			$newTargets,
			[ 'viewer' => $outputPage->getAuthority() ]
		);
		$targetIcons = array_filter(
			$targetIcons,
			static fn ( $icon ) => !in_array( $icon, [ 'userAvatar', 'userTemporary' ] )
		);
		if ( $targetIcons === [] ) {
			return;
		}

		// Add to whatever an earlier call already reported rather than replacing it.
		$customAccountIcons = $outputPage->getJsConfigVars()['wgCheckUserUserInfoCardCustomIcons'] ?? [];
		foreach ( $targetIcons as $targetName => $targetIcon ) {
			$customAccountIcons[$targetName] = $targetIcon;
		}
		$outputPage->addJsConfigVars( 'wgCheckUserUserInfoCardCustomIcons', $customAccountIcons );
	}

	/**
	 * Returns whether the given preference is enabled for the given user. If the GlobalPreferences extension
	 * is installed, then the global value of the preference is returned ignoring any local override.
	 *
	 * @param UserIdentity $user The user to get the preference value for
	 * @param string $preference The preference to check
	 * @return bool Whether the preference is enabled
	 */
	private function getGlobalPreferenceValue( UserIdentity $user, string $preference ): bool {
		if (
			$this->extensionRegistry->isLoaded( 'GlobalPreferences' ) &&
			$this->preferencesFactory instanceof GlobalPreferencesFactory
		) {
			// If GlobalPreferences is installed, then we want to use the value from
			// there over the local preference. This is because we will set the value globally
			// in the dialog if that is possible, so want to have it unchecked if locally
			// enabled but globally disabled.
			$globalPreferences = $this->preferencesFactory->getGlobalPreferencesValues( $user );
			if ( $globalPreferences !== false ) {
				return isset( $globalPreferences[$preference] ) &&
					$globalPreferences[$preference];
			}
		}
		return $this->userOptionsLookup->getBoolOption( $user, $preference );
	}

	/**
	 * Show the temporary accounts onboarding dialog if the user has never seen the dialog before,
	 * has permissions to reveal IPs (ignoring the preference check) and the user is
	 * viewing any of the history page, Special:Watchlist, or Special:RecentChanges.
	 * We show the dialog even if the acting user is blocked
	 *
	 * @return void
	 */
	private function addTemporaryAccountsOnboardingDialog( OutputPage $out ) {
		if ( !$this->tempUserConfig->isKnown() ) {
			return;
		}

		$action = $out->getRequest()->getVal( 'action' );
		$title = $out->getTitle();
		if (
			$action !== 'history' &&
			!$title->isSpecial( 'Watchlist' ) &&
			!$title->isSpecial( 'Recentchanges' )
		) {
			return;
		}

		if ( !$out->getAuthority()->isAllowedAny(
			'checkuser-temporary-account-no-preference',
			'checkuser-temporary-account'
		) ) {
			return;
		}

		$userHasSeenDialog = $this->userOptionsLookup->getBoolOption(
			$out->getUser(),
			Preferences::TEMPORARY_ACCOUNTS_ONBOARDING_DIALOG_SEEN
		);
		if ( !$userHasSeenDialog ) {
			$out->addHtml( '<div id="ext-checkuser-tempaccountsonboarding-app"></div>' );
			$out->addModules( 'ext.checkUser.tempAccountOnboarding' );
			$out->addModuleStyles( 'ext.checkUser.styles' );
			$out->addModuleStyles( 'ext.checkUser.images' );

			// Allow the dialog to hide the IPInfo step and/or IPInfo preference depending on the
			// rights of the user and if IPInfo is installed.
			$ipInfoLoaded = $this->extensionRegistry->isLoaded( 'IPInfo' );
			$out->addJsConfigVars( [
				'wgCheckUserIPInfoExtensionLoaded' => $ipInfoLoaded,
				'wgCheckUserUserHasIPInfoRight' => $ipInfoLoaded &&
					$out->getAuthority()->isAllowed( 'ipinfo' ),
				'wgCheckUserIPInfoPreferenceChecked' => $ipInfoLoaded &&
					$this->getGlobalPreferenceValue(
						$out->getUser(),
						AbstractPreferencesHandler::IPINFO_USE_AGREEMENT
					),
				'wgCheckUserIPRevealPreferenceGloballyChecked' => $this->getGlobalPreferenceValue(
					$out->getUser(),
					Preferences::ENABLE_IP_REVEAL
				),
				'wgCheckUserIPRevealPreferenceLocallyChecked' =>
					$this->userOptionsLookup->getBoolOption( $out->getUser(), Preferences::ENABLE_IP_REVEAL ),
				'wgCheckUserGlobalPreferencesExtensionLoaded' =>
					$this->extensionRegistry->isLoaded( 'GlobalPreferences' ),
				'wgCheckUserTemporaryAccountAutoRevealPossible' =>
					// A more permissive check than CheckUserPermissionManager::canAutoRevealIPAddresses
					// because user won't have necessarily enabled IP reveal for temporary accounts which is
					// a prereq for auto-reveal
					$this->extensionRegistry->isLoaded( 'GlobalPreferences' ) &&
					$out->getAuthority()->isAllowed( 'checkuser-temporary-account-auto-reveal' ),
				'wgCheckUserAutoRevealMaximumExpiry' =>
					$this->config->get( 'CheckUserAutoRevealMaximumExpiry' ),
			] );
		}
	}

	/**
	 * If IPInfo is enabled and the user has access to Special:GlobalContributions,
	 * enable the link to Special:GC on IPInfo's infobox widget on pages where it's loaded
	 *
	 * @param OutputPage $out
	 * @param Skin $skin
	 * @return void
	 */
	private function loadIPInfoGlobalContributionsLink( $out, $skin ): void {
		if ( !$this->extensionRegistry->isLoaded( 'IPInfo' ) ) {
			return;
		}

		// If no relevant user exists or is a registered account, return early since IPInfo only
		// supports IPs and temporary accounts
		$relevantUser = $skin->getRelevantUser();
		if ( !$relevantUser || $this->userIdentityUtils->isNamed( $relevantUser ) ) {
			return;
		}

		// If page isn't one of IPInfo's supported pages, return early
		$title = $out->getTitle();
		if (
			!$title->isSpecial( 'Contributions' ) &&
			!$title->isSpecial( 'DeletedContributions' ) &&
			!$title->isSpecial( 'IPContributions' )
		) {
			return;
		}

		// If user cannot access Special:GlobalContributions, return early
		if (
			!$this->checkUserPermissionManager->canAccessUserGlobalContributions(
				$out->getAuthority(),
				$relevantUser->getName()
			)->isGood()
		) {
			return;
		}

		// Relevant user is an IP or temporary account, page is one where IPInfo's infobox is
		// expected to load, and accessing user has permission to view Special:GlobalContributions.
		// Add module to load Special:GC link to IPInfo infobox.
		$out->addModules( 'ext.checkUser.ipInfo.hooks' );
	}

	/**
	 * Instrument SuggestedInvestigations' link_click event server-side to prevent client-side loss
	 */
	private function instrumentSuggestedInvestigations( OutputPage $out ): void {
		// Do nothing if SuggestedInvestigations is not enabled
		if ( !$this->config->get( 'CheckUserSuggestedInvestigationsEnabled' ) ) {
			return;
		}

		// Only instrument for users who can use SuggestedInvestigations, so the stream
		// cannot be forged by arbitrary requests to any page.
		if ( !$out->getAuthority()->isAllowed( 'checkuser-suggested-investigations' ) ) {
			return;
		}

		// Do nothing if a subtype isn't declared as there's nothing to instrument
		$request = $out->getRequest();
		$queryParams = $request->getQueryValues();
		$siSubtype = $queryParams[ 'si_subtype' ] ?? null;
		if ( !$siSubtype ) {
			return;
		}

		// Grab other context information
		$siActionSource = $queryParams[ 'si_actionsource' ] ?? null;
		$siTargetUser = $queryParams[ 'si_targetuser' ] ?? null;
		$siCaseId = $queryParams[ 'si_caseid' ] ?? null;

		// Something was misconfigured. Warn and don't instrument if no case is found as
		// it cannot be used in funnels without the identifier.
		if ( !$siCaseId || !is_numeric( $siCaseId ) ) {
			$this->checkUserLogger->warning(
				'No case id derivable from url {url}. Aborting instrumenting this event.',
				[ 'url' => $request->getFullRequestURL() ]
			);
		} else {
			$this->siInstrumentationClient->submitInteraction(
				$out->getContext(),
				'link_click',
				[
					'case_id' => (int)$siCaseId,
					'action_subtype' => $siSubtype,
					'action_source' => $siActionSource,
					'action_context' => $siTargetUser,
					'performer' => [ 'id' => $out->getUser()->getId() ],
				]
			);
		}

		// Parameters have been ingested by instrumentation and are no longer needed.
		// To avoid confusion, unset them and redirect to the clean URL.
		unset( $queryParams[ 'si_subtype' ] );
		unset( $queryParams[ 'si_actionsource' ] );
		unset( $queryParams[ 'si_targetuser' ] );
		unset( $queryParams[ 'si_caseid' ] );
		unset( $queryParams[ 'title' ] );
		$newUrl = $out->getTitle()->getLocalURL( $queryParams );
		$request->response()->header( "Location: $newUrl" );
		$request->response()->statusHeader( 302 );
	}
}
