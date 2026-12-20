<?php

namespace MediaWiki\Extension\AbuseFilter;

use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Permissions\Authority;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserIdentity;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\DBConnectionError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Factory used for constructing query expressions for filtering records in
 * the abuse_filter_log table.
 *
 * @since 1.46
 */
class AbuseLogConditionFactory {

	public const SERVICE_NAME = ServiceNames::AbuseLogConditionFactory;

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly TempUserConfig $tempUserConfig,
		private readonly CentralDBManager $centralDBManager,
		private readonly AbuseFilterPermissionManager $afPermissionManager,
		private readonly FilterLookup $filterLookup,
	) {
	}

	/**
	 * Returns the conditions that remove the log entries of filters that the authority cannot see.
	 * These are the suppressed filters, and the protected filters with variables that the authority
	 * cannot see. This must agree with {@see AbuseFilterPermissionManager::canSeeHitsOfFilter()}.
	 *
	 * @since 1.48
	 * @return IExpression[]
	 */
	public function getFilterVisibilityConds( Authority $authority ): array {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$conds = [];

		$localIds = $this->getHiddenFilterIds( $dbr, $authority );
		if ( $localIds ) {
			$conds[] = $dbr->expr( 'afl_global', '!=', 0 )
				->or( 'afl_filter_id', '!=', $localIds );
		}

		try {
			$globalIds = $this->getHiddenFilterIds( $this->centralDBManager->getReplicaDatabase(), $authority );
			if ( $globalIds ) {
				$conds[] = $dbr->expr( 'afl_global', '!=', 1 )
					->or( 'afl_filter_id', '!=', $globalIds );
			}
		} catch ( CentralDBNotAvailableException | DBConnectionError ) {
			// The central database is not configured or not available. We do not know which global
			// filters are restricted, so remove all entries of global filters.
			$conds[] = $dbr->expr( 'afl_global', '=', 0 );
		}

		return $conds;
	}

	/**
	 * Get the IDs of the suppressed and protected filters in the given database (local or central)
	 * with log entries that the authority cannot see.
	 *
	 * @return int[]
	 */
	private function getHiddenFilterIds( IReadableDatabase $filterDbr, Authority $authority ): array {
		$canViewSuppressed = $this->afPermissionManager->canViewSuppressed( $authority );
		// Without the general right, the authority cannot see any protected filter.
		$canViewSomeProtected = $this->afPermissionManager->canViewProtectedVariables( $authority, [] )->isGood();

		// With the general right, the rules of each protected filter are needed for the check of its
		// variables. Load them in this query, and not with one query for each filter.
		$queryBuilder = $canViewSomeProtected
			? $this->filterLookup->getAbuseFilterQueryBuilder( $filterDbr )
			: $filterDbr->newSelectQueryBuilder()->select( [ 'af_id', 'af_hidden' ] )->from( 'abuse_filter' );

		// List all restricted filters and use their IDs as a condition. The number of suppressed
		// and protected filters on a wiki must stay small enough that this query is not expensive.
		$res = $queryBuilder
			->where( $filterDbr->bitAnd(
				'af_hidden', Flags::FILTER_SUPPRESSED | Flags::FILTER_USES_PROTECTED_VARS
			) . ' != 0' )
			->caller( __METHOD__ )
			->fetchResultSet();

		$ids = [];
		foreach ( $res as $row ) {
			$id = (int)$row->af_id;
			$isSuppressed = (bool)( $row->af_hidden & Flags::FILTER_SUPPRESSED );
			$isProtected = (bool)( $row->af_hidden & Flags::FILTER_USES_PROTECTED_VARS );

			if ( $isSuppressed && !$canViewSuppressed ) {
				$ids[] = $id;
				continue;
			}

			if ( $isProtected ) {
				$canSeeProtectedFilter = $canViewSomeProtected &&
					$this->afPermissionManager->canSeeHitsOfFilter(
						$authority,
						// The actions of the filter are not needed here.
						$this->filterLookup->filterFromRow( $row, [] )
					);
				if ( !$canSeeProtectedFilter ) {
					$ids[] = $id;
				}
			}
		}
		return $ids;
	}

	/**
	 * Returns an expression for filtering out log entries not associated with a
	 * given IP or IP range.
	 *
	 * The condition selects the following records:
	 *
	 * - Log entries associated with legacy IP actors whose IP is $address.
	 *   Please note that, if $address is an IP range, legacy IP actors whose
	 *   IPs are included within said range would NOT be included (that is,
	 *   range lookups of anonymous legacy IP users are not supported).
	 *
	 * - Log entries associated with temporary accounts using the IP provided in
	 *   $address or, if $address is an IP range, using an IP included within
	 *   said range.
	 *
	 * @param string $address IP address or range to filter by
	 */
	public function getUserFilterByIPAddress( string $address ): ?IExpression {
		// Lookup for log entries associated with temp accounts where the
		// IP matches the value provided (lookups for a single IP) or is
		// included in the range provided (lookups for an IP range).

		[ $rangeStart, $rangeEnd ] = IPUtils::parseRange( $address );

		if ( $rangeStart === false ) {
			// When the range is invalid, both $rangeStart and $rangeEnd
			// fill be false: Return early in that case
			return null;
		}

		$dbr = $this->dbProvider->getReplicaDatabase();
		$tempAccountsMatchExpression = $this->tempUserConfig->getMatchCondition(
			$dbr,
			'afl_user_text',
			IExpression::LIKE
		);

		if ( $rangeStart === $rangeEnd ) {
			// If rangeStart is equal to rangeEnd, the target is actually an IP
			// hex: Return temporary accounts or anonymous users matching the IP
			$readableIPAddress = IPUtils::formatHex( $rangeStart );

			return $dbr->orExpr( [
				$dbr->expr( 'afl_ip_hex', '=', $rangeStart )
					->andExpr( $tempAccountsMatchExpression ),
				$dbr->expr( 'afl_user_text', '=', $readableIPAddress )
					->and( 'afl_user', '=', 0 )
			] );
		}

		// parseRange() return false for both values if the input is invalid,
		// both values set to the same IP it $address is a single IP, or
		// different values if the input was indeed a valid IP range.
		//
		// For the latter case, query for temporary accounts that used any IP in
		// that range, as range lookups of anonymous edits aren't supported.

		return $dbr
			->expr( 'afl_ip_hex', '>=', $rangeStart )
			->and( 'afl_ip_hex', '<=', $rangeEnd )
			->andExpr( $tempAccountsMatchExpression );
	}

	/**
	 * Returns a query condition for filtering out log entries not associated
	 * with the provided user.
	 *
	 * Note that both the ID and username are used: For local users, the caller
	 * needs to know the local user's ID; for external users, the caller should
	 * provide the user ID as zero.
	 *
	 * @param UserIdentity $userIdentity User to filter by
	 * @return array List of conditions
	 */
	public function getUserFilterByUserIdentity(
		UserIdentity $userIdentity
	): array {
		if ( IPUtils::isIPAddress( $userIdentity->getName() ) ) {
			return [
				'afl_user' => $userIdentity->getId(),
				'afl_user_text' => $userIdentity->getName(),
			];
		} else {
			// afl_user is always 0 for unsaved account creation attempts (T213982).
			// Include such logs even if the account has already been created after
			// the trigger, as long as the username matches.
			$dbr = $this->dbProvider->getReplicaDatabase();
			return [
				$dbr->orExpr( [
					'afl_user' => $userIdentity->getId(),
					$dbr->andExpr( [
						'afl_user' => 0,
						'afl_action' => [ 'createaccount', 'autocreateaccount' ],
					] ),
				] ),
				'afl_user_text' => $userIdentity->getName(),
			];
		}
	}
}
