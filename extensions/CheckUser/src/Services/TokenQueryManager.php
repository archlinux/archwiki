<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Services;

use MediaWiki\Request\WebRequest;

class TokenQueryManager {
	public function __construct(
		private readonly TokenManager $tokenManager,
	) {
	}

	/**
	 * Conceal the offset in pager pagination params
	 * which may reveal sensitive data.
	 *
	 * @param WebRequest $request
	 * @param array $queries
	 * @param string $audience One of the TokenManager::AUDIENCE_* constants
	 * @return array
	 */
	public function getPagingQueries( WebRequest $request, array $queries, string $audience ): array {
		$tokenData = $this->getDataFromRequest( $request, $audience );
		foreach ( $queries as &$query ) {
			if ( $query === false ) {
				continue;
			}

			if ( isset( $query['offset'] ) ) {
				// Move the offset into the token since it may contain sensitive information
				$query['token'] = $this->updateToken( $request, [ 'offset' => $query['offset'] ], $audience );
				unset( $query['offset'] );
			} elseif ( isset( $tokenData['offset'] ) ) {
				// Remove the offset.
				$query['token'] = $this->updateToken( $request, [ 'offset' => null ], $audience );
			}
		}

		return $queries;
	}

	/**
	 * Preforms an array merge on the updates with what is in the current token.
	 * Setting a value to null will remove it.
	 *
	 * The new token keeps the expiry of the current token. This stops a check from
	 * being extended past the expiry of its token without a new log entry.
	 *
	 * @param WebRequest $request
	 * @param array $update
	 * @param string $audience One of the TokenManager::AUDIENCE_* constants
	 * @return string
	 */
	public function updateToken( WebRequest $request, array $update, string $audience ): string {
		$tokenData = $this->getDataFromRequest( $request, $audience );
		$data = array_filter( array_merge( $tokenData, $update ), static function ( $value ) {
			return $value !== null;
		} );

		return $this->tokenManager->encode(
			$request->getSession(),
			$data,
			$audience,
			$this->getExpiryFromRequest( $request )
		);
	}

	/**
	 * Get the expiry of the token in the request, or null if there is no valid token.
	 */
	private function getExpiryFromRequest( WebRequest $request ): ?int {
		$token = $request->getVal( 'token', '' );

		if ( $token === '' ) {
			return null;
		}

		try {
			return $this->tokenManager->getExpiry( $request->getSession(), $token );
		} catch ( \Exception ) {
			return null;
		}
	}

	/**
	 * Get token data. This is an empty array if the token is missing, expired, invalid, or for another audience.
	 *
	 * @param WebRequest $request
	 * @param string $audience One of the TokenManager::AUDIENCE_* constants
	 * @return array
	 */
	public function getDataFromRequest( WebRequest $request, string $audience ): array {
		$token = $request->getVal( 'token', '' );

		if ( $token === '' ) {
			return [];
		}

		try {
			return $this->tokenManager->decode( $request->getSession(), $token, $audience );
		} catch ( \Exception ) {
			return [];
		}
	}
}
