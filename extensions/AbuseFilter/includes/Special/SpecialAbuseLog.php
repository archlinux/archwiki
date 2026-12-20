<?php

namespace MediaWiki\Extension\AbuseFilter\Special;

use InvalidArgumentException;
use MediaWiki\Diff\DifferenceEngine;
use MediaWiki\Extension\AbuseFilter\AbuseFilter;
use MediaWiki\Extension\AbuseFilter\AbuseFilterPermissionManager;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\AbuseLogConditionFactory;
use MediaWiki\Extension\AbuseFilter\AbuseLoggerFactory;
use MediaWiki\Extension\AbuseFilter\CentralDBNotAvailableException;
use MediaWiki\Extension\AbuseFilter\Consequences\ConsequencesRegistry;
use MediaWiki\Extension\AbuseFilter\Filter\FilterNotFoundException;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterLookup;
use MediaWiki\Extension\AbuseFilter\GlobalNameUtils;
use MediaWiki\Extension\AbuseFilter\Pager\AbuseLogPager;
use MediaWiki\Extension\AbuseFilter\SpecsFormatter;
use MediaWiki\Extension\AbuseFilter\Variables\UnsetVariableException;
use MediaWiki\Extension\AbuseFilter\Variables\VariablesBlobStore;
use MediaWiki\Extension\AbuseFilter\Variables\VariablesFormatter;
use MediaWiki\Extension\AbuseFilter\Variables\VariablesManager;
use MediaWiki\Extension\AbuseFilter\View\HideAbuseLog;
use MediaWiki\Html\Html;
use MediaWiki\Html\ListToggle;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Linker\Linker;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\WikiMap\WikiMap;
use OOUI\ButtonInputWidget;
use stdClass;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\LBFactory;

class SpecialAbuseLog extends AbuseFilterSpecialPage {
	public const PAGE_NAME = 'AbuseLog';

	/** Visible entry */
	public const VISIBILITY_VISIBLE = 'visible';
	/** Explicitly hidden entry */
	public const VISIBILITY_HIDDEN = 'hidden';
	/** Visible entry but the associated revision is hidden */
	public const VISIBILITY_HIDDEN_IMPLICIT = 'implicit';
	/** Explicity suppressed entry due to the filter being suppressed */
	public const VISIBILITY_SUPPRESSED = 'suppressed';

	/**
	 * @var string|null The user whose AbuseLog entries are being searched
	 */
	private $mSearchUser;

	/**
	 * @var string The start time of the search period
	 */
	private $mSearchPeriodStart;

	/**
	 * @var string The end time of the search period
	 */
	private $mSearchPeriodEnd;

	/**
	 * @var string The page of which AbuseLog entries are being searched
	 */
	private $mSearchTitle;

	/**
	 * @var string The action performed by the user
	 */
	private $mSearchAction;

	/**
	 * @var string The action taken by AbuseFilter
	 */
	private $mSearchActionTaken;

	/**
	 * @var string The wiki name where we're performing the search
	 */
	private $mSearchWiki;

	/**
	 * @var string|null The filter IDs we're looking for. Either a single one, or a pipe-separated list
	 */
	private $mSearchFilter;

	/**
	 * @var string The visibility of entries we're interested in
	 */
	private $mSearchEntries;

	/**
	 * @var string The impact of the user action, i.e. if the change has been saved
	 */
	private $mSearchImpact;

	/** @var string|null The filter group to search, as defined in $wgAbuseFilterValidGroups */
	private $mSearchGroup;

	public function __construct(
		private readonly LBFactory $lbFactory,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly PermissionManager $permissionManager,
		private readonly UserIdentityLookup $userIdentityLookup,
		AbuseFilterPermissionManager $afPermissionManager,
		private readonly ConsequencesRegistry $consequencesRegistry,
		private readonly VariablesBlobStore $varBlobStore,
		private readonly SpecsFormatter $specsFormatter,
		private readonly VariablesFormatter $variablesFormatter,
		private readonly VariablesManager $varManager,
		private readonly AbuseLoggerFactory $abuseLoggerFactory,
		private readonly FilterLookup $filterLookup,
		private readonly TempUserConfig $tempUserConfig,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly AbuseLogConditionFactory $abuseLogConditionFactory
	) {
		parent::__construct( self::PAGE_NAME, $afPermissionManager );
		$this->specsFormatter->setMessageLocalizer( $this );
		$this->variablesFormatter->setMessageLocalizer( $this );
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'abusefilter-log';
	}

	/**
	 * @codeCoverageIgnore Merely declarative
	 * @inheritDoc
	 */
	public function doesWrites() {
		return true;
	}

	/**
	 * @codeCoverageIgnore Merely declarative
	 * @inheritDoc
	 */
	protected function getGroupName() {
		return 'changes';
	}

	/**
	 * Main routine
	 *
	 * $parameter string is converted into the $args array, which can come in
	 * three shapes:
	 *
	 * An array of size 2: only if the URL is like Special:AbuseLog/private/id
	 * where id is the log identifier. In this case, the private details of the
	 * log (e.g. IP address) will be shown.
	 *
	 * An array of size 1: either the URL is like Special:AbuseLog/id where
	 * the id is log identifier, in which case the details of the log except for
	 * private bits (e.g. IP address) are shown, or Special:AbuseLog/hide for hiding entries,
	 * or the URL is incomplete as in Special:AbuseLog/private (without specifying id),
	 * in which case a warning is shown to the user
	 *
	 * An array of size 0 when URL is like Special:AbuseLog or an array of size
	 * 1 when the URL is like Special:AbuseFilter/ (i.e. without anything after
	 * the slash). Otherwise, the abuse logs are shown as a list, with a search form above the list.
	 *
	 * @param string|null $parameter URL parameters
	 */
	public function execute( $parameter ) {
		$out = $this->getOutput();

		$this->addNavigationLinks( 'log' );

		$this->setHeaders();
		$this->addHelpLink( 'Extension:AbuseFilter' );
		$this->loadParameters();

		$out->disableClientCache();

		$out->addModuleStyles( 'ext.abuseFilter' );

		$this->checkPermissions();

		$args = $parameter !== null ? explode( '/', $parameter ) : [];

		if ( count( $args ) === 2 && $args[0] === 'private' ) {
			$this->showPrivateDetails( (int)$args[1] );
		} elseif ( count( $args ) === 1 && $args[0] !== '' ) {
			if ( $args[0] === 'private' ) {
				$out->addWikiMsg( 'abusefilter-invalid-request-noid' );
			} elseif ( $args[0] === 'hide' ) {
				$this->showHideView();
			} else {
				$this->showDetails( $args[0] );
			}
		} else {
			$this->outputHeader( 'abusefilter-log-summary' );
			$this->searchForm();
			$this->showList();
		}
	}

	/**
	 * @inheritDoc
	 */
	public function getShortDescription( string $path = '' ): string {
		return $this->msg( 'abusefilter-topnav-log' )->text();
	}

	/**
	 * Loads parameters from request
	 */
	public function loadParameters() {
		$request = $this->getRequest();

		$searchUsername = trim( $request->getText( 'wpSearchUser' ) );
		$userTitle = Title::newFromText( $searchUsername, NS_USER );
		$this->mSearchUser = $userTitle?->getText();
		if ( $this->getConfig()->get( 'AbuseFilterIsCentral' ) ) {
			$this->mSearchWiki = $request->getText( 'wpSearchWiki' );
		}

		$this->mSearchPeriodStart = $request->getText( 'wpSearchPeriodStart' );
		$this->mSearchPeriodEnd = $request->getText( 'wpSearchPeriodEnd' );
		$this->mSearchTitle = $request->getText( 'wpSearchTitle' );

		$this->mSearchFilter = null;
		$this->mSearchGroup = null;
		if ( $this->afPermissionManager->canSeeLogDetails( $this->getAuthority() ) ) {
			$this->mSearchFilter = $request->getText( 'wpSearchFilter' );
			if ( count( $this->getConfig()->get( 'AbuseFilterValidGroups' ) ) > 1 ) {
				$this->mSearchGroup = $request->getText( 'wpSearchGroup' );
			}
		}

		$this->mSearchAction = $request->getText( 'wpSearchAction' );
		$this->mSearchActionTaken = $request->getText( 'wpSearchActionTaken' );
		$this->mSearchEntries = $request->getText( 'wpSearchEntries' );
		$this->mSearchImpact = $request->getText( 'wpSearchImpact' );
	}

	/**
	 * @return string[]
	 */
	private function getAllFilterableActions() {
		return [
			'edit',
			'move',
			'upload',
			'stashupload',
			'delete',
			'createaccount',
			'autocreateaccount',
		];
	}

	/**
	 * Builds the search form
	 */
	public function searchForm() {
		$performer = $this->getAuthority();
		$formDescriptor = [
			'SearchUser' => [
				'label-message' => 'abusefilter-log-search-user',
				'type' => 'user',
				'ipallowed' => true,
				'iprange' => true,
				'default' => $this->mSearchUser,
			],
			'SearchPeriodStart' => [
				'label-message' => 'abusefilter-test-period-start',
				'type' => 'datetime',
				'default' => $this->mSearchPeriodStart
			],
			'SearchPeriodEnd' => [
				'label-message' => 'abusefilter-test-period-end',
				'type' => 'datetime',
				'default' => $this->mSearchPeriodEnd
			],
			'SearchTitle' => [
				'label-message' => 'abusefilter-log-search-title',
				'type' => 'title',
				'interwiki' => false,
				'default' => $this->mSearchTitle,
				'required' => false
			],
			'SearchImpact' => [
				'label-message' => 'abusefilter-log-search-impact',
				'type' => 'select',
				'options' => [
					$this->msg( 'abusefilter-log-search-impact-all' )->text() => 0,
					$this->msg( 'abusefilter-log-search-impact-saved' )->text() => 1,
					$this->msg( 'abusefilter-log-search-impact-not-saved' )->text() => 2,
				],
			],
		];
		$filterableActions = $this->getAllFilterableActions();
		$actions = array_combine( $filterableActions, $filterableActions );
		ksort( $actions );
		$actions = array_merge(
			[ $this->msg( 'abusefilter-log-search-action-any' )->text() => 'any' ],
			$actions,
			[ $this->msg( 'abusefilter-log-search-action-other' )->text() => 'other' ]
		);
		$formDescriptor['SearchAction'] = [
			'label-message' => 'abusefilter-log-search-action-label',
			'type' => 'select',
			'options' => $actions,
			'default' => 'any',
		];
		$options = [];
		foreach ( $this->consequencesRegistry->getAllActionNames() as $action ) {
			$key = $this->specsFormatter->getActionDisplay( $action );
			$options[$key] = $action;
		}
		ksort( $options );
		$options = array_merge(
			[ $this->msg( 'abusefilter-log-search-action-taken-any' )->text() => '' ],
			$options,
			[ $this->msg( 'abusefilter-log-noactions-filter' )->text() => 'noactions' ]
		);
		$formDescriptor['SearchActionTaken'] = [
			'label-message' => 'abusefilter-log-search-action-taken-label',
			'type' => 'select',
			'options' => $options,
		];
		if ( $this->afPermissionManager->canSeeHiddenLogEntries( $performer ) ) {
			$formDescriptor['SearchEntries'] = [
				'type' => 'select',
				'label-message' => 'abusefilter-log-search-entries-label',
				'options' => [
					$this->msg( 'abusefilter-log-search-entries-all' )->text() => 0,
					$this->msg( 'abusefilter-log-search-entries-hidden' )->text() => 1,
					$this->msg( 'abusefilter-log-search-entries-visible' )->text() => 2,
				],
			];
		}

		if ( $this->afPermissionManager->canSeeLogDetails( $performer ) ) {
			$groups = $this->getConfig()->get( 'AbuseFilterValidGroups' );
			if ( count( $groups ) > 1 ) {
				$options = array_merge(
					[ $this->msg( 'abusefilter-log-search-group-any' )->text() => 0 ],
					array_combine( $groups, $groups )
				);
				$formDescriptor['SearchGroup'] = [
					'label-message' => 'abusefilter-log-search-group',
					'type' => 'select',
					'options' => $options
				];
			}
			$helpmsg =
				$this->getConfig()->get( 'AbuseFilterIsCentral' ) || !$this->getConfig()->get( 'AbuseFilterCentralDB' )
					? $this->msg( 'abusefilter-log-search-filter-help-central' )->escaped()
					: $this->msg( 'abusefilter-log-search-filter-help' )
						->params( GlobalNameUtils::GLOBAL_FILTER_PREFIX )->escaped();
			$formDescriptor['SearchFilter'] = [
				'label-message' => 'abusefilter-log-search-filter',
				'type' => 'text',
				'default' => $this->mSearchFilter,
				'help' => $helpmsg
			];
		}
		if ( $this->getConfig()->get( 'AbuseFilterIsCentral' ) ) {
			// @todo Add free form input for wiki name. Would be nice to generate
			// a select with unique names in the db at some point.
			$formDescriptor['SearchWiki'] = [
				'label-message' => 'abusefilter-log-search-wiki',
				'type' => 'text',
				'default' => $this->mSearchWiki,
			];
		}

		HTMLForm::factory( 'ooui', $formDescriptor, $this->getContext() )
			->setWrapperLegendMsg( 'abusefilter-log-search' )
			->setSubmitTextMsg( 'abusefilter-log-search-submit' )
			->setMethod( 'get' )
			->setId( 'abusefilter-log-search' )
			->setCollapsibleOptions( true )
			->prepareForm()
			->displayForm( false );
	}

	private function showHideView() {
		$view = new HideAbuseLog(
			$this->lbFactory,
			$this->afPermissionManager,
			$this->getContext(),
			$this->getLinkRenderer(),
			$this->linkBatchFactory,
			$this->permissionManager,
			$this->filterLookup,
			$this->varBlobStore,
			self::PAGE_NAME
		);
		$view->show();
	}

	/**
	 * Shows the results list
	 */
	public function showList() {
		$out = $this->getOutput();
		$performer = $this->getAuthority();

		// Generate conditions list.
		$dbr = $this->lbFactory->getReplicaDatabase();
		$conds = array_merge(
			$this->getUserFilter( $performer, $this->mSearchUser ),
			$this->abuseLogConditionFactory->getFilterVisibilityConds( $performer )
		);

		if ( $this->mSearchPeriodStart ) {
			$conds[] = $dbr->expr( 'afl_timestamp', '>=',
				$dbr->timestamp( strtotime( $this->mSearchPeriodStart ) ) );
		}

		if ( $this->mSearchPeriodEnd ) {
			$conds[] = $dbr->expr( 'afl_timestamp', '<=',
				$dbr->timestamp( strtotime( $this->mSearchPeriodEnd ) ) );
		}

		if ( $this->mSearchWiki ) {
			if ( $this->mSearchWiki === WikiMap::getCurrentWikiDbDomain()->getId() ) {
				$conds['afl_wiki'] = null;
			} else {
				$conds['afl_wiki'] = $this->mSearchWiki;
			}
		}

		$groupFilters = [];
		if ( $this->mSearchGroup ) {
			$groupFilters = $dbr->newSelectQueryBuilder()
				->select( 'af_id' )
				->from( 'abuse_filter' )
				->where( [ 'af_group' => $this->mSearchGroup ] )
				->caller( __METHOD__ )
				->fetchFieldValues();
		}

		$searchFilters = [];
		if ( $this->mSearchFilter ) {
			$rawFilters = array_map( 'trim', explode( '|', $this->mSearchFilter ) );
			// Map of [ [ id, global ], ... ]
			$filtersList = [];
			$foundInvalid = false;
			foreach ( $rawFilters as $filter ) {
				try {
					$filtersList[] = GlobalNameUtils::splitGlobalName( $filter );
				} catch ( InvalidArgumentException ) {
					$foundInvalid = true;
					continue;
				}
			}

			// Initialize flags for warning messages about filters excluded due to permissions
			$excludedDueToSuppression = false;
			$excludedDueToHidden = false;
			$excludedDueToProtected = false;

			// Evaluate the user's permissions
			// We can't evaluate their protected variable permissions as it could be different between filter objects
			$canViewSuppressed = $this->afPermissionManager->canViewSuppressed( $performer );
			$canViewPrivate = $this->afPermissionManager->canViewPrivateFiltersLogs( $performer );

			// Iterate over the filters the user is searching for.
			// Remove filters from the list if the user lacks permissions to see their logs
			// based on suppression, hidden status, or protected status.
			foreach ( $filtersList as $index => $filterData ) {
				try {
					// Use the injected filterLookup service
					$filter = $this->filterLookup->getFilter( ...$filterData );
				} catch ( FilterNotFoundException | CentralDBNotAvailableException ) {
					// Filter ID is invalid or filter doesn't exist, or $wgAbuseFilterCentralDB is not configured
					unset( $filtersList[$index] );
					$foundInvalid = true;
					continue;
				}

				// 1. Check for suppression
				if ( $filter->isSuppressed() && !$canViewSuppressed ) {
					unset( $filtersList[$index] );
					$excludedDueToSuppression = true;
					continue;
				}

				// 2. Check if filter is hidden (private)
				if ( $filter->isHidden() && !$canViewPrivate ) {
					unset( $filtersList[$index] );
					$excludedDueToHidden = true;
					continue;
				}

				// 3. Check if filter is protected and user lacks permission for its variables
				if (
					$filter->isProtected() &&
					!$this->afPermissionManager->canViewProtectedVariablesInFilter( $performer, $filter )->isGood()
				) {
					unset( $filtersList[$index] );
					$excludedDueToProtected = true;
					continue;
				}
			}

			// Add warning messages if any filters were excluded due to specific permission restrictions
			if ( $excludedDueToSuppression ) {
				$out->addWikiMsg( 'abusefilter-log-suppressed-not-included' );
			}
			// Note: The message for "hidden" is 'abusefilter-log-private-not-included'
			if ( $excludedDueToHidden ) {
				$out->addWikiMsg( 'abusefilter-log-private-not-included' );
			}
			if ( $excludedDueToProtected ) {
				$out->addWikiMsg( 'abusefilter-log-protected-not-included' );
			}

			// Continue with building the list of filters to search and warning for invalid IDs

			if ( $foundInvalid ) {
				$out->addModuleStyles( 'mediawiki.codex.messagebox.styles' );
				// @todo Tell what the invalid IDs are
				$out->addHTML(
					Html::rawElement(
						'p',
						[],
						Html::warningBox( $this->msg( 'abusefilter-log-invalid-filter' )->escaped() )
					)
				);
			}

			foreach ( $filtersList as $filterData ) {
				$searchFilters[] = GlobalNameUtils::buildGlobalName( ...$filterData );
			}
		}

		$searchIDs = null;
		if ( $this->mSearchGroup && !$this->mSearchFilter ) {
			$searchIDs = $groupFilters;
		} elseif ( !$this->mSearchGroup && $this->mSearchFilter ) {
			$searchIDs = $searchFilters;
		} elseif ( $this->mSearchGroup && $this->mSearchFilter ) {
			$searchIDs = array_intersect( $groupFilters, $searchFilters );
		}

		if ( $searchIDs !== null ) {
			if ( !count( $searchIDs ) ) {
				$out->addWikiMsg( 'abusefilter-log-noresults' );
				return;
			}

			$filterConds = [ 'local' => [], 'global' => [] ];
			foreach ( $searchIDs as $filter ) {
				[ $filterID, $isGlobal ] = GlobalNameUtils::splitGlobalName( $filter );
				$key = $isGlobal ? 'global' : 'local';
				$filterConds[$key][] = $filterID;
			}
			$filterWhere = [];
			if ( $filterConds['local'] ) {
				$filterWhere[] = $dbr->andExpr( [
					'afl_global' => 0,
					'afl_filter_id' => $filterConds['local'],
				] );
			}
			if ( $filterConds['global'] ) {
				$filterWhere[] = $dbr->andExpr( [
					'afl_global' => 1,
					'afl_filter_id' => $filterConds['global'],
				] );
			}
			$conds[] = $dbr->orExpr( $filterWhere );
		}

		$searchTitle = Title::newFromText( $this->mSearchTitle );
		if ( $searchTitle ) {
			$conds['afl_namespace'] = $searchTitle->getNamespace();
			$conds['afl_title'] = $searchTitle->getDBkey();
		}

		if ( $this->afPermissionManager->canSeeHiddenLogEntries( $performer ) ) {
			if ( $this->mSearchEntries === '1' ) {
				$conds['afl_deleted'] = 1;
			} elseif ( $this->mSearchEntries === '2' ) {
				$conds['afl_deleted'] = 0;
			}
		}

		if ( $this->mSearchImpact === '1' ) {
			$conds[] = $dbr->expr( 'afl_rev_id', '!=', null );
		} elseif ( $this->mSearchImpact === '2' ) {
			$conds[] = $dbr->expr( 'afl_rev_id', '=', null );
		}

		if ( $this->mSearchActionTaken ) {
			if ( in_array( $this->mSearchActionTaken, $this->consequencesRegistry->getAllActionNames() ) ) {
				$conds[] = AbuseFilter::findInSet( $dbr, 'afl_actions', $this->mSearchActionTaken );
			} elseif ( $this->mSearchActionTaken === 'noactions' ) {
				$conds['afl_actions'] = '';
			}
		}

		if ( $this->mSearchAction ) {
			$filterableActions = $this->getAllFilterableActions();
			if ( in_array( $this->mSearchAction, $filterableActions ) ) {
				$conds['afl_action'] = $this->mSearchAction;
			} elseif ( $this->mSearchAction === 'other' ) {
				$conds[] = $dbr->expr( 'afl_action', '!=', $filterableActions );
			}
		}

		$pager = new AbuseLogPager(
			$this->getContext(),
			$this->getLinkRenderer(),
			$conds,
			$this->linkBatchFactory,
			$this->permissionManager,
			$this->afPermissionManager,
			$this->filterLookup,
			$this->varBlobStore,
			$this->getName()
		);
		$pager->doQuery();
		$result = $pager->getResult();

		$form = Html::rawElement(
			'form',
			[
				'method' => 'GET',
				'action' => $this->getPageTitle( 'hide' )->getLocalURL()
			],
			$this->getDeleteButton() . $this->getListToggle() .
				Html::rawElement( 'ul', [ 'class' => 'plainlinks' ], $pager->getBody() ) .
				$this->getListToggle() . $this->getDeleteButton()
		);

		if ( $result && $result->numRows() !== 0 ) {
			$out->addModuleStyles( 'mediawiki.interface.helpers.styles' );
			$out->addHTML( $pager->getNavigationBar() . $form . $pager->getNavigationBar() );
		} else {
			$out->addWikiMsg( 'abusefilter-log-noresults' );
		}
	}

	/**
	 * Returns the HTML for a button to hide selected entries
	 *
	 * @return string|ButtonInputWidget
	 */
	private function getDeleteButton() {
		if ( !$this->afPermissionManager->canHideAbuseLog( $this->getAuthority() ) ) {
			return '';
		}
		return new ButtonInputWidget( [
			'label' => $this->msg( 'abusefilter-log-hide-entries' )->text(),
			'type' => 'submit'
		] );
	}

	/**
	 * Get the All / Invert / None options provided by
	 * ToggleList.php to mass select the checkboxes.
	 *
	 * @return string
	 */
	private function getListToggle() {
		if ( !$this->afPermissionManager->canHideAbuseLog( $this->getUser() ) ) {
			return '';
		}
		return ( new ListToggle( $this->getOutput() ) )->getHtml();
	}

	/**
	 * @param string|int $id
	 * @suppress SecurityCheck-SQLInjection
	 */
	public function showDetails( $id ) {
		$out = $this->getOutput();
		$performer = $this->getAuthority();

		$pager = new AbuseLogPager(
			$this->getContext(),
			$this->getLinkRenderer(),
			[],
			$this->linkBatchFactory,
			$this->permissionManager,
			$this->afPermissionManager,
			$this->filterLookup,
			$this->varBlobStore,
			$this->getName()
		);

		[
			'tables' => $tables,
			'fields' => $fields,
			'join_conds' => $join_conds,
		] = $pager->getQueryInfo();

		$dbr = $this->lbFactory->getReplicaDatabase();
		$row = $dbr->newSelectQueryBuilder()
			->tables( $tables )
			->fields( $fields )
			->where( [ 'afl_id' => $id ] )
			->caller( __METHOD__ )
			->joinConds( $join_conds )
			->fetchRow();

		if ( !$row ) {
			$out->addWikiMsg( 'abusefilter-log-nonexistent' );
			return;
		}

		$error = null;
		$filterID = $row->afl_filter_id;
		$global = $row->afl_global;

		try {
			$filter = $this->filterLookup->getFilter( $filterID, $global );
		} catch ( CentralDBNotAvailableException ) {
			// Conservatively assume that it's hidden and protected, like in AbuseLogPager::doFormatRow
			$filter = MutableFilter::newDefault();
			$filter->setHidden( true );
			$filter->setProtected( true );
		}

		if ( !$this->afPermissionManager->canSeeHitOfFilterIgnoringVariables( $performer, $filter ) ) {
			// The list does not show this entry. Do not show that it exists.
			$out->addWikiMsg( 'abusefilter-log-nonexistent' );
			return;
		}

		if ( !$this->afPermissionManager->canSeeLogDetailsForFilter( $performer, $filter ) ) {
			$error = 'abusefilter-log-cannot-see-details';
		} else {
			$visibility = self::getEntryVisibilityForUser( $row, $performer, $this->afPermissionManager );
			if ( $visibility === self::VISIBILITY_HIDDEN ) {
				$error = 'abusefilter-log-details-hidden';
			} elseif ( $visibility === self::VISIBILITY_HIDDEN_IMPLICIT ) {
				$error = 'abusefilter-log-details-hidden-implicit';
			} elseif ( $visibility === self::VISIBILITY_SUPPRESSED ) {
				$error = 'abusefilter-log-details-suppressed';
			}
		}

		if ( $error ) {
			$out->addWikiMsg( $error );
			return;
		}

		// Load data
		$vars = $this->varBlobStore->loadVarDump( $row );
		$varsArray = $this->varManager->dumpAllVars( $vars, $this->afPermissionManager->getProtectedVariables() );

		// Prevent users seeing logs which contain protected variables that the user cannot see.
		if ( $filter->isProtected() ) {
			$permStatus = $this->afPermissionManager->canViewProtectedVariables(
				$performer, array_keys( $vars->getVars() )
			);
			if ( !$permStatus->isGood() ) {
				if ( $permStatus->getPermission() ) {
					$out->addWikiMsg( $this->msg(
						'abusefilter-examine-error-protected-due-to-permission',
						$this->msg( "action-{$permStatus->getPermission()}" )->plain()
					) );
					return;
				}

				// Add any messages in the status after a generic error message.
				$additional = '';
				foreach ( $permStatus->getMessages() as $message ) {
					$additional .= $this->msg( $message )->parseAsBlock();
				}

				$out->addWikiMsg( $this->msg( 'abusefilter-examine-error-protected' )->rawParams( $additional ) );
				return;
			}

			$userAuthority = $this->getAuthority();
			$protectedVariableValuesShown = [];
			foreach ( $this->afPermissionManager->getProtectedVariables() as $protectedVariable ) {
				if ( isset( $varsArray[$protectedVariable] ) ) {
					$protectedVariableValuesShown[] = $protectedVariable;
				}
			}

			if ( count( $protectedVariableValuesShown ) ) {
				$this->checkReadOnly();

				$logger = $this->abuseLoggerFactory->getProtectedVarsAccessLogger();
				$logger->logViewProtectedVariableValue(
					$userAuthority->getUser(),
					$varsArray['user_name'] ?? $varsArray['account_name'],
					$protectedVariableValuesShown
				);
			}
		}

		$output = Html::element(
			'legend',
			[],
			$this->msg( 'abusefilter-log-details-legend' )
				->params( $this->getLanguage()->formatNumNoSeparators( $id ) )
				->text()
		);
		$output .= Html::rawElement( 'p', [], $pager->doFormatRow( $row, false ) );
		$out->addJsConfigVars( 'wgAbuseFilterVariables', $varsArray );
		$out->addModuleStyles( 'mediawiki.interface.helpers.styles' );

		// Diff, if available
		if ( $row->afl_action === 'edit' ) {
			// Guard for exception because these variables may be unset in case of data corruption (T264513)
			// No need to lazy-load as these come from a DB dump.
			try {
				$old_wikitext = $vars->getComputedVariable( 'old_wikitext' )->toString();
			} catch ( UnsetVariableException ) {
				$old_wikitext = '';
			}
			try {
				$new_wikitext = $vars->getComputedVariable( 'new_wikitext' )->toString();
			} catch ( UnsetVariableException ) {
				$new_wikitext = '';
			}

			$diffEngine = new DifferenceEngine( $this->getContext() );

			$diffEngine->showDiffStyle();

			$formattedDiff = $diffEngine->addHeader(
				$diffEngine->generateTextDiffBody( $old_wikitext, $new_wikitext ),
				'', ''
			);

			$output .=
				Html::rawElement(
					'h3',
					[],
					$this->msg( 'abusefilter-log-details-diff' )->parse()
				);

			$output .= $formattedDiff;
		}

		$output .= Html::element( 'h3', [], $this->msg( 'abusefilter-log-details-vars' )->text() );

		// Build a table.
		$output .= $this->variablesFormatter->buildVarDumpTable( $vars );

		if ( $this->afPermissionManager->canSeePrivateDetails( $performer ) ) {
			$formDescriptor = [
				'Reason' => [
					'label-message' => 'abusefilter-view-privatedetails-reason',
					'type' => 'text',
					'size' => 45,
				],
			];

			$htmlForm = HTMLForm::factory( 'ooui', $formDescriptor, $this->getContext() );
			$htmlForm->setTitle( $this->getPageTitle( 'private/' . $id ) )
				->setWrapperLegendMsg( 'abusefilter-view-privatedetails-legend' )
				->setSubmitTextMsg( 'abusefilter-view-privatedetails-submit' )
				->prepareForm();

			$output .= $htmlForm->getHTML( false );
		}

		$out->addHTML( Html::rawElement( 'fieldset', [], $output ) );
	}

	/**
	 * Helper function to select a row with private details and some more context
	 * for an AbuseLog entry.
	 *
	 * @deprecated Since 1.45. Use {@link AbuseFilterLogDetailsLookup::getIPForAbuseFilterLog} instead.
	 * @param Authority $authority The user who's trying to view the row
	 * @param int $id The ID of the log entry
	 * @return Status<stdClass> A status object with the requested row stored in the value property,
	 *  or an error and no row.
	 */
	public static function getPrivateDetailsRow( Authority $authority, $id ) {
		$afLogPrivateDetailsLookup = AbuseFilterServices::getLogDetailsLookup();

		$ipForAbuseFilterLogStatus = $afLogPrivateDetailsLookup->getIPForAbuseFilterLog( $authority, $id );
		if ( !$ipForAbuseFilterLogStatus->isGood() ) {
			return Status::wrap( $ipForAbuseFilterLogStatus );
		}

		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$row = $dbr->newSelectQueryBuilder()
			->select( [ 'afl_id', 'afl_user_text', 'afl_filter_id', 'afl_global', 'afl_timestamp' ] )
			->from( 'abuse_filter_log' )
			->where( [ 'afl_id' => $id ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			return Status::newFatal( 'abusefilter-log-nonexistent' );
		}

		// Append the afl_ip to the row
		$row->afl_ip = $ipForAbuseFilterLogStatus->getValue();

		// Append details about the filter to the row.
		$filter = AbuseFilterServices::getFilterLookup()->getFilter( $row->afl_filter_id, $row->afl_global );
		$row->af_id = (string)$filter->getId();
		$row->af_public_comments = $filter->getName();
		$row->af_hidden = $filter->getPrivacyLevel();

		return Status::newGood( $row );
	}

	/**
	 * Builds an HTML table with the private details for a given abuseLog entry.
	 *
	 * @param stdClass $row The row, as returned by self::getPrivateDetailsRow()
	 * @return string The HTML output
	 */
	private function buildPrivateDetailsTable( $row ) {
		$output = '';

		// Log ID
		$linkRenderer = $this->getLinkRenderer();
		$output .=
			Html::rawElement( 'tr', [],
				Html::element( 'td',
					[ 'style' => 'width: 30%;' ],
					$this->msg( 'abusefilter-log-details-id' )->text()
				) .
				Html::rawElement( 'td', [], $linkRenderer->makeKnownLink(
					$this->getPageTitle( $row->afl_id ),
					$this->getLanguage()->formatNumNoSeparators( $row->afl_id )
				) )
			);

		// Timestamp
		$output .=
			Html::rawElement( 'tr', [],
				Html::element( 'td',
					[ 'style' => 'width: 30%;' ],
					$this->msg( 'abusefilter-edit-builder-vars-timestamp-expanded' )->text()
				) .
				Html::element( 'td',
					[],
					$this->getLanguage()->userTimeAndDate( $row->afl_timestamp, $this->getUser() )
				)
			);

		// User
		$output .=
			Html::rawElement( 'tr', [],
				Html::element( 'td',
					[ 'style' => 'width: 30%;' ],
					$this->msg( 'abusefilter-edit-builder-vars-user-name' )->text()
				) .
				Html::element( 'td',
					[],
					$row->afl_user_text
				)
			);

		// Filter ID
		$output .=
			Html::rawElement( 'tr', [],
				Html::element( 'td',
					[ 'style' => 'width: 30%;' ],
					$this->msg( 'abusefilter-list-id' )->text()
				) .
				Html::rawElement( 'td', [], $linkRenderer->makeKnownLink(
					SpecialPage::getTitleFor( 'AbuseFilter', $row->af_id ),
					$this->getLanguage()->formatNum( $row->af_id )
				) )
			);

		// Filter description
		$output .=
			Html::rawElement( 'tr', [],
				Html::element( 'td',
					[ 'style' => 'width: 30%;' ],
					$this->msg( 'abusefilter-list-public' )->text()
				) .
				Html::element( 'td',
					[],
					$row->af_public_comments
				)
			);

		// IP address
		if ( $row->afl_ip !== '' ) {
			if ( $this->extensionRegistry->isLoaded( 'CheckUser' ) &&
				$this->permissionManager->userHasRight( $this->getUser(), 'checkuser' )
			) {
				$CULink = '&nbsp;&middot;&nbsp;' . $linkRenderer->makeKnownLink(
					SpecialPage::getTitleFor(
						'CheckUser',
						$row->afl_ip
					),
					$this->msg( 'abusefilter-log-details-checkuser' )->text()
				);
			} else {
				$CULink = '';
			}
			$output .=
				Html::rawElement( 'tr', [],
					Html::element( 'td',
						[ 'style' => 'width: 30%;' ],
						$this->msg( 'abusefilter-log-details-ip' )->text()
					) .
					Html::rawElement(
						'td',
						[],
						$linkRenderer->makeUserLink( new UserIdentityValue( 0, $row->afl_ip ), $this->getContext() )
							. Linker::userToolLinks( 0, $row->afl_ip, true )
							. $CULink
					)
				);
		} else {
			$output .=
				Html::rawElement( 'tr', [],
					Html::element( 'td',
						[ 'style' => 'width: 30%;' ],
						$this->msg( 'abusefilter-log-details-ip' )->text()
					) .
					Html::element(
						'td',
						[],
						$this->msg( 'abusefilter-log-ip-not-available' )->text()
					)
				);
		}

		return Html::rawElement( 'fieldset', [],
			Html::element( 'legend', [],
				$this->msg( 'abusefilter-log-details-privatedetails' )->text()
			) .
			Html::rawElement( 'table',
				[
					'class' => 'wikitable mw-abuselog-private',
					'style' => 'width: 80%;'
				],
				Html::rawElement( 'thead', [],
					Html::rawElement( 'tr', [],
						Html::element( 'th', [],
							$this->msg( 'abusefilter-log-details-var' )->text()
						) .
						Html::element( 'th', [],
							$this->msg( 'abusefilter-log-details-val' )->text()
						)
					)
				) .
				Html::rawElement( 'tbody', [], $output )
			)
		);
	}

	/**
	 * @param int $id
	 * @return void
	 */
	public function showPrivateDetails( $id ) {
		$out = $this->getOutput();
		$user = $this->getUser();

		if ( !$this->afPermissionManager->canSeePrivateDetails( $user ) ) {
			$out->addWikiMsg( 'abusefilter-log-cannot-see-privatedetails' );

			return;
		}
		$request = $this->getRequest();

		// Make sure it is a valid request
		$token = $request->getVal( 'wpEditToken' );
		if ( !$request->wasPosted() || !$user->matchEditToken( $token ) ) {
			$out->addModuleStyles( 'mediawiki.codex.messagebox.styles' );
			$out->addHTML(
				Html::rawElement(
					'p',
					[],
					Html::errorBox( $this->msg( 'abusefilter-invalid-request' )->params( $id )->parse() )
				)
			);

			return;
		}

		$reason = $request->getText( 'wpReason' );
		if ( !self::checkPrivateDetailsAccessReason( $reason ) ) {
			$out->addWikiMsg( 'abusefilter-noreason' );
			$this->showDetails( $id );
			return;
		}

		$status = self::getPrivateDetailsRow( $user, $id );
		if ( !$status->isGood() ) {
			$out->addWikiMsg( $status->getMessages()[0] );
			return;
		}
		$row = $status->getValue();

		// Log accessing private details
		if ( $this->getConfig()->get( 'AbuseFilterLogPrivateDetailsAccess' ) ) {
			self::addPrivateDetailsAccessLogEntry( $id, $reason, $user );
		}

		// Show private details (IP).
		$table = $this->buildPrivateDetailsTable( $row );
		$out->addHTML( $table );
	}

	/**
	 * Returns an array with the conditions required for filtering out entries
	 * not associated with the provided username.
	 *
	 * If temporary accounts are enabled and the user can reveal their IP
	 * addresses, the filter returned allows to:
	 *
	 * - Lookup temporary accounts that used the IP via afl_ip_hex
	 * - Lookup temporary accounts that used an IP in a range via afl_ip_hex
	 * - Lookup historical anonymous edits via matches on afl_user_text
	 *
	 * Otherwise, if the provided username corresponds to an existing account,
	 * this method lists entries by the given user (using both its ID and name);
	 * if it doesn't (i.e. "IP users"), this lists entries where the name matches
	 * the account and the user ID is zero.
	 *
	 * @param Authority $performer Authority accessing the AbuseLog.
	 * @param ?string $userName Username or IP address to filter for.
	 */
	private function getUserFilter(
		Authority $performer,
		?string $userName
	): array {
		if ( $userName === null ) {
			return [];
		}

		$conditions = [];

		if (
			IPUtils::isIPAddress( $userName ) &&
			$this->tempUserConfig->isKnown() &&
			$this->canAccessTemporaryAccountIPAddresses( $performer )
		) {
			$expression = $this->abuseLogConditionFactory
				->getUserFilterByIPAddress( $userName );

			if ( $expression ) {
				$conditions[] = $expression;
			}
		} else {
			// Otherwise search only afl_user and afl_user_text
			$searchedUser = $this->userIdentityLookup
				->getUserIdentityByName( $userName );

			if ( !$searchedUser ) {
				$searchedUser = new UserIdentityValue( 0, $userName );
			}

			$conditions = array_merge(
				$conditions,
				$this->abuseLogConditionFactory->getUserFilterByUserIdentity(
					$searchedUser
				)
			);
		}

		return $conditions;
	}

	/**
	 * If specifying a reason for viewing private details of abuse log is required
	 * then it makes sure that a reason is provided.
	 *
	 * @param string $reason
	 * @return bool
	 */
	public static function checkPrivateDetailsAccessReason( $reason ) {
		global $wgAbuseFilterPrivateDetailsForceReason;
		return ( !$wgAbuseFilterPrivateDetailsForceReason || strlen( $reason ) > 0 );
	}

	/**
	 * @param int $logID int The ID of the AbuseFilter log that was accessed
	 * @param string $reason The reason provided for accessing private details
	 * @param UserIdentity $userIdentity The user who accessed the private details
	 * @return void
	 */
	public static function addPrivateDetailsAccessLogEntry( $logID, $reason, UserIdentity $userIdentity ) {
		$target = self::getTitleFor( self::PAGE_NAME, (string)$logID );

		$logEntry = new ManualLogEntry( 'abusefilterprivatedetails', 'access' );
		$logEntry->setPerformer( $userIdentity );
		$logEntry->setTarget( $target );
		$logEntry->setParameters( [
			'4::logid' => $logID,
		] );
		$logEntry->setComment( $reason );

		$logEntry->insert();
	}

	/**
	 * @param stdClass $row
	 * @param Authority $authority
	 * @param AbuseFilterPermissionManager $afPermissionManager
	 * @return string One of the self::VISIBILITY_* constants
	 */
	public static function getEntryVisibilityForUser(
		stdClass $row,
		Authority $authority,
		AbuseFilterPermissionManager $afPermissionManager
	): string {
		// Check if the filter related to the log entry is suppressed.
		// This check takes precedence over other visibility states.
		$filter = AbuseFilterServices::getFilterLookup()->getFilter( $row->afl_filter_id, (bool)$row->afl_global );
		if ( $filter->isSuppressed() ) {
			if ( !$afPermissionManager->canViewSuppressed( $authority ) ) {
				return self::VISIBILITY_SUPPRESSED;
			}
		}

		if ( $row->afl_deleted && !$afPermissionManager->canSeeHiddenLogEntries( $authority ) ) {
			return self::VISIBILITY_HIDDEN;
		}
		if ( !$row->afl_rev_id ) {
			return self::VISIBILITY_VISIBLE;
		}
		$vis = (int)MediaWikiServices::getInstance()
			->getRevisionLookup()
			->getRevisionById( (int)$row->afl_rev_id )
			?->getVisibility();
		if ( $vis === 0 ) {
			return self::VISIBILITY_VISIBLE;
		}

		// Check if this specific revision (not the entire filter) is suppressed or hidden.
		return AbuseFilterPermissionManager::hasRevisionAccess( $vis, $authority )
			? self::VISIBILITY_VISIBLE
			: self::VISIBILITY_HIDDEN_IMPLICIT;
	}

	private function canAccessTemporaryAccountIPAddresses(
		Authority $performer
	): bool {
		if ( !$this->extensionRegistry->isLoaded( 'CheckUser' ) ) {
			return false;
		}

		return MediaWikiServices::getInstance()
			->getService( 'CheckUserPermissionManager' )
			->canAccessTemporaryAccountIPAddresses( $performer )
			->isGood();
	}
}
