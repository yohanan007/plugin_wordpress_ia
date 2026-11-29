<?php

namespace WPIA\Service\Securite;

use RuntimeException;

/**
 * Détecte un changement de clé de chiffrement (sels WordPress ou constante
 * WPIA_ENCRYPTION_KEY) sans déchiffrer les secrets.
 *
 * L'option ne contient que le SHA-256 d'une clé dérivée dans un contexte réservé
 * à ce contrôle : elle ne permet ni de retrouver la clé ni de déchiffrer quoi que
 * ce soit.
 */
class KeyFingerprint {
	public const OPTION = 'wpia_key_fingerprint';

	public const STATUS_OK          = 'ok';
	public const STATUS_NEW         = 'new';
	public const STATUS_CHANGED     = 'changed';
	public const STATUS_UNAVAILABLE = 'unavailable';

	private const CONTEXT = 'wpia-key-check';

	private SecretCipher $cipher;

	public function __construct( ?SecretCipher $cipher = null ) {
		$this->cipher = $cipher ?? new SecretCipher();
	}

	public function status(): string {
		$current = $this->current();
		if ( null === $current ) {
			return self::STATUS_UNAVAILABLE;
		}

		$stored = get_option( self::OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return self::STATUS_NEW;
		}

		return hash_equals( $stored, $current ) ? self::STATUS_OK : self::STATUS_CHANGED;
	}

	/**
	 * Enregistre l'empreinte à la première utilisation, puis renvoie le statut.
	 */
	public function check(): string {
		$status = $this->status();
		if ( self::STATUS_NEW === $status && $this->record() ) {
			return self::STATUS_OK;
		}

		return $status;
	}

	/**
	 * Enregistre l'empreinte de la clé courante : à la première utilisation, ou
	 * quand l'admin confirme avoir repris ses secrets après un changement de clé.
	 */
	public function record(): bool {
		$current = $this->current();
		if ( null === $current ) {
			return false;
		}

		update_option( self::OPTION, $current, false );
		return true;
	}

	private function current(): ?string {
		try {
			return hash( 'sha256', $this->cipher->derive( self::CONTEXT ) );
		} catch ( RuntimeException $exception ) {
			return null;
		}
	}
}
