<?php

namespace App\Service\Vault;

/**
 * Cifratura della cassaforte: XChaCha20-Poly1305 (libsodium) con una chiave che sta solo nella configurazione
 * del server (VAULT_KEY), mai nel database. Chi ottiene una copia del database non può leggere le password.
 */
class VaultCipher
{
    public function __construct(private string $key)
    {
    }

    public function isReady(): bool
    {
        return strlen((string) base64_decode($this->key, true)) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
    }

    /** @param string $context dato legato al testo cifrato (l'uid dell'accesso): la decifratura fallisce se non coincide */
    public function encrypt(string $plain, string $context): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $context, $nonce, $this->key()));
    }

    public function decrypt(string $cipher, string $context): string
    {
        $raw = base64_decode($cipher, true);
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === false || strlen($raw) <= $n) {
            throw new \RuntimeException('Dato cifrato non valido.');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $n), $context, substr($raw, 0, $n), $this->key());
        if ($plain === false) {
            throw new \RuntimeException('Impossibile decifrare: la chiave della cassaforte non corrisponde.');
        }

        return $plain;
    }

    private function key(): string
    {
        if (!$this->isReady()) {
            throw new \RuntimeException('La chiave della cassaforte (VAULT_KEY) non è configurata.');
        }

        return base64_decode($this->key, true);
    }
}
