<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use MediaWiki\Config\ConfigException;
use MediaWiki\Json\FormatJson;
use MediaWiki\Session\Session;
use MediaWiki\Utils\MWTimestamp;
use RuntimeException;
use stdClass;

class TokenManager {
	/** @var string */
	private const SIGNING_ALGO = 'HS256';

	/** Audience of tokens minted and accepted by {@link SpecialInvestigate} */
	public const string AUDIENCE_INVESTIGATE = 'investigate';

	/** Audience of tokens minted and accepted by {@link SpecialCheckUser} */
	public const string AUDIENCE_CHECKUSER = 'checkuser';

	/** @var string|null */
	private $cipherMethod;

	public function __construct(
		private readonly string $secret,
	) {
		if ( $secret === '' ) {
			throw new ConfigException(
				'CheckUser Token Manager requires $wgSecretKey to be set.'
			);
		}
	}

	/**
	 * Creates a token
	 *
	 * @param Session $session
	 * @param array $data
	 * @param string $audience The special page that may use the token, one of the AUDIENCE_* constants
	 * @param int|null $expiry UNIX timestamp at which the token expires. Pass the expiry of the token
	 *   being replaced to stop it being extended. When null, the token expires 24 hours from now.
	 * @return string
	 */
	public function encode( Session $session, array $data, string $audience, ?int $expiry = null ): string {
		$key = $this->getSessionKey( $session );
		$iv = $this->getInitializationVector();
		return JWT::encode(
			[
				// Expiration Time https://tools.ietf.org/html/rfc7519#section-4.1.4
				'exp' => $expiry ?? MWTimestamp::time() + 86400,
				// Audience https://tools.ietf.org/html/rfc7519#section-4.1.3
				'aud' => $audience,
				'iv' => base64_encode( $iv ),
				// Encrypt the form data to prevent it from being leaked.
				'data' => $this->encrypt( $data, $iv ),
			],
			$this->getSigningKey( $key ),
			self::SIGNING_ALGO
		);
	}

	/**
	 * Encrypt private data.
	 *
	 * @param mixed $input
	 * @param string $iv
	 * @return string
	 */
	private function encrypt( $input, string $iv ): string {
		return openssl_encrypt(
			FormatJson::encode( $input ),
			$this->getCipherMethod(),
			$this->secret,
			0,
			$iv
		);
	}

	/**
	 * Decode the JWT and return the targets.
	 *
	 * @param Session $session
	 * @param string $token
	 * @param string $audience The special page using the token, one of the AUDIENCE_* constants
	 * @return array
	 * @throws RuntimeException If the token was minted for a different audience
	 */
	public function decode( Session $session, string $token, string $audience ): array {
		$payload = $this->decodePayload( $session, $token );

		if ( ( $payload->aud ?? null ) !== $audience ) {
			throw new RuntimeException( 'Token audience mismatch' );
		}

		return $this->decrypt(
			$payload->data,
			base64_decode( $payload->iv )
		);
	}

	/**
	 * Get the UNIX timestamp at which a valid token expires.
	 */
	public function getExpiry( Session $session, string $token ): int {
		return (int)$this->decodePayload( $session, $token )->exp;
	}

	/**
	 * Verify the JWT and return its payload. Does not check the audience matches.
	 */
	private function decodePayload( Session $session, string $token ): stdClass {
		$key = $this->getSessionKey( $session );
		return JWT::decode(
			$token,
			new Key( $this->getSigningKey( $key ), self::SIGNING_ALGO )
		);
	}

	/**
	 * Decrypt private data.
	 *
	 * @param string $input
	 * @param string $iv
	 * @return array
	 */
	private function decrypt( string $input, string $iv ): array {
		$decrypted = openssl_decrypt(
			$input,
			$this->getCipherMethod(),
			$this->secret,
			0,
			$iv
		);

		if ( $decrypted === false ) {
			throw new RuntimeException( 'Decryption Failed' );
		}

		return FormatJson::parse( $decrypted, FormatJson::FORCE_ASSOC )->getValue();
	}

	/**
	 * Get the initialization vector.
	 *
	 * This must be consistent between encryption and decryption,
	 * must be no more than 16 bytes in length and never repeat.
	 */
	private function getInitializationVector(): string {
		return random_bytes( 16 );
	}

	/**
	 * Decide what type of encryption to use, based on system capabilities.
	 *
	 * @see Session::getEncryptionAlgorithm()
	 *
	 * @return string
	 */
	private function getCipherMethod(): string {
		if ( !$this->cipherMethod ) {
			$methods = openssl_get_cipher_methods();
			if ( in_array( 'aes-256-ctr', $methods, true ) ) {
				$this->cipherMethod = 'aes-256-ctr';
			} elseif ( in_array( 'aes-256-cbc', $methods, true ) ) {
				$this->cipherMethod = 'aes-256-cbc';
			} else {
				throw new ConfigException( 'No valid cipher method found with openssl_get_cipher_methods()' );
			}
		}

		return $this->cipherMethod;
	}

	/**
	 * Get the session key suitable for the signing key and initialization vector.
	 *
	 * For the initialization vector, this must be consistent between encryption and decryption
	 * and must be no more than 16 bytes in length.
	 *
	 * This is retrieved from the session or randomly generated and stored in the session. This means
	 * that a token cannot be shared between sessions.
	 *
	 * @param Session $session
	 *
	 * @return string
	 */
	private function getSessionKey( Session $session ): string {
		$key = $session->get( 'CheckUserTokenKey' );
		if ( $key === null ) {
			$key = base64_encode( random_bytes( 16 ) );
			$session->set( 'CheckUserTokenKey', $key );
		}

		return base64_decode( $key );
	}

	/**
	 * Get the signing key.
	 *
	 * @param string $sessionKey
	 * @return string
	 */
	private function getSigningKey( string $sessionKey ): string {
		return hash_hmac( 'sha256', $sessionKey, $this->secret );
	}
}
