<?php

namespace App\Security;

use App\Entity\User;
use App\Service\Vault\VaultCipher;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Verifica in due passaggi con codici a tempo (TOTP, RFC 6238): 6 cifre, 30 secondi, SHA-1,
 * cioè quello che leggono Google Authenticator, Microsoft Authenticator, 1Password e simili.
 * Il segreto è cifrato a riposo con la stessa chiave della cassaforte.
 */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PERIOD = 30;
    public const RECOVERY_CODES = 8;

    public function __construct(private VaultCipher $cipher)
    {
    }

    public function newSecret(): string
    {
        $bytes = random_bytes(20);
        $bits = '';
        foreach (str_split($bytes) as $b) {
            $bits .= str_pad(decbin(ord($b)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public function uri(string $secret, User $user): string
    {
        return sprintf('otpauth://totp/%s?secret=%s&issuer=%s&digits=6&period=30', rawurlencode('Adastra:'.$user->getEmail()), $secret, rawurlencode('Adastra'));
    }

    public function qrSvg(string $secret, User $user): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd()));

        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($this->uri($secret, $user)));
    }

    /** Il passo temporale del codice, se valido (tolleranza di un passo prima e uno dopo), altrimenti null. */
    public function matchStep(string $secret, string $code, ?int $now = null): ?int
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            return null;
        }
        $step = intdiv($now ?? time(), self::PERIOD);
        foreach ([0, -1, 1] as $drift) {
            if (hash_equals($this->codeAt($secret, $step + $drift), $code)) {
                return $step + $drift;
            }
        }

        return null;
    }

    public function codeAt(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $this->decodeBase32($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /** Attiva la verifica e restituisce i codici di riserva in chiaro: si mostrano una volta sola. */
    public function enable(User $user, string $secret): array
    {
        $user->totpSecret = $this->cipher->encrypt($secret, $this->context($user));
        $user->totpEnabledAt = new \DateTimeImmutable();
        $user->totpLastStep = null;
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; ++$i) {
            $codes[] = substr(bin2hex(random_bytes(5)), 0, 5).'-'.substr(bin2hex(random_bytes(5)), 0, 5);
        }
        $user->totpRecoveryCodes = array_map(self::hash(...), $codes);

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->totpSecret = null;
        $user->totpEnabledAt = null;
        $user->totpLastStep = null;
        $user->totpRecoveryCodes = [];
    }

    /** Controlla un codice dell'app (mai riusabile) oppure un codice di riserva (che si consuma). */
    public function check(User $user, string $input): bool
    {
        if (!$user->hasTotp()) {
            return false;
        }
        $input = trim($input);
        $step = $this->matchStep($this->cipher->decrypt((string) $user->totpSecret, $this->context($user)), $input);
        if ($step !== null) {
            if ($user->totpLastStep !== null && $step <= $user->totpLastStep) {
                return false;
            }
            $user->totpLastStep = $step;

            return true;
        }
        $hash = self::hash($input);
        foreach ($user->totpRecoveryCodes as $i => $stored) {
            if (hash_equals($stored, $hash)) {
                $codes = $user->totpRecoveryCodes;
                unset($codes[$i]);
                $user->totpRecoveryCodes = array_values($codes);

                return true;
            }
        }

        return false;
    }

    private static function hash(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^0-9a-zA-Z]/', '', $code) ?? ''));
    }

    private function context(User $user): string
    {
        return 'totp:'.$user->getId();
    }

    private function decodeBase32(string $secret): string
    {
        $bits = '';
        foreach (str_split(strtoupper($secret)) as $c) {
            $pos = strpos(self::ALPHABET, $c);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
