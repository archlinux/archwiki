<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Tests\Integration\Investigate;

use CentralAuthTestUser;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Extension\CheckUser\Investigate\Pagers\PreliminaryCheckPagerFactory;
use MediaWiki\Extension\CheckUser\Investigate\Services\PreliminaryCheckService;
use MediaWiki\Extension\CheckUser\Services\TokenManager;
use MediaWiki\Extension\CheckUser\Services\TokenQueryManager;
use MediaWiki\Extension\CheckUser\Tests\Integration\SuggestedInvestigations\SuggestedInvestigationsTestTrait;
use MediaWiki\HookContainer\HookRunner;
use MediaWiki\MainConfigNames;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\FauxResponse;
use MediaWiki\Request\WebRequest;
use MediaWiki\Tests\SpecialPage\FormSpecialPageTestCase;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\WikiMap\WikiMap;
use TestUser;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\CheckUser\Investigate\SpecialInvestigate
 * @covers \MediaWiki\Extension\CheckUser\Investigate\Pagers\TimelinePager
 * @covers \MediaWiki\Extension\CheckUser\Investigate\Pagers\ComparePager
 * @covers \MediaWiki\Extension\CheckUser\Investigate\Pagers\PreliminaryCheckPager
 * @group CheckUser
 * @group Database
 */
class SpecialInvestigateTest extends FormSpecialPageTestCase {

	use SuggestedInvestigationsTestTrait;
	use TempUserTestTrait;

	private static User $testCheckUser;
	private static User $testSuppressor;
	private static User $firstTestUser;
	private static User $tempUser;

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Investigate' );
	}

	/**
	 * Gets a test user with the checkuser group and also assigns that user as the user for the main context.
	 *
	 * @return User
	 */
	private function getTestCheckUser(): User {
		$testCheckUser = self::$testCheckUser;
		RequestContext::getMain()->setUser( $testCheckUser );
		return $testCheckUser;
	}

	/**
	 * Returns the same string as returned by SpecialInvestigate::getTabParam for the given tab.
	 * Used to generate the correct subpage name when testing the Special:Investigate tabs.
	 *
	 * @param string $tab
	 * @return string
	 */
	private function getTabParam( string $tab ): string {
		$name = wfMessage( 'checkuser-investigate-tab-' . $tab )->inLanguage( 'en' )->text();
		return str_replace( ' ', '_', $name );
	}

	/**
	 * Assigns a valid token to the main context request and sets the URL. It then returns this request,
	 * which can be used to load Special:Investigate tabs.
	 *
	 * @param string[] $targets Targets of the check
	 * @param string[] $excludeTargets Targets to exclude from the check
	 * @param string $subPage The subpage
	 * @param bool $filterTempAccounts Whether to filter out results for temporary accounts.
	 */
	private function getValidRequest(
		array $targets,
		array $excludeTargets,
		string $subPage,
		bool $filterTempAccounts = false
	): WebRequest {
		$request = RequestContext::getMain()->getRequest();
		// Generate a valid token and set it in the request.
		/** @var TokenQueryManager $tokenQueryManager */
		$tokenQueryManager = $this->getServiceContainer()->get( 'CheckUserTokenQueryManager' );
		$token = $tokenQueryManager->updateToken(
			$request,
			[
				'offset' => null,
				'reason' => 'Test reason',
				'targets' => $targets,
				'exclude-targets' => $excludeTargets,
				'FilterTempAccounts' => $filterTempAccounts,
			],
			TokenManager::AUDIENCE_INVESTIGATE
		);
		$request->setVal( 'filter-temp-accounts', $filterTempAccounts ? 1 : 0 );
		$request->setVal( 'token', $token );
		// The request URL is required to be set, as it is used by SpecialInvestigate::alterForm.
		$request->setRequestURL(
			$this->getServiceContainer()->getMainConfig()->get( MainConfigNames::CanonicalServer ) .
			"Special:Investigate/$subPage"
		);
		return $request;
	}

	/**
	 * Get the full HTML for a tab on the Special:Investigate page.
	 *
	 * @param array $targets The targets of the check
	 * @param string $subPage The value from ::getTabParam for the tab
	 * @param bool $fullHtml Whether to get the full HTML of the page (true) or just OutputPage::getHTML (false).
	 * @param bool $filterTempAccounts Whether to filter out results for temporary accounts.
	 * @return string
	 */
	private function getHtmlForTab(
		array $targets,
		string $subPage,
		bool $fullHtml = false,
		bool $filterTempAccounts = false
	): string {
		$testCheckUser = $this->getTestCheckUser();
		$request = $this->getValidRequest( $targets, [], $subPage, $filterTempAccounts );
		// Execute the special page and get the HTML output. We need the full HTML to verify that the new investigation
		// link is shown.
		[ $html ] = $this->executeSpecialPage( $subPage, $request, null, $testCheckUser, $fullHtml );
		return $html;
	}

	public function testViewSpecialPageWhenMissingRequiredRight() {
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage();
	}

	public function testViewSpecialPageBeforeCheck() {
		// Execute the special page. We need the full HTML to verify that the logs button is shown.
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser(), true );
		// Verify that the HTML includes the form fields needed to start an investigation.
		$this->assertStringContainsString( '(checkuser-investigate-duration-label', $html );
		$this->assertStringContainsString( '(checkuser-investigate-targets-label', $html );
		$this->assertStringContainsString( '(checkuser-investigate-reason-label', $html );
		// Verify that the form legend is displayed
		$this->assertStringContainsString( '(checkuser-investigate-legend', $html );
		// Verify that the 'Logs' button is shown
		$this->assertStringContainsString( '(checkuser-investigate-indicator-logs', $html );
	}

	public function testViewTimelineWhenTokenInvalid() {
		$testCheckUser = $this->getTestCheckUser();
		$request = $this->getValidRequest( [ '127.0.0.1' ], [], 'Timeline' );
		$request->setVal( 'token', substr( $request->getVal( 'token' ), 1 ) );
		// Execute the special page.
		[ $html ] = $this->executeSpecialPage( 'Timeline', $request, null, $testCheckUser );
		// Verify that the form legend is displayed, instead of the filters legend
		$this->assertStringContainsString( '(checkuser-investigate-legend', $html );
	}

	private function commonTestViewTimelineTab( $target, bool $filterTempAccounts = false ): string {
		// Get the HTML for the timeline tab
		$html = $this->getHtmlForTab( [ $target ], $this->getTabParam( 'timeline' ), true, $filterTempAccounts );
		// Verify that the HTML includes the form field to exclude a user from the timeline results.
		$this->assertStringContainsString( '(checkuser-investigate-filters-exclude-targets-label', $html );
		$this->assertStringContainsString( '(checkuser-investigate-filters-legend', $html );
		// Verify that the 'New investigation' and 'Logs' buttons are shown
		$this->assertStringContainsString( '(checkuser-investigate-indicator-new-investigation', $html );
		$this->assertStringContainsString( '(checkuser-investigate-indicator-logs', $html );
		// Verify that the subtitle indicating the users being investigated is shown
		$this->assertStringContainsString( '(checkuser-investigate-page-subtitle', $html );
		$this->assertStringContainsString( '(checkuser-investigate-subtitle-block-accounts-button-label', $html );
		$this->assertStringContainsString( '(checkuser-investigate-subtitle-block-ips-button-label', $html );
		// Verify that the results container class is present along with the tab names
		$this->assertStringContainsString( 'ext-checkuser-investigate-tabs-indexLayout', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-preliminary-check', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-compare', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-timeline', $html );
		// Return the $html for test classes that extend this method.
		return $html;
	}

	public function testViewTimelineTabWithResults() {
		// Load the special page with a target that has rows in the CheckUser result tables.
		$html = $this->commonTestViewTimelineTab( '1.2.3.4' );
		// Verify that a result from 1.2.3.4 appears in the timeline.
		$this->assertStringContainsString( 'Special:Contributions/InvestigateTestUser1', $html );
	}

	public function testViewTimelineTabWithNoResults() {
		$this->overrideConfigValue( 'CUDMaxAge', 7776000 );
		// Load the special page with a target that has no results.
		$html = $this->commonTestViewTimelineTab( '45.6.7.8' );
		// Verify that the "No results" message is shown as no rows should have been found.
		$this->assertStringContainsString( '(checkuser-investigate-timeline-notice-no-results: 90', $html );
	}

	public function testViewTimelineTabWithNoResultsButFilters() {
		$html = $this->commonTestViewTimelineTab( '45.6.7.8', true );
		$this->assertStringContainsString(
			'(checkuser-investigate-timeline-notice-no-results-filters',
			$html,
			'No results message was not present'
		);
	}

	private function commonTestViewCompareTab( $target, bool $filterTempAccounts = false ): string {
		// Get the HTML for the compare tab
		$html = $this->getHtmlForTab( [ $target ], $this->getTabParam( 'compare' ), true, $filterTempAccounts );
		// Verify that the HTML includes the form field to exclude a user from the compare results.
		$this->assertStringContainsString( '(checkuser-investigate-filters-exclude-targets-label', $html );
		$this->assertStringContainsString( '(checkuser-investigate-filters-legend', $html );
		// Verify that the 'New investigation' and 'Logs' buttons are shown
		$this->assertStringContainsString( '(checkuser-investigate-indicator-new-investigation', $html );
		$this->assertStringContainsString( '(checkuser-investigate-indicator-logs', $html );
		// Verify that the subtitle indicating the users being investigated is shown
		$this->assertStringContainsString( 'ext-checkuser-investigate-tabs-indexLayout', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-preliminary-check', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-compare', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-timeline', $html );
		// Return the $html for test classes that extend this method.
		return $html;
	}

	public function testViewCompareTabWithResults() {
		// Load the special page for the compare tab with a target that has rows in the CheckUser result tables.
		$html = $this->commonTestViewCompareTab( '1.2.3.4' );
		// Verify that a result from 1.2.3.4 appears in the compare tab.
		$this->assertStringContainsString( '(checkuser-investigate-compare-table-cell-actions', $html );
		$this->assertStringContainsString( 'data-value="InvestigateTestUser1"', $html );
	}

	public function testViewCompareTabWithResultsThatExceedLimitWithHiddenUser() {
		// No support for LIMIT and ORDER BY in a UNION query in SQLite, so this test is skipped for SQLite as there
		// will never be a situation where the limit could be exceeded.
		$this->markTestSkippedIfDbType( 'sqlite' );
		// Set wgCheckUserInvestigateMaximumRowCount to a very low value to cause the limit to be exceeded.
		$this->overrideConfigValue( 'CheckUserInvestigateMaximumRowCount', 1 );
		// Block InvestigateTestUser1 with 'hideuser' enabled.
		$blockStatus = $this->getServiceContainer()->getBlockUserFactory()
			->newBlockUser(
				$this->getServiceContainer()->getUserIdentityLookup()->getUserIdentityByName( 'InvestigateTestUser1' ),
				self::$testSuppressor,
				'infinity',
				'block to hide the test user',
				[ 'isHideUser' => true ]
			)->placeBlock();
		$this->assertStatusGood( $blockStatus );
		// Load the special page for the compare tab with a target that has rows in the CheckUser result tables, but is
		// hidden.
		$html = $this->commonTestViewCompareTab( 'InvestigateTestUser1' );
		// Verify that the exceeded limit notice is shown and that the only item in the list of targets is marked
		// as hidden.
		$this->assertStringContainsString(
			'(checkuser-investigate-compare-notice-exceeded-limit: (rev-deleted-user))',
			$html
		);
	}

	public function testViewCompareTabWithResultsThatExceedLimit() {
		// No support for LIMIT and ORDER BY in a UNION query in SQLite, so this test is skipped for SQLite as there
		// will never be a situation where the limit could be exceeded.
		$this->markTestSkippedIfDbType( 'sqlite' );
		// Set wgCheckUserInvestigateMaximumRowCount to a very low value to cause the limit to be exceeded.
		$this->overrideConfigValue( 'CheckUserInvestigateMaximumRowCount', 1 );
		// Load the special page for the compare tab with a target that has rows in the CheckUser result tables.
		$html = $this->commonTestViewCompareTab( '127.0.0.1' );
		// Verify that the exceeded limit notice is shown.
		$this->assertStringContainsString( '(checkuser-investigate-compare-notice-exceeded-limit', $html );
	}

	public function testViewCompareTabWithNoResults() {
		$this->overrideConfigValue( 'CUDMaxAge', 7776000 );
		// Load the special page for the compare tab with a target that has no results.
		$html = $this->commonTestViewCompareTab( '45.6.7.8' );
		// Verify that the "No results" message is shown as no rows should have been found.
		$this->assertStringContainsString( '(checkuser-investigate-compare-notice-no-results: 90', $html );
	}

	public function testViewCompareTabWithNoResultsButFilters() {
		$html = $this->commonTestViewCompareTab( '45.6.7.8', true );
		$this->assertStringContainsString(
			'(checkuser-investigate-compare-notice-no-results-filters',
			$html,
			'No results message was not present'
		);
	}

	public function testViewCompareTabWithResultsForTempUser(): void {
		$html = $this->commonTestViewCompareTab( '~2025-1' );

		$this->assertStringContainsString( '(checkuser-investigate-compare-table-cell-actions', $html );
		$this->assertStringContainsString( 'data-value="~2025-1"', $html );
	}

	public function testViewCompareTabWithTemporaryAccountsFiltered(): void {
		$html = $this->commonTestViewCompareTab( '~2025-1', true );

		$this->assertStringContainsString( '(checkuser-investigate-compare-notice-no-results', $html );
		$this->assertStringNotContainsString( 'data-value="~2025-1"', $html );
	}

	private function commonTestViewAccountInformationTab( string $target ): string {
		// Get the HTML for the account information tab.
		$html = $this->getHtmlForTab( [ $target ], $this->getTabParam( 'preliminary-check' ), true );
		// Verify that the HTML does not include the form field to exclude a user from the preliminary check results,
		// as this is not supported in the preliminary check tab.
		$this->assertStringNotContainsString( '(checkuser-investigate-filters-exclude-targets-label', $html );
		$this->assertStringNotContainsString( '(checkuser-investigate-filters-legend', $html );
		// Verify that the 'New investigation' and 'Logs' buttons are shown
		$this->assertStringContainsString( '(checkuser-investigate-indicator-new-investigation', $html );
		$this->assertStringContainsString( '(checkuser-investigate-indicator-logs', $html );
		// Verify that the subtitle indicating the users being investigated is shown
		$this->assertStringContainsString( 'ext-checkuser-investigate-tabs-indexLayout', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-preliminary-check', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-compare', $html );
		$this->assertStringContainsString( '(checkuser-investigate-tab-timeline', $html );
		// Return the $html for test classes that extend this method.
		return $html;
	}

	public function testViewAccountInformationTabForOnlyIPTargets() {
		// Load the special page for the compare tab with an IP target (and so has no user targets).
		$html = $this->commonTestViewAccountInformationTab( '1.2.3.4' );
		// Verify that the "No results" message for IPs notice is shown.
		$this->assertStringContainsString( '(checkuser-investigate-preliminary-notice-ip-targets', $html );
		$this->assertStringNotContainsString( 'ext-checkuser-investigate-table-preliminary-check', $html );
	}

	public function testViewAccountInformationTabForNoResults() {
		// Load the special page for the compare tab with an IP target (and so has no user targets).
		$html = $this->commonTestViewAccountInformationTab( 'NonExistingTestUser' );
		// Verify that the "No results" message for IPs notice is shown.
		$this->assertStringContainsString( '(checkuser-investigate-notice-no-results', $html );
		$this->assertStringNotContainsString( 'ext-checkuser-investigate-table-preliminary-check', $html );
	}

	public function testViewAccountInformationTabWithoutCentralAuth() {
		// We need to disable CentralAuth for this test, even if it is installed (such as on CI). As such, we need to
		// redefine both the CheckUserPreliminaryCheckPagerFactory and PreliminaryCheckService service arguments, so
		// that we can use a mock ExtensionRegistry that indicates CentralAuth is not loaded.
		$services = $this->getServiceContainer();
		$mockExtensionRegistry = $this->createMock( ExtensionRegistry::class );
		$mockExtensionRegistry->method( 'isLoaded' )
			->willReturnCallback( static function ( $name ) {
				// Return false for CentralAuth, even if it is loaded.
				// For all other extensions, return the real loaded status of the extension.
				if ( $name === 'CentralAuth' ) {
					return false;
				}
				return ExtensionRegistry::getInstance()->isLoaded( $name );
			} );
		$this->setService(
			'CheckUserPreliminaryCheckPagerFactory',
			static fn () => new PreliminaryCheckPagerFactory(
				$services->getLinkRenderer(),
				$services->getNamespaceInfo(),
				$mockExtensionRegistry,
				$services->get( 'CheckUserTokenQueryManager' ),
				$services->get( 'CheckUserPreliminaryCheckService' ),
				$services->getUserFactory()
			)
		);
		$this->setService(
			'CheckUserPreliminaryCheckService',
			static fn () => new PreliminaryCheckService(
				$services->getConnectionProvider(),
				$mockExtensionRegistry,
				$services->getUserGroupManagerFactory(),
				$services->getDatabaseBlockStoreFactory(),
				WikiMap::getCurrentWikiDbDomain()->getId()
			)
		);
		// Load the special page for the compare tab with a target that has rows in the CheckUser result tables.
		$html = $this->commonTestViewAccountInformationTab( self::$firstTestUser->getName() );
		// Verify that the "No results" message for IPs notice is shown.
		$this->assertStringContainsString( 'ext-checkuser-investigate-table-preliminary-check', $html );
	}

	public function testViewAccountInformationTabWithCentralAuth() {
		$this->markTestSkippedIfExtensionNotLoaded( 'CentralAuth' );
		// Create the test user in the central user DB.
		$targetUser = new CentralAuthTestUser(
			self::$firstTestUser->getName(),
			'GUP@ssword',
			[],
			[ [ WikiMap::getCurrentWikiId(), 'primary' ] ],
			false
		);
		$targetUser->save( $this->getDb() );
		// Load the special page for the compare tab with a target that has rows in the CheckUser result tables.
		$html = $this->commonTestViewAccountInformationTab( self::$firstTestUser->getName() );
		// Verify that the "No results" message for IPs notice is shown.
		$this->assertStringContainsString( 'ext-checkuser-investigate-table-preliminary-check', $html );
	}

	public function testSubmitFiltersForm() {
		$subPage = $this->getTabParam( 'compare' );
		// Set-up the valid request and get a test checkuser user
		$testCheckUser = $this->getTestCheckUser();
		$fauxRequest = new FauxRequest(
			[
				'targets' => [ '127.0.0.1', 'InvestigateTestUser1' ],
				'exclude-targets' => [ 'InvestigateTestUser2' ],
				'FilterTempAccounts' => false,
			],
			true
		);
		RequestContext::getMain()->setRequest( $fauxRequest );
		// Generate a valid token and set it in the request.
		/** @var TokenQueryManager $tokenQueryManager */
		$tokenQueryManager = $this->getServiceContainer()->get( 'CheckUserTokenQueryManager' );
		$token = $tokenQueryManager->updateToken(
			$fauxRequest,
			[
				'offset' => null, 'reason' => 'Test reason',
				'targets' => [ '127.0.0.1' ], 'exclude-targets' => [],
				'FilterTempAccounts' => false,
			],
			TokenManager::AUDIENCE_INVESTIGATE
		);
		$fauxRequest->setVal( 'token', $token );
		// The request URL is required to be set, as it is used by SpecialInvestigate::alterForm.
		$fauxRequest->setRequestURL(
			$this->getServiceContainer()->getMainConfig()->get( MainConfigNames::CanonicalServer ) .
			"Special:Investigate/$subPage"
		);
		// Execute the special page and get the HTML output.
		[ $html, $response ] = $this->executeSpecialPage( $subPage, $fauxRequest, null, $testCheckUser );
		$this->assertSame(
			'',
			$html,
			'The form should not be displayed after submitting the form using POST, as it causes a redirect.'
		);
		/** @var $response FauxResponse */
		$this->assertNotEmpty(
			$response->getHeader( 'Location' ),
			'The response should be a redirect after submitting the form using POST.'
		);
	}

	public function testSubmitFormForPost() {
		// Set-up the valid request and get a test checkuser user
		$testCheckUser = $this->getTestCheckUser();
		$fauxRequest = new FauxRequest(
			[
				'targets' => "127.0.0.1\nInvestigateTestUser1", 'duration' => '',
				'reason' => 'Test reason', 'FilterTempAccounts' => false,
			],
			true,
			RequestContext::getMain()->getRequest()->getSession()
		);

		// The request URL is required to be set, as it is used by SpecialInvestigate::alterForm.
		$fauxRequest->setRequestURL(
			$this->getServiceContainer()->getMainConfig()->get( MainConfigNames::CanonicalServer ) .
			"Special:Investigate"
		);
		// Execute the special page and get the HTML output.
		[ $html, $response ] = $this->executeSpecialPage( '', $fauxRequest, null, $testCheckUser );
		$this->assertSame(
			'',
			$html,
			'The form should not be displayed after submitting the form using POST, as it causes a redirect.'
		);
		/** @var $response FauxResponse */
		$this->assertNotEmpty(
			$response->getHeader( 'Location' ),
			'The response should be a redirect after submitting the form using POST.'
		);
	}

	/** @dataProvider provideLinkToSuggestedInvestigationsPresent */
	public function testLinkToSuggestedInvestigationsPresent(
		bool $enabled,
		bool $hidden,
		bool $linkExpected
	) {
		if ( $enabled ) {
			$this->enableSuggestedInvestigations();
		} else {
			$this->disableSuggestedInvestigations();
		}
		if ( $hidden ) {
			$this->hideSuggestedInvestigations();
		} else {
			$this->unhideSuggestedInvestigations();
		}

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->getTestCheckUser(), true );

		if ( $linkExpected ) {
			$this->assertStringContainsString( '(checkuser-show-suggestedinvestigations', $html );
		} else {
			$this->assertStringNotContainsString( '(checkuser-show-suggestedinvestigations', $html );
		}
	}

	public static function provideLinkToSuggestedInvestigationsPresent() {
		return [
			'Feature disabled, not hidden' => [
				'enabled' => false,
				'hidden' => false,
				'linkExpected' => false,
			],
			'Feature enabled, not hidden' => [
				'enabled' => true,
				'hidden' => false,
				'linkExpected' => true,
			],
			'Feature disabled, hidden' => [
				'enabled' => false,
				'hidden' => true,
				'linkExpected' => false,
			],
			'Feature enabled, hidden' => [
				'enabled' => true,
				'hidden' => true,
				'linkExpected' => false,
			],
		];
	}

	public function addDBDataOnce() {
		$this->overrideConfigValue( 'CheckUserLogLogins', true );
		$tempUserCreator = $this->getServiceContainer()->getTempUserCreator();
		// Create users that will be referenced in the tests. These are constructed here to avoid creating the
		// users on each test.
		$firstTestUser = ( new TestUser( 'InvestigateTestUser1' ) )->getUser();
		$secondTestUser = ( new TestUser( 'InvestigateTestUser2' ) )->getUser();
		$tempUser = $tempUserCreator->create( '~2025-1', new FauxRequest() )->getUser();
		// Add some testing entries to the CheckUser result tables to test the Special:Investigate when results are
		// displayed. More specific tests for the results are written for the pager and services classes.
		$testPage = $this->getExistingTestPage( 'CheckUserTestPage' )->getTitle();
		// Clear the cu_changes and cu_log_event tables to avoid log entries created by the test users being created
		// or the page being created affecting the tests.
		$this->truncateTables( [ 'cu_changes', 'cu_log_event' ] );

		// Insert a testing edit for each test user on the IP 127.0.0.1.
		RequestContext::getMain()->getRequest()->setIP( '127.0.0.1' );
		RequestContext::getMain()->getRequest()->setHeader( 'User-Agent', 'user-agent-for-edit' );
		ConvertibleTimestamp::setFakeTime( '20230405060707' );
		$this->editPage( $testPage, 'Testing23', 'Test23', NS_MAIN, $firstTestUser );
		ConvertibleTimestamp::setFakeTime( '20230405060708' );
		$this->editPage( $testPage, 'Testing56', 'Test56', NS_MAIN, $secondTestUser );

		// Insert an edit by a temp user with a different IP
		RequestContext::getMain()->getRequest()->setIP( '1.2.3.5' );
		RequestContext::getMain()->getRequest()->setHeader( 'X-Forwarded-For', '127.2.3.5' );
		ConvertibleTimestamp::setFakeTime( '20230405060709' );
		$this->editPage( $testPage, 'Testing456', 'Testing456', NS_MAIN, $tempUser );

		// Insert one edit with a different IP and a defined XFF header for the first test user.
		RequestContext::getMain()->getRequest()->setIP( '1.2.3.4' );
		RequestContext::getMain()->getRequest()->setHeader( 'X-Forwarded-For', '127.2.3.4' );
		ConvertibleTimestamp::setFakeTime( '20230405060711' );
		$this->editPage( $testPage, 'Testing1233', 'Test1233', NS_MAIN, $firstTestUser );

		// Simulate a logout event for the first user
		$hookRunner = new HookRunner( $this->getServiceContainer()->getHookContainer() );
		ConvertibleTimestamp::setFakeTime( '20230405060712' );
		RequestContext::getMain()->getRequest()->setHeader( 'User-Agent', 'user-agent-for-logout' );
		$injectHtml = '';
		$hookRunner->onUserLogoutComplete(
			$this->getServiceContainer()->getUserFactory()
				->newFromUserIdentity( UserIdentityValue::newAnonymous( '1.2.3.4' ) ),
			$injectHtml,
			$firstTestUser->getName()
		);

		// Reset the fake time to avoid any issues with other test classes. A fake time will be set before each
		// test in ::setUp.
		ConvertibleTimestamp::setFakeTime( false );

		// Store some testing users for the tests to use to avoid them needing to call ::getTestUser and then
		// potentially causing the users table to be truncated.
		self::$testCheckUser = $this->getTestUser( [ 'checkuser', 'sysop' ] )->getUser();
		self::$firstTestUser = $firstTestUser;
		self::$testSuppressor = $this->getTestUser( [ 'suppress', 'sysop' ] )->getUser();
		self::$tempUser = $tempUser;
	}
}
