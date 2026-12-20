<?php

namespace MediaWiki\Extension\AbuseFilter\Tests\Integration\Special;

use Generator;
use MediaWiki\Context\RequestContext;
use MediaWiki\Exception\ReadOnlyError;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionStatus;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\CentralDBNotAvailableException;
use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\Special\SpecialAbuseLog;
use MediaWiki\Extension\AbuseFilter\Tests\Integration\FilterFromSpecsTestTrait;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Page\PageIdentityValue;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\SimpleAuthority;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentity;
use stdClass;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\AbuseFilter\AbuseLogConditionFactory
 * @covers \MediaWiki\Extension\AbuseFilter\Hooks\Handlers\ToolLinksHandler
 * @covers \MediaWiki\Extension\AbuseFilter\Special\SpecialAbuseLog
 * @covers \MediaWiki\Extension\AbuseFilter\Pager\AbuseLogPager
 * @covers \MediaWiki\Extension\AbuseFilter\View\HideAbuseLog
 * @group Database
 */
class SpecialAbuseLogTest extends SpecialPageTestBase {
	use FilterFromSpecsTestTrait;
	use MockAuthorityTrait;
	use TempUserTestTrait;

	private Authority $authorityCannotUseProtectedVar;
	private Authority $authorityCanUseProtectedVar;
	private static Authority $authorityCanRevealTempAccountIPs;
	private static Authority $authorityCanRevealTempAccountIPsAndUseProtectedVar;
	private static Authority $authorityNoRights;
	/**
	 * This property should not be set directly. Use ::setFilterIdsForTearDown.
	 *
	 * @var array{ids?:int[],preserve?:string[]}
	 */
	private array $tearDownDbCleanerMap = [];

	protected function setUp(): void {
		parent::setUp();

		// Clear the protected access hooks, as in CI other extensions (such as CheckUser) may attempt to
		// define additional restrictions that cause the tests to fail.
		$this->clearHooks( [
			'AbuseFilterCanViewProtectedVariables',
		] );

		// Create an authority who can see private filters but not protected variables
		$this->authorityCannotUseProtectedVar = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'abusefilter-log-private',
				'abusefilter-view-private',
				'abusefilter-modify',
				'abusefilter-log-detail',
			]
		);

		// Create an authority who can see private and protected variables
		$this->authorityCanUseProtectedVar = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'abusefilter-access-protected-vars',
				'abusefilter-log-private',
				'abusefilter-view-private',
				'abusefilter-modify',
				'abusefilter-log-detail',
			]
		);

		// Create an authority who can reveal IPs of temporary accounts
		self::$authorityCanRevealTempAccountIPs = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'checkuser-temporary-account-no-preference'
			]
		);

		// Create an authority who can reveal IPs of temporary accounts and see the hits of protected filters
		self::$authorityCanRevealTempAccountIPsAndUseProtectedVar = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'checkuser-temporary-account-no-preference',
				'abusefilter-access-protected-vars',
			]
		);

		// Create an authority who has no additional rights
		self::$authorityNoRights = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'abusefilter-log'
			]
		);
	}

	/**
	 * Set filter IDs whose associated rows should be cleaned up in ::tearDown.
	 *
	 * @param int|int[] $ids IDs of the filters
	 * @param string[] $preserve Prevent clearing the specified tables
	 * @return void
	 */
	private function setFilterIdsForTearDown( int|array $ids, array $preserve = [] ) {
		$this->tearDownDbCleanerMap = [
			'ids' => is_array( $ids ) ? $ids : [ $ids ],
			'preserve' => $preserve
		];
	}

	protected function tearDown(): void {
		if ( isset( $this->tearDownDbCleanerMap['ids'] ) ) {
			$fieldMap = [
				'abuse_filter' => 'af_id',
				'abuse_filter_action' => 'afa_filter',
				'abuse_filter_log' => 'afl_filter_id',
				'abuse_filter_history' => 'afh_filter',
			];
			$dbw = $this->getDb();
			$preserve = $this->tearDownDbCleanerMap['preserve'] ?? [];
			foreach ( $fieldMap as $table => $field ) {
				if ( in_array( $table, $preserve, true ) ) {
					continue;
				}
				$dbw->newDeleteQueryBuilder()
					->table( $table )
					->where( [ $field => $this->tearDownDbCleanerMap['ids'] ] )
					->caller( __METHOD__ )
					->execute();
			}
		}
		$this->tearDownDbCleanerMap = [];

		RequestContext::getMain()->resetMain();
		parent::tearDown();
	}

	/**
	 * @param stdClass $row
	 * @param RevisionRecord $revRec
	 * @param bool $canSeeHidden
	 * @param bool $canSeeSuppressed
	 * @param string $expected
	 * @dataProvider provideEntryAndVisibility
	 */
	public function testGetEntryVisibilityForUser(
		stdClass $row,
		RevisionRecord $revRec,
		bool $canSeeHidden,
		bool $canSeeSuppressed,
		string $expected
	) {
		$user = $this->createMock( UserIdentity::class );
		$authority = new SimpleAuthority( $user, $canSeeSuppressed ? [ 'viewsuppressed' ] : [] );
		$afPermManager = $this->createMock( AbuseFilterPermissionManager::class );
		$afPermManager->method( 'canSeeHiddenLogEntries' )->with( $authority )->willReturn( $canSeeHidden );
		$revLookup = $this->createMock( RevisionLookup::class );
		$revLookup->method( 'getRevisionById' )->willReturn( $revRec );
		$this->setService( 'RevisionLookup', $revLookup );
		$this->assertSame(
			$expected,
			SpecialAbuseLog::getEntryVisibilityForUser( $row, $authority, $afPermManager )
		);
	}

	public static function provideEntryAndVisibility(): Generator {
		$visibleRow = (object)[ 'afl_rev_id' => 1, 'afl_deleted' => 0, 'afl_filter_id' => 1, 'afl_global' => 0 ];
		$hiddenRow = (object)[ 'afl_rev_id' => 1, 'afl_deleted' => 1, 'afl_filter_id' => 1, 'afl_global' => 0 ];
		$page = PageIdentityValue::localIdentity( 1, NS_MAIN, 'Foo' );
		$visibleRev = new MutableRevisionRecord( $page );

		yield 'Visible entry and rev, cannot see hidden, cannot see suppressed' =>
			[ $visibleRow, $visibleRev, false, false, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Visible entry and rev, can see hidden, cannot see suppressed' =>
			[ $visibleRow, $visibleRev, true, false, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Visible entry and rev, cannot see hidden, can see suppressed' =>
			[ $visibleRow, $visibleRev, false, false, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Visible entry and rev, can see hidden, can see suppressed' =>
			[ $visibleRow, $visibleRev, true, false, SpecialAbuseLog::VISIBILITY_VISIBLE ];

		yield 'Hidden entry, visible rev, can see hidden, cannot see suppressed' =>
			[ $hiddenRow, $visibleRev, true, false, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Hidden entry, visible rev, cannot see hidden, cannot see suppressed' =>
			[ $hiddenRow, $visibleRev, false, false, SpecialAbuseLog::VISIBILITY_HIDDEN ];
		yield 'Hidden entry, visible rev, can see hidden, can see suppressed' =>
			[ $hiddenRow, $visibleRev, true, true, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Hidden entry, visible rev, cannot see hidden, can see suppressed' =>
			[ $hiddenRow, $visibleRev, false, true, SpecialAbuseLog::VISIBILITY_HIDDEN ];

		$userSupRev = new MutableRevisionRecord( $page );
		$userSupRev->setVisibility( RevisionRecord::SUPPRESSED_USER );
		yield 'Hidden entry, user suppressed rev, can see hidden, cannot see suppressed' =>
			[ $hiddenRow, $userSupRev, true, false, SpecialAbuseLog::VISIBILITY_HIDDEN_IMPLICIT ];
		yield 'Hidden entry, user suppressed rev, cannot see hidden, cannot see suppressed' =>
			[ $hiddenRow, $userSupRev, false, false, SpecialAbuseLog::VISIBILITY_HIDDEN ];
		yield 'Hidden entry, user suppressed rev, can see hidden, can see suppressed' =>
			[ $hiddenRow, $userSupRev, true, true, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Hidden entry, user suppressed rev, cannot see hidden, can see suppressed' =>
			[ $hiddenRow, $userSupRev, false, true, SpecialAbuseLog::VISIBILITY_HIDDEN ];

		$allSuppRev = new MutableRevisionRecord( $page );
		$allSuppRev->setVisibility( RevisionRecord::SUPPRESSED_ALL );
		yield 'Hidden entry, all suppressed rev, can see hidden, cannot see suppressed' =>
			[ $hiddenRow, $allSuppRev, true, false, SpecialAbuseLog::VISIBILITY_HIDDEN_IMPLICIT ];
		yield 'Hidden entry, all suppressed rev, cannot see hidden, cannot see suppressed' =>
			[ $hiddenRow, $allSuppRev, false, false, SpecialAbuseLog::VISIBILITY_HIDDEN ];
		yield 'Hidden entry, all suppressed rev, can see hidden, can see suppressed' =>
			[ $hiddenRow, $allSuppRev, true, true, SpecialAbuseLog::VISIBILITY_VISIBLE ];
		yield 'Hidden entry, all suppressed rev, cannot see hidden, can see suppressed' =>
			[ $hiddenRow, $allSuppRev, false, true, SpecialAbuseLog::VISIBILITY_HIDDEN ];
	}

	/**
	 * @dataProvider provideGetUserLinks
	 */
	public function testGetUserLinks( bool $isUserAttached ) {
		$account = $isUserAttached
			? $this->getTestUser()->getUser()
			: $this->getServiceContainer()->getUserFactory()->newFromName( 'NonAttachedUser ' . __FUNCTION__ );
		$this->assertSame( $isUserAttached, $account->isRegistered() );
		$accountName = $account->getName();

		// Force getId() to return 0 to simulate a historical log entry written before
		// the account existed (later the account was created with the same username)
		$account = $this->createMock( User::class );
		$account->method( 'getId' )->willReturn( 0 );
		$account->method( 'getName' )->willReturn( $accountName );

		$loginSpecialPage = SpecialPage::getTitleFor( 'Userlogin' );
		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
			$loginSpecialPage,
			$account,
			VariableHolder::newFromArray( [
				'action' => 'autocreateaccount',
				'account_name' => $accountName,
			] )
		)->addLogEntries( [ 3 => [ 'disallow' ] ] );
		$this->setFilterIdsForTearDown( 3, [
			'abuse_filter',
			'abuse_filter_action',
			'abuse_filter_history',
		] );

		// Context must be set because LinkRenderer::makeUserLink reads it
		$context = RequestContext::getMain();
		$request = new FauxRequest( [
			'wpSearchUser' => $accountName,
			'wpSearchTitle' => $loginSpecialPage->getPrefixedText(),
			'wpSearchAction' => 'autocreateaccount',
		] );
		$context->setUser( $this->getTestSysop()->getUser() );
		$context->setRequest( $request );
		$context->setLanguage( 'qqx' );

		[ $html ] = $this->executeSpecialPage( '', null, null, null, false, $context );

		$actual = substr_count( $html, '<li data-afl-log-id=' );
		$this->assertSame(
			1, $actual,
			"Expected 1 abuse log entry, but got $actual"
		);

		$expected = (int)$isUserAttached;
		$actual = substr_count( $html, '(blocklink)' );
		$this->assertSame(
			$expected, $actual,
			"Expected $expected block link(s), but got $actual"
		);

		$expected = (int)!$isUserAttached;
		$actual = substr_count( $html, 'mw-abusefilter-log-missinguserlink' );
		$this->assertSame(
			$expected, $actual,
			"Expected $expected mw-abusefilter-log-missinguserlink class attribute(s), but got $actual"
		);

		$actual = substr_count( $html, 'title="(abusefilter-log-missinguserlink-title:' );
		$this->assertSame(
			$expected, $actual,
			"Expected $expected \"(account does not exist)\" title attribute(s), but got $actual"
		);
	}

	public static function provideGetUserLinks() {
		return [
			'An abuse log entry for an attached user' => [ true ],
			'An abuse log entry for an unattached user' => [ false ],
		];
	}

	/** @dataProvider provideGetPrivateDetailsRowForFatalStatus */
	public function testGetPrivateDetailsRowForFatalStatus( $id, $authorityHasRights, $expectedErrorMessage ) {
		if ( $authorityHasRights ) {
			$authority = $this->mockRegisteredUltimateAuthority();
		} else {
			$authority = $this->mockRegisteredNullAuthority();
		}
		$this->assertStatusError(
			$expectedErrorMessage,
			SpecialAbuseLog::getPrivateDetailsRow( $authority, $id )
		);
	}

	public static function provideGetPrivateDetailsRowForFatalStatus() {
		return [
			'Filter ID does not exist' => [ 1234, true, 'abusefilter-log-nonexistent' ],
			'Authority lacks rights' => [ 1, false, 'abusefilter-log-cannot-see-details' ],
		];
	}

	public function testGetPrivateDetailsRow() {
		$actualStatus = SpecialAbuseLog::getPrivateDetailsRow( $this->mockRegisteredUltimateAuthority(), 1 );
		$this->assertStatusGood( $actualStatus );
		$this->assertStatusValue(
			(object)[
				'afl_id' => '1',
				'afl_user_text' => '~2024-01',
				'afl_filter_id' => '1',
				'afl_global' => '0',
				'afl_timestamp' => $this->getDb()->timestamp( '20240506070809' ),
				'afl_ip' => '1.2.3.4',
				'af_id' => '1',
				'af_public_comments' => 'Filter with protected variables',
				'af_hidden' => Flags::FILTER_USES_PROTECTED_VARS,
			],
			$actualStatus
		);
	}

	/**
	 * Verifies that the search form is present and that it contains
	 * the expected form fields.
	 *
	 * @param string $html The HTML of the special page
	 * @param Authority $authority The Authority that was used to generate the HTML of the special page
	 */
	private function verifySearchFormFieldsValid( string $html, Authority $authority ) {
		$formHtml = $this->assertSelectorMatchesOneElement( $html, '#abusefilter-log-search' );

		$formFields = [
			'abusefilter-log-search-user',
			'abusefilter-test-period-start',
			'abusefilter-log-search-impact',
			'abusefilter-log-search-action-label',
			'abusefilter-log-search-action-taken-label',
			'abusefilter-log-search-filter',
		];
		$formFieldsExpectedToBeMissing = [];

		if ( $authority->isAllowed( 'abusefilter-hidden-log' ) ) {
			$formFields[] = 'abusefilter-log-search-entries-label';
		} else {
			$formFieldsExpectedToBeMissing[] = 'abusefilter-log-search-entries-label';
		}

		foreach ( $formFields as $field ) {
			$this->assertStringContainsString(
				'(' . $field, $formHtml, "Missing field $field from Special:AbuseLog form"
			);
		}

		foreach ( $formFieldsExpectedToBeMissing as $field ) {
			$this->assertStringNotContainsString(
				'(' . $field, $formHtml, "Field $field should be not present in Special:AbuseLog form"
			);
		}
	}

	public function testViewListOfLogsForUserLackingAccessToTheLog() {
		// Run the Special page with an authority that cannot see protected variables, as they should
		// still be able to see the log but not what filter it came from.
		[ $html ] = $this->executeSpecialPage(
			'', null, null, $this->authorityCannotUseProtectedVar
		);

		$this->verifySearchFormFieldsValid( $html, $this->authorityCannotUseProtectedVar );

		// Verify that only the hits of the public filter are displayed. The hits of the protected filter
		// are hidden completely, because the user lacks access to protected variables.
		$this->assertSame( 0, substr_count( $html, '(abusefilter-log-entry' ) );
		$this->assertSame( 4, substr_count( $html, '(abusefilter-log-detailedentry-meta' ) );
		$this->assertStringNotContainsString( 'Filter with protected variables', $html );
		$this->assertStringNotContainsString( 'Special:AbuseFilter/1"', $html );

		// Verify some contents of the log line
		$this->assertStringContainsString( '(abusefilter-log-noactions', $html );
	}

	public function testViewListOfLogsForUserWithAccessToTheLog() {
		$authority = $this->authorityCanUseProtectedVar;
		[ $html ] = $this->executeSpecialPage( '', null, null, $authority );

		$this->verifySearchFormFieldsValid( $html, $authority );

		// Verify that both log entries are displayed along with links to look at the log, as they can access
		// the log and filter.
		$this->assertSame( 6, substr_count( $html, '(abusefilter-log-detailedentry-meta' ) );

		// Verify some contents of the log line
		$this->assertStringContainsString( '(abusefilter-changeslist-examine', $html );
		$this->assertStringContainsString( '(abusefilter-log-detailslink', $html );
		$this->assertStringContainsString( '(abusefilter-log-detailedentry-local', $html );
		$this->assertStringContainsString( '(abusefilter-log-noactions', $html );
	}

	public function testViewListOfLogsForUserWhoCanSeeFilterButNotLog() {
		$authority = $this->authorityCanUseProtectedVar;

		// Mock that old_wikitext is a protected variable and that all users with generic protected variable access
		// can see all protected variables except old_wikitext.
		$this->overrideConfigValue( 'AbuseFilterProtectedVariables', [ 'old_wikitext' ] );
		$this->setTemporaryHook(
			'AbuseFilterCanViewProtectedVariables',
			static function ( Authority $performer, array $variables, AbuseFilterPermissionStatus $returnStatus ) {
				if ( in_array( 'old_wikitext', $variables ) ) {
					$returnStatus->fatal( 'test' );
				}
			}
		);

		[ $html ] = $this->executeSpecialPage( '', null, null, $authority );

		$this->verifySearchFormFieldsValid( $html, $authority );

		// Verify that a log entry is present in the page that indicates the user has access to the filter but
		// lacks access to the log due to a variable specific restriction.
		$this->assertSame(
			1, substr_count( $html, '(abusefilter-log-detailedentry-meta-without-action-links' ),
			"Unexpected number of abusefilter-log-detailedentry-meta-without-action-links in $html"
		);

		// Assert that the link to the filter and the actions taken are displayed as the user can see that.
		$this->assertStringContainsString( '(abusefilter-log-detailedentry-local', $html );
		$this->assertStringContainsString( '(abusefilter-log-noactions', $html );
	}

	public function testShowDetailsForNonExistentLogId() {
		[ $html ] = $this->executeSpecialPage(
			'12345', null, null, $this->authorityCannotUseProtectedVar
		);
		$this->assertStringContainsString( '(abusefilter-log-nonexistent', $html );
	}

	public function testShowDetailsWhenUserLacksProtectedVariablesAccess() {
		[ $html ] = $this->executeSpecialPage(
			'1', null, null, $this->authorityCannotUseProtectedVar
		);
		// A hit of a protected filter looks like a missing entry for a user without access
		$this->assertStringContainsString( '(abusefilter-log-nonexistent', $html );
		$this->assertStringNotContainsString( '(abusefilter-log-cannot-see-details', $html );
	}

	public function testShowDetailsWhenFilterSuppressed() {
		// Create authority that can save suppressed filters
		$authorityCanSuppressFilters = $this->mockUserAuthorityWithPermissions(
			$this->getTestUser()->getUserIdentity(),
			[
				'abusefilter-modify',
				'abusefilter-modify-restricted',
				'viewsuppressed',
				'suppressrevision',
				'abusefilter-log-detail',
				'abusefilter-log',
				'abusefilter-view',
			]
		);

		$filterSpecsForSuppressed = $this->getFilterFromSpecs( [
			// Use an ID not present in addDBDataOnce() to avoid colliding with fixture filters
			'id' => 4,
			'rules' => 'action = "edit"',
			'privacy' => Flags::FILTER_SUPPRESSED,
			'actions' => [ 'log' ],
			'enabled' => true,
			'deleted' => false,
			'global' => false,
		] );

		$saveStatus = AbuseFilterServices::getFilterStore()->saveFilter(
			$authorityCanSuppressFilters,
			null,
			$filterSpecsForSuppressed,
			MutableFilter::newDefault()
		);
		$this->assertStatusGood( $saveStatus, 'Failed to save the new suppressed filter.' );
		$this->setFilterIdsForTearDown( 4 );

		$filterSaveResult = $saveStatus->getValue();
		$this->assertIsArray( $filterSaveResult, 'Save status value should be an array.' );
		$filterIdForThisTest = $filterSaveResult[0];
		$this->assertIsNumeric( $filterIdForThisTest, 'New filter ID must be numeric.' );

		RequestContext::getMain()->getRequest()->setIP( '0.1.0.1' );
		$logPerformer = $this->getTestUser();

		$abuseFilterLoggerFactory = AbuseFilterServices::getAbuseLoggerFactory();
		$logger = $abuseFilterLoggerFactory->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$logPerformer->getUser(),
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => $logPerformer->getUser()->getName(),
			] )
		);

		$logger->addLogEntries( [ (int)$filterIdForThisTest => [] ] );

		$logId = $this->getDb()->newSelectQueryBuilder()
			->select( 'afl_id' )
			->from( 'abuse_filter_log' )
			->where( [ 'afl_filter_id' => (int)$filterIdForThisTest ] )
			->orderBy( 'afl_id', 'DESC' )
			->caller( __METHOD__ )
			->fetchField();
		$this->assertNotNull( $logId, 'Expected an abuse log ID for suppressed filter.' );

		[ $html ] = $this->executeSpecialPage(
			$logId,
			null,
			null,
			$this->authorityCanUseProtectedVar
		);

		// A hit of a suppressed filter looks like a missing entry for a user who cannot see suppressed filters
		$this->assertStringContainsString( '(abusefilter-log-nonexistent', $html );
		$this->assertStringNotContainsString( '(abusefilter-log-cannot-see-details', $html );
	}

	public function testShowDetailsWhenUserLacksAccessToProtectedVariableValues() {
		// Mock that all users do not have access to protected variable values for the purposes of this test.
		$this->setTemporaryHook(
			'AbuseFilterCanViewProtectedVariables',
			static function ( Authority $performer, array $variables, AbuseFilterPermissionStatus $returnStatus ) {
				if ( in_array( 'user_unnamed_ip', $variables ) ) {
					$returnStatus->fatal( 'test' );
				}
			}
		);

		[ $html ] = $this->executeSpecialPage(
			'1', null, null, $this->authorityCanUseProtectedVar
		);
		$this->assertStringContainsString( '(abusefilter-examine-error-protected', $html );
	}

	public function testShowDetailsForProtectedVariableValuesAccessButInReadOnly() {
		$this->getServiceContainer()->getReadOnlyMode()->setReason( 'test' );

		$this->expectException( ReadOnlyError::class );
		$this->executeSpecialPage(
			'1', null, null, $this->authorityCanUseProtectedVar
		);
	}

	public function testViewLogWhenAssociatedFilterIsGlobalAndGlobalFiltersHaveBeenDisabled() {
		// Mock FilterLookup::getFilter to throw a CentralDBNotAvailableException exception
		$mockFilterLookup = $this->createMock( FilterLookup::class );
		$mockFilterLookup->method( 'getFilter' )
			->willThrowException( new CentralDBNotAvailableException() );
		$this->setService( 'AbuseFilterFilterLookup', $mockFilterLookup );

		[ $html ] = $this->executeSpecialPage(
			'1', null, null, $this->authorityCannotUseProtectedVar
		);

		// Verify that even though the Filter details could not be fetched, the filter is still considered
		// protected (through assuming the most strict restrictions), so the entry looks like a missing one.
		$this->assertStringContainsString(
			'(abusefilter-log-nonexistent)',
			$html,
			'Missing protected filter access error.'
		);
	}

	public function testHideAbuseLogWhenUserLacksPermission() {
		[ $html ] = $this->executeSpecialPage(
			'hide', null, null, $this->mockRegisteredNullAuthority()
		);

		$this->assertStringContainsString( '(abusefilter-log-hide-forbidden)', $html );
	}

	public function testHideAbuseLogWhenNoLogSelected() {
		[ $html ] = $this->executeSpecialPage(
			'hide', null, null,
			$this->mockRegisteredAuthorityWithPermissions( [ 'abusefilter-hide-log' ] )
		);

		$this->assertStringContainsString( '(abusefilter-log-hide-no-selected)', $html );
	}

	public function testHideAbuseLogWhenHideIdIsInvalid() {
		[ $html ] = $this->executeSpecialPage(
			'hide',
			new FauxRequest( [ 'hideids' => '1234' ] ),
			null, $this->mockRegisteredAuthorityWithPermissions( [ 'abusefilter-hide-log' ] )
		);

		$this->assertStringContainsString( '(abusefilter-log-hide-no-selected)', $html );
	}

	public static function provideIPLookups() {
		return [
			'IP with temp account results, user with rights' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPsAndUseProtectedVar,
				'target' => '1.2.3.4',
				'expectedResultCount' => 2,
				'tempAccountsKnown' => true,
			],
			'IP with temp account results of a protected filter, user without access to protected variables' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '1.2.3.4',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			],
			'IP with temp account results, user with rights, temp accounts unknown' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '1.2.3.4',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => false,
			],
			'IP range with temp account results, user with rights' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPsAndUseProtectedVar,
				'target' => '1.2.3.0/16',
				'expectedResultCount' => 2,
				'tempAccountsKnown' => true,
			],
			'IP with no results, user with rights' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '1.2.3.5',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			],
			'IP range with no results, user with rights' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '4.3.2.1/16',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			],
			'IP with temp account results, user without rights' => [
				'performer' => static fn () => self::$authorityNoRights,
				'target' => '1.2.3.4',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			],
			'IP range with temp account results, user without rights' => [
				'performer' => static fn () => self::$authorityNoRights,
				'target' => '1.2.3.0/16',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			],
			'IP with mix of temp and anonymous results, user with rights' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '5.6.7.8',
				'expectedResultCount' => 2,
				'tempAccountsKnown' => true,
			],
			'IP with mix of temp and anonymous results, user without rights' => [
				'performer' => static fn () => self::$authorityNoRights,
				'target' => '5.6.7.8',
				'expectedResultCount' => 1,
				'tempAccountsKnown' => true,
			],
			'IP range with mix of temp and anonymous results, user with rights, should only return temp accounts' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '5.6.7.0/16',
				'expectedResultCount' => 1,
				'tempAccountsKnown' => true,
			],
			'IP range with anonymous results only, user with rights, temp accounts unknown' => [
				'performer' => static fn () => self::$authorityCanRevealTempAccountIPs,
				'target' => '5.6.7.0/16',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => false,
			],
			'IP with anonymous results only, user without rights' => [
				'performer' => static fn () => self::$authorityNoRights,
				'target' => '6.7.8.9',
				'expectedResultCount' => 1,
				'tempAccountsKnown' => true,
			],
			'IP range with anonymous results only, user with rights' => [
				'performer' => static fn () => self::$authorityNoRights,
				'target' => '6.7.8.0/16',
				'expectedResultCount' => 0,
				'tempAccountsKnown' => true,
			]
		];
	}

	/**
	 * @dataProvider provideIPLookups
	 */
	public function testTempAccountIPLookup(
		$performer,
		$target,
		$expectedResultCount,
		$tempAccountsKnown
	) {
		$this->markTestSkippedIfExtensionNotLoaded( 'CheckUser' );

		if ( $tempAccountsKnown ) {
			$this->enableAutoCreateTempUser();
		} else {
			$this->disableAutoCreateTempUser();
		}
		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'wpSearchUser' => $target ] ),
			null,
			$performer()
		);
		if ( $expectedResultCount ) {
			$this->assertStringNotContainsString( '(abusefilter-log-noresults)', $html );
			$this->assertSame( $expectedResultCount, substr_count( $html, 'abusefilter-log-entry' ) );
		} else {
			$this->assertStringContainsString( '(abusefilter-log-noresults)', $html );
		}
	}

	public function addDBDataOnce() {
		// Clear the protected access hooks, as in CI other extensions (such as CheckUser) may attempt to
		// define additional restrictions that cause the tests to fail.
		$this->clearHooks( [
			'AbuseFilterCanViewProtectedVariables',
		] );

		ConvertibleTimestamp::setFakeTime( '20240506070809' );
		// Get a testing filter
		$performer = $this->getTestSysop()->getUser();
		$this->assertStatusGood( AbuseFilterServices::getFilterStore()->saveFilter(
			$performer, null,
			$this->getFilterFromSpecs( [
				'id' => '1',
				'name' => 'Filter with protected variables',
				'privacy' => Flags::FILTER_USES_PROTECTED_VARS,
				'rules' => 'user_unnamed_ip = "1.2.3.4"',
			] ),
			MutableFilter::newDefault()
		) );

		// Insert two hits on the filter, one with user_unnamed_ip and with old_wikitext. This so that we can
		// simulate a user having access to the filter but not the log due to a variable specific restriction.
		RequestContext::getMain()->getRequest()->setIP( '1.2.3.4' );
		$this->enableAutoCreateTempUser();
		$user = $this->getServiceContainer()
			->getTempUserCreator()
			->create( '~2024-01', RequestContext::getMain()->getRequest() )->getUser();
		$abuseFilterLoggerFactory = AbuseFilterServices::getAbuseLoggerFactory();
		$abuseFilterLoggerFactory->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$user,
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => '~2024-1',
				'user_unnamed_ip' => '1.2.3.4',
			] )
		)->addLogEntries( [ 1 => [] ] );
		$abuseFilterLoggerFactory->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$user,
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => '~2024-1',
				'old_wikitext' => 'abc',
			] )
		)->addLogEntries( [ 1 => [] ] );

		// Create a filter that's public
		$this->assertStatusGood( AbuseFilterServices::getFilterStore()->saveFilter(
			$performer, null,
			$this->getFilterFromSpecs( [
				'id' => '2',
				'name' => 'Public filter',
				'privacy' => Flags::FILTER_PUBLIC,
				'rules' => 'action = "edit"',
			] ),
			MutableFilter::newDefault()
		) );

		// Insert a hit on the public filter from a temporary account
		RequestContext::getMain()->getRequest()->setIP( '5.6.7.8' );
		$this->resetServices();
		$user = $this->getServiceContainer()
			->getTempUserCreator()
			->create( '~2024-02', RequestContext::getMain()->getRequest() )->getUser();
		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
				$this->getExistingTestPage()->getTitle(),
				$user,
				VariableHolder::newFromArray( [
					'action' => 'edit',
					'user_name' => '~2024-02',
					'user_unnamed_ip' => '5.6.7.8',
				] )
			)->addLogEntries( [ 2 => [] ] );

		// Insert a hit on the public filter from a registered user on an IP shared with a temporary
		// account and an IP. This is useful for testing that the registered user is not caught in
		// lookups of hits from temporary accounts and anonymous users.
		$this->resetServices();
		$user = $this->getTestUser()->getUser();
		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$user,
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => $user->getName(),
				'user_unnamed_ip' => '5.6.7.8',
			] )
		)->addLogEntries( [ 2 => [] ] );

		// Insert two hits on the public filter from anonymous users.
		$this->disableAutoCreateTempUser();
		$user = $this->getServiceContainer()->getUserFactory()->newAnonymous( '5.6.7.8' );
		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$user,
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => '5.6.7.8',
				'user_unnamed_ip' => '5.6.7.8',
			] )
		)->addLogEntries( [ 2 => [] ] );
		RequestContext::getMain()->getRequest()->setIP( '6.7.8.9' );
		$this->resetServices();
		$user = $this->getServiceContainer()->getUserFactory()->newAnonymous( '6.7.8.9' );
		AbuseFilterServices::getAbuseLoggerFactory()->newLogger(
			$this->getExistingTestPage()->getTitle(),
			$user,
			VariableHolder::newFromArray( [
				'action' => 'edit',
				'user_name' => '6.7.8.9',
				'user_unnamed_ip' => '6.7.8.9',
			] )
		)->addLogEntries( [ 2 => [] ] );

		// Create a catch-all filter for account creation
		$this->assertStatusGood( AbuseFilterServices::getFilterStore()->saveFilter(
			$performer, null,
			$this->getFilterFromSpecs( [
				'id' => '3',
				'name' => 'Catch-all for account creation',
				'rules' => 'action contains "createaccount"',
				'actions' => [ 'disallow' ],
			] ),
			MutableFilter::newDefault()
		) );
	}

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( SpecialAbuseLog::PAGE_NAME );
	}
}
