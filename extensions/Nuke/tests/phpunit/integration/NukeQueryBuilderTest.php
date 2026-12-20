<?php

namespace MediaWiki\Extension\Nuke\Test\Unit;

use LogicException;
use MediaWiki\Extension\Nuke\NukeQueryBuilder;
use MediaWiki\Extension\Nuke\Test\NukeIntegrationTestTrait;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWikiIntegrationTestCase;

/**
 * Tests for the {@link NukeQueryBuilder} class.
 *
 * @group Database
 * @covers \MediaWiki\Extension\Nuke\NukeQueryBuilder
 */
class NukeQueryBuilderTest extends MediaWikiIntegrationTestCase {

	use NukeIntegrationTestTrait;
	use MockAuthorityTrait;

	private function newQueryBuilder( string $table ) {
		$serviceContainer = $this->getServiceContainer();
		$dbr = $serviceContainer->getConnectionProvider()->getReplicaDatabase();
		$config = $serviceContainer->getMainConfig();
		$namespaceInfo = $serviceContainer->getNamespaceInfo();
		$contentLanguage = $serviceContainer->getContentLanguage();

		return new NukeQueryBuilder( $dbr, $config, $namespaceInfo, $contentLanguage, $table );
	}

	public function testConstructRevision() {
		$this->expectNotToPerformAssertions();
		$this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION );
	}

	public function testConstructRecentchanges() {
		$this->expectNotToPerformAssertions();
		$this->newQueryBuilder( NukeQueryBuilder::TABLE_RECENTCHANGES );
	}

	public function testConstructUnknownTable() {
		$this->expectException( LogicException::class );
		$this->newQueryBuilder( 'archive' );
	}

	public function testFilterActor() {
		$user1 = $this->getMutableTestUser();
		$user2 = $this->getMutableTestUser();

		$this->editPage(
			'Page1',
			'',
			'',
			NS_MAIN,
			$user1->getAuthority()
		);
		$this->editPage(
			'Page2',
			'',
			'',
			NS_MAIN,
			$user2->getAuthority()
		);

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterActor( $user1->getAuthority() )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 1, $rows );
		$row = $rows->fetchObject();
		$this->assertSame( 'Page1', $row->page_title );

		// Calling this with an actor string array should return the same result
		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterActor( [ $user1->getAuthority() ] )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 1, $rows );
		$row = $rows->fetchObject();
		$this->assertSame( 'Page1', $row->page_title );
	}

	public function testFilterToTimestamp() {
		$time = time();
		$this->editPageAtTime( 'Page1', '', '', $time - 86400 * 2 );
		$this->editPage( 'Page2', '' );
		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterToTimestamp( time() - 86400 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 1, $rows );
		$row = $rows->fetchObject();
		$this->assertSame( 'Page1', $row->page_title );

		// Rebuild recent changes before doing recentchanges table queries
		$this->rebuildRecentChanges();

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_RECENTCHANGES )
			->filterToTimestamp( time() - 86400 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 1, $rows );
		$row = $rows->fetchObject();
		$this->assertSame( 'Page1', $row->page_title );
	}

	public function testFilterByMinPageSize() {
		$user = $this->getMutableTestUser();

		// 4 bytes content
		$this->editPage( 'SmallPage', 'test', 'test', NS_MAIN, $user->getAuthority() );
		// 9 bytes content
		$this->editPage( 'MediumPage', 'test test', 'test test', NS_MAIN, $user->getAuthority() );
		// 14 bytes content
		$this->editPage( 'LargePage', 'test test test', 'test test test', NS_MAIN, $user->getAuthority() );

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterByMinPageSize( 10 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 1, $rows );
		$row = $rows->fetchObject();
		$this->assertSame( 'LargePage', $row->page_title );
	}

	public function testFilterByMaxPageSize() {
		$user = $this->getMutableTestUser();

		// 4 bytes content
		$this->editPage( 'SmallPage', 'test', 'test', NS_MAIN, $user->getAuthority() );
		// 9 bytes content
		$this->editPage( 'MediumPage', 'test test', 'test test', NS_MAIN, $user->getAuthority() );
		// 14 bytes content
		$this->editPage( 'LargePage', 'test test test', 'test test test', NS_MAIN, $user->getAuthority() );

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterByMaxPageSize( 9 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 2, $rows );
		$titles = [];
		foreach ( $rows as $row ) {
			$titles[] = $row->page_title;
		}
		$this->assertContains( 'SmallPage', $titles );
		$this->assertContains( 'MediumPage', $titles );
		$this->assertNotContains( 'LargePage', $titles );
	}

	public function testFilterByMinMaxPageSize() {
		$user = $this->getMutableTestUser();

		// 2 bytes content
		$this->editPage( 'TinyPage', 'te', 'te', NS_MAIN, $user->getAuthority() );
		// 4 bytes content
		$this->editPage( 'SmallPage', 'test', 'test', NS_MAIN, $user->getAuthority() );
		// 9 bytes content
		$this->editPage( 'MediumPage', 'test test', 'test test', NS_MAIN, $user->getAuthority() );
		// 14 bytes content
		$this->editPage( 'LargePage', 'test test test', 'test test test', NS_MAIN, $user->getAuthority() );
		// 19 bytes content
		$this->editPage( 'HugePage', 'test test test test', 'test test test test', NS_MAIN, $user->getAuthority() );

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterByMinPageSize( 5 )
			->filterByMaxPageSize( 15 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 2, $rows );
		$titles = [];
		foreach ( $rows as $row ) {
			$titles[] = $row->page_title;
		}
		$this->assertNotContains( 'TinyPage', $titles );
		$this->assertNotContains( 'SmallPage', $titles );
		$this->assertContains( 'MediumPage', $titles );
		$this->assertContains( 'LargePage', $titles );
		$this->assertNotContains( 'HugePage', $titles );
	}

	public function testIgnoresNegativeMinMax() {
		$user = $this->getMutableTestUser();

		// 4 bytes content
		$this->editPage( 'SmallPage', 'test', 'test', NS_MAIN, $user->getAuthority() );
		// 9 bytes content
		$this->editPage( 'MediumPage', 'test test', 'test test', NS_MAIN, $user->getAuthority() );
		// 14 bytes content
		$this->editPage( 'LargePage', 'test test test', 'test test test', NS_MAIN, $user->getAuthority() );

		$rows = $this->newQueryBuilder( NukeQueryBuilder::TABLE_REVISION )
			->filterByMinPageSize( -1 )
			->filterByMaxPageSize( -1 )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$this->assertCount( 3, $rows );
	}

	public static function provideFilterHiddenActors(): iterable {
		foreach ( [ NukeQueryBuilder::TABLE_REVISION, NukeQueryBuilder::TABLE_RECENTCHANGES ] as $table ) {
			yield "$table, no rights" => [ $table, [], [ 'Visible' ] ];
			yield "$table, deletedhistory" => [ $table, [ 'deletedhistory' ], [ 'Visible', 'RevDeleted' ] ];
			yield "$table, deletedhistory and viewsuppressed" => [
				$table,
				[ 'deletedhistory', 'viewsuppressed' ],
				[ 'Visible', 'RevDeleted', 'Suppressed' ]
			];
			yield "$table, deletedhistory and suppressrevision" => [
				$table,
				[ 'deletedhistory', 'suppressrevision' ],
				[ 'Visible', 'RevDeleted', 'Suppressed' ]
			];
		}
	}

	/**
	 * @dataProvider provideFilterHiddenActors
	 */
	public function testFilterHiddenActors( string $table, array $rights, array $expected ) {
		$user = $this->getMutableTestUser()->getAuthority();
		$bitsByPage = [
			'Visible' => 0,
			'RevDeleted' => RevisionRecord::DELETED_USER,
			'Suppressed' => RevisionRecord::DELETED_USER | RevisionRecord::DELETED_RESTRICTED,
		];
		foreach ( $bitsByPage as $title => $bits ) {
			$revId = $this->editPage( $title, 'test', '', NS_MAIN, $user )->getNewRevision()->getId();
			$this->getDb()->newUpdateQueryBuilder()
				->update( 'revision' )
				->set( [ 'rev_deleted' => $bits ] )
				->where( [ 'rev_id' => $revId ] )
				->caller( __METHOD__ )
				->execute();
			$this->getDb()->newUpdateQueryBuilder()
				->update( 'recentchanges' )
				->set( [ 'rc_deleted' => $bits ] )
				->where( [ 'rc_this_oldid' => $revId ] )
				->caller( __METHOD__ )
				->execute();
		}

		$viewer = $this->mockRegisteredAuthorityWithPermissions( $rights );
		$rows = $this->newQueryBuilder( $table )
			->filterHiddenActors( $viewer )
			->build()
			->caller( __METHOD__ )
			->fetchResultSet();

		$titles = [];
		foreach ( $rows as $row ) {
			$titles[] = $row->page_title;
		}
		sort( $titles );
		sort( $expected );
		$this->assertSame( $expected, $titles );
	}
}
