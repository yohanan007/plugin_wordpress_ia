<?php

namespace WPIA\Service\Securite;

use RuntimeException;

/**
 * Seule classe qui chiffre, déchiffre et dérive des clés (deny.md).
 *
 * Le matériau de clé est la constante WPIA_ENCRYPTION_KEY si elle est définie
 * dans wp-config.php, sinon les sels AUTH_KEY et SECURE_AUTH_KEY. Toutes les clés
 * en sont dérivées par HKDF avec un contexte propre à chaque usage. Changer de
 * matériau (y compris passer des sels à la constante) rend illisibles les
 * secrets déjà chiffrés : voir documentation/securite.md.
 */
class SecretCipher {
	public const KEY_CONSTANT = 'WPIA_ENCRYPTION_KEY';

	public const SOURCE_CONSTANT = 'constant';
	public const SOURCE_SALTS    = 'salts';

	private const PREFIX = 'wpia:v1:';

	private const MIN_KEY_LENGTH = 32;

	private const ENCRYPTION_CONTEXT = 'wpia-api-secret-v1';

	public function isAvailable(): bool {
		if ( ! function_exists( 'openssl_encrypt' ) || ! function_exists( 'openssl_decrypt' ) || ! function_exists( 'hash_hkdf' ) ) {
			return false;
		}

		// Une constante trop courte est une erreur de configuration : pas de repli
		// silencieux sur les sels, sinon la corriger plus tard rendrait tout illisible.
		$configured = $this->configuredKey();
		if ( null !== $configured ) {
			return strlen( $configured ) >= self::MIN_KEY_LENGTH;
		}

		return defined( 'AUTH_KEY' )
			&& defined( 'SECURE_AUTH_KEY' )
			&& strlen( AUTH_KEY ) >= self::MIN_KEY_LENGTH
			&& strlen( SECURE_AUTH_KEY ) >= self::MIN_KEY_LENGTH
			&& 'put your unique phrase here' !== AUTH_KEY
			&& 'put your unique phrase here' !== SECURE_AUTH_KEY;
	}

	/**
	 * Origine du matériau de clé, pour l'affichage (jamais la clé elle-même).
	 */
	public function keySource(): string {
		return null !== $this->configuredKey() ? self::SOURCE_CONSTANT : self::SOURCE_SALTS;
	}

	/**
	 * La constante est définie mais trop courte : le chiffrement est indisponible.
	 */
	public function hasInvalidConstant(): bool {
		$configured = $this->configuredKey();
		return null !== $configured && strlen( $configured ) < self::MIN_KEY_LENGTH;
	}

	public function isEncrypted( string $value ): bool {
		return str_starts_with( $value, self::PREFIX );
	}

	public function encrypt( string $plaintext ): string {
		if ( ! $this->isAvailable() ) {
			throw new RuntimeException( 'OpenSSL or the encryption key is unavailable.' );
		}

		try {
			$iv = random_bytes( 12 );
		} catch ( \Exception $exception ) {
			throw new RuntimeException( 'Unable to generate a secure encryption nonce.', 0, $exception );
		}

		$tag  = '';
		$data = openssl_encrypt(
			$plaintext,
			'aes-256-gcm',
			$this->getKey(),
			OPENSSL_RAW_DATA,
			$iv,
			$tag
		);

		if ( false === $data || 16 !== strlen( $tag ) ) {
			throw new RuntimeException( 'Unable to encrypt the secret.' );
		}

		return self::PREFIX . base64_encode( $iv . $tag . $data );
	}

	public function decrypt( string $value ): string {
		if ( ! $this->isEncrypted( $value ) ) {
			return $value;
		}

		if ( ! $this->isAvailable() ) {
			throw new RuntimeException( 'OpenSSL or the encryption key is unavailable.' );
		}

		$payload = base64_decode( substr( $value, strlen( self::PREFIX ) ), true );
		if ( false === $payload || strlen( $payload ) < 28 ) {
			throw new RuntimeException( 'The stored secret is invalid.' );
		}

		$plaintext = openssl_decrypt(
			substr( $payload, 28 ),
			'aes-256-gcm',
			$this->getKey(),
			OPENSSL_RAW_DATA,
			substr( $payload, 0, 12 ),
			substr( $payload, 12, 16 )
		);

		if ( false === $plaintext ) {
			throw new RuntimeException( 'The stored secret cannot be decrypted.' );
		}

		return $plaintext;
	}

	/**
	 * Clé indépendante dérivée du même matériau, pour un usage donné (HMAC des
	 * mots-clés, HMAC des IP, empreinte de contrôle). Un contexte différent donne
	 * une clé différente.
	 */
	public function derive( string $context ): string {
		if ( '' === $context ) {
			throw new RuntimeException( 'The key derivation context cannot be empty.' );
		}
		if ( ! $this->isAvailable() ) {
			throw new RuntimeException( 'OpenSSL or the encryption key is unavailable.' );
		}

		$key = hash_hkdf( 'sha256', $this->keyMaterial(), 32, $context );
		if ( false === $key || 32 !== strlen( $key ) ) {
			throw new RuntimeException( 'Unable to derive the key.' );
		}

		return $key;
	}

	/**
	 * Valeur de WPIA_ENCRYPTION_KEY, ou null si elle n'est pas définie.
	 * Surchargeable dans les tests, une constante ne pouvant être définie qu'une fois.
	 */
	protected function configuredKey(): ?string {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return null;
		}

		$value = constant( self::KEY_CONSTANT );
		return is_scalar( $value ) ? (string) $value : '';
	}

	private function keyMaterial(): string {
		return $this->configuredKey() ?? wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
	}

	private function getKey(): string {
		return $this->derive( self::ENCRYPTION_CONTEXT );
	}
}
