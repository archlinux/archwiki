<?php

namespace MediaWiki\Extension\AbuseFilter;

use InvalidArgumentException;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Session\Session;
use MediaWiki\Session\SessionManager;
use Wikimedia\Rdbms\LBFactory;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * This service allows "linking" the edit filter hook and the page save hook
 */
class EditRevUpdater {
	public const SERVICE_NAME = ServiceNames::EditRevUpdater;

	private const WARN_LOG_ALIVE_TTL = 600;

	/** @var WikiPage|null */
	private $wikiPage;

	private ?Session $session = null;

	/**
	 * @var array<string,array{local:int[],global:int[]}> IDs of logged filters
	 * like [ page title => [ 'local' => [ids], 'global' => [ids] ] ].
	 */
	private $logIds = [];

	public function __construct(
		private readonly CentralDBManager $centralDBManager,
		private readonly RevisionLookup $revisionLookup,
		private readonly LBFactory $lbFactory,
		private readonly string $wikiID
	) {
	}

	public function setSession( Session $session ): void {
		$this->session = $session;
	}

	private function getSession(): Session {
		return $this->session ?? SessionManager::getGlobalSession();
	}

	/**
	 * Set the WikiPage object used for the ongoing edit
	 */
	public function setLastEditPage( WikiPage $page ): void {
		$this->wikiPage = $page;
	}

	/**
	 * Clear the WikiPage object used for the ongoing edit
	 */
	public function clearLastEditPage(): void {
		$this->wikiPage = null;
	}

	/**
	 * @param LinkTarget $target
	 * @param array{local:int[],global:int[]} $logIds
	 */
	public function setLogIdsForTarget( LinkTarget $target, array $logIds ): void {
		$this->assertValidLogIds( $logIds );
		$key = $this->getCacheKey( $target );
		$this->logIds[$key] = $logIds;
	}

	/**
	 * @param LinkTarget $target
	 * @param array{local:int[],global:int[]} $logIds
	 */
	public function addPendingWarnLogIds( LinkTarget $target, array $logIds ): void {
		$this->assertValidLogIds( $logIds );
		$session = $this->getSession();
		$session->persist();
		$sessionKey = $this->getWarnLogSessionKey( $target );
		$now = ConvertibleTimestamp::time();
		$existing = $session->get( $sessionKey );
		if ( !is_array( $existing ) || $now - (int)( $existing['time'] ?? 0 ) > self::WARN_LOG_ALIVE_TTL ) {
			$existing = [ 'local' => [], 'global' => [] ];
		}
		$session->set( $sessionKey, [
			'time' => $now,
			'local' => array_values( array_unique( array_merge( $existing['local'] ?? [], $logIds['local'] ) ) ),
			'global' => array_values( array_unique( array_merge( $existing['global'] ?? [], $logIds['global'] ) ) ),
		] );
	}

	/**
	 * @param WikiPage $wikiPage
	 * @param RevisionRecord $revisionRecord
	 * @return bool Whether the DB was updated
	 */
	public function updateRev( WikiPage $wikiPage, RevisionRecord $revisionRecord ): bool {
		if (
			$this->wikiPage === null ||
			!$this->wikiPage->isSamePageAs( $wikiPage )
		) {
			// This isn't the edit $this->logIds was set for
			$this->logIds = [];
			return false;
		}

		$target = $wikiPage->getTitle();
		$key = $this->getCacheKey( $target );
		$logs = $this->logIds[ $key ] ?? [ 'local' => [], 'global' => [] ];

		$session = $this->getSession();
		$sessionKey = $this->getWarnLogSessionKey( $target );
		$warnLogs = $session->get( $sessionKey );
		$hasWarnLogs = is_array( $warnLogs );
		if ( $hasWarnLogs ) {
			if ( ConvertibleTimestamp::time() - (int)( $warnLogs['time'] ?? 0 ) <= self::WARN_LOG_ALIVE_TTL ) {
				$logs['local'] = array_values( array_unique( array_merge(
					$logs['local'],
					$warnLogs['local'] ?? []
				) ) );
				$logs['global'] = array_values( array_unique( array_merge(
					$logs['global'],
					$warnLogs['global'] ?? []
				) ) );
			} else {
				$session->remove( $sessionKey );
				$hasWarnLogs = false;
			}
		}

		if ( !$logs['local'] && !$logs['global'] ) {
			$this->logIds = [];
			return false;
		}

		// Ignore null edit.
		$parentRevId = $revisionRecord->getParentId();
		if ( $parentRevId !== null ) {
			$parentRev = $this->revisionLookup->getRevisionById( $parentRevId );
			if ( $parentRev && $revisionRecord->hasSameContent( $parentRev ) ) {
				$this->logIds = [];
				return false;
			}
		}

		$this->clearLastEditPage();
		if ( $hasWarnLogs ) {
			$session->remove( $sessionKey );
		}

		$ret = false;
		if ( $logs[ 'local' ] ) {
			$dbw = $this->lbFactory->getPrimaryDatabase();
			$dbw->newUpdateQueryBuilder()
				->update( 'abuse_filter_log' )
				->set( [ 'afl_rev_id' => $revisionRecord->getId() ] )
				->where( [ 'afl_id' => $logs['local'] ] )
				->caller( __METHOD__ )
				->execute();
			$ret = true;
		}

		if ( $logs[ 'global' ] ) {
			$fdb = $this->centralDBManager->getConnection( DB_PRIMARY );
			$fdb->newUpdateQueryBuilder()
				->update( 'abuse_filter_log' )
				->set( [ 'afl_rev_id' => $revisionRecord->getId() ] )
				->where( [ 'afl_id' => $logs['global'], 'afl_wiki' => $this->wikiID ] )
				->caller( __METHOD__ )
				->execute();
			$ret = true;
		}
		return $ret;
	}

	/**
	 * @param array $logIds
	 */
	private function assertValidLogIds( array $logIds ): void {
		if ( count( $logIds ) !== 2 || array_diff( array_keys( $logIds ), [ 'local', 'global' ] ) ) {
			throw new InvalidArgumentException( 'Wrong keys; got: ' . implode( ', ', array_keys( $logIds ) ) );
		}
	}

	private function getCacheKey( LinkTarget $target ): string {
		return $target->getNamespace() . '|' . $target->getText();
	}

	private function getWarnLogSessionKey( LinkTarget $target ): string {
		return 'abusefilter-warn-log-ids-' . md5( $this->getCacheKey( $target ) );
	}
}
