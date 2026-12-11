<?php

declare(strict_types=1);

namespace Blog;

use Phpn\DecryptException;
use Phpn\Encrypter;

/**
 * Two-factor authentication of admin accounts: a TOTP secret per user (users.totp_secret, set once the first code
 * from the authenticator app was right) and ten one-time recovery codes, stored as SHA-256 hashes. A used TOTP step
 * is remembered (users.totp_last_step), so a code cannot be used twice.
 *
 * The secret is stored encrypted with the application key (APP_KEY, XChaCha20-Poly1305, bound to the user id): a copy
 * of the database alone does not give away the codes. A secret made with a previous key (APP_PREVIOUS_KEYS) is
 * re-encrypted with the current one when it is next used, or by `./blog secrets:reencrypt`.
 */
final class TwoFactor
{
    public const RECOVERY_CODES = 10;
    /** recovery code letters: lowercase, without 0/o, 1/l/i */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** @param ?Encrypter $encrypter null: only disable() works (`./blog user:2fa-off` without APP_KEY) */
    public function __construct(private Database $db, private ?Encrypter $encrypter = null)
    {
    }

    /** whether the account has 2FA on (a stored secret; one that cannot be decrypted still asks for a code) */
    public function enabled(int $userId): bool
    {
        $s = $this->db->value('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        return is_string($s) && $s !== '';
    }

    /** the decrypted Base32 secret, or null (2FA off, or the secret was encrypted with a key that is not configured) */
    public function secret(int $userId): ?string
    {
        $s = $this->db->value('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        return is_string($s) && $s !== '' ? $this->decrypt($userId, $s) : null;
    }

    /** the associated data of a user's secret: a secret copied into another row does not decrypt */
    public static function context(int $userId): string
    {
        return "users.totp_secret:$userId";
    }

    /**
     * encrypts the plain secrets (from before migration 009) and re-encrypts the ones made with a previous key;
     * returns [encrypted, re-encrypted]. Throws (changing nothing) when a secret cannot be decrypted with any key.
     * @return array{0: int, 1: int}
     */
    public static function encryptStored(Database $db, Encrypter $encrypter): array
    {
        $plain = $rotated = 0;
        foreach ($db->all('SELECT id, totp_secret FROM users WHERE totp_secret IS NOT NULL') as $row) {
            $id = (int)$row['id'];
            $value = (string)$row['totp_secret'];
            if ($value === '') {
                continue;
            }
            if (!Encrypter::isPayload($value)) {
                $db->update('users', $id, ['totp_secret' => $encrypter->encrypt($value, self::context($id))]);
                $plain++;
            } elseif ($encrypter->needsRotation($value)) {
                try {
                    $db->update('users', $id, ['totp_secret' => $encrypter->rotate($value, self::context($id))]);
                } catch (DecryptException) {
                    throw new \RuntimeException("the 2FA secret of user #$id does not decrypt with APP_KEY or APP_PREVIOUS_KEYS");
                }
                $rotated++;
            }
        }
        return [$plain, $rotated];
    }

    /** a secret being set up, encrypted for the session (sessions.data): readable only with APP_KEY, only for this user */
    public function sealSetup(int $userId, string $secret): string
    {
        return $this->encrypter()->encrypt($secret, "session.totp_setup:$userId");
    }

    /** the secret of sealSetup(), or null */
    public function openSetup(int $userId, mixed $sealed): ?string
    {
        return is_string($sealed) ? $this->encrypter()->tryDecrypt($sealed, "session.totp_setup:$userId") : null;
    }

    private function encrypter(): Encrypter
    {
        return $this->encrypter ?? throw new \LogicException('two-factor secrets need the application key (APP_KEY)');
    }

    private function decrypt(int $userId, string $stored): ?string
    {
        $secret = $this->encrypter()->tryDecrypt($stored, self::context($userId));
        if ($secret === null) {
            fwrite(STDERR, "2fa: the secret of user #$userId does not decrypt (another APP_KEY? see APP_PREVIOUS_KEYS)\n");
            return null;
        }
        if ($this->encrypter()->needsRotation($stored)) {
            // made with a previous key: store it with the current one
            $this->db->run('UPDATE users SET totp_secret = ? WHERE id = ? AND totp_secret = ?',
                [$this->encrypter()->encrypt($secret, self::context($userId)), $userId, $stored]);
        }
        return $secret;
    }

    /**
     * Turns 2FA on with a secret the user has just proven (a right code, at $step); returns the new recovery codes,
     * to be shown once.
     * @return list<string>
     */
    public function enable(int $userId, string $secret, int $step): array
    {
        return $this->db->transaction(function (Database $db) use ($userId, $secret, $step): array {
            $db->update('users', $userId, ['totp_secret' => $this->encrypter()->encrypt($secret, self::context($userId)), 'totp_last_step' => $step]);
            return $this->replaceRecoveryCodes($userId);
        });
    }

    public function disable(int $userId): void
    {
        $this->db->transaction(function (Database $db) use ($userId): void {
            $db->update('users', $userId, ['totp_secret' => null, 'totp_last_step' => null]);
            $db->run('DELETE FROM recovery_codes WHERE user_id = ?', [$userId]);
        });
    }

    /** a TOTP code or a recovery code; true when it is right (and from then on used up) */
    public function verify(int $userId, string $code, int $time): bool
    {
        $row = $this->db->one('SELECT totp_secret, totp_last_step FROM users WHERE id = ?', [$userId]);
        if ($row === null || !is_string($row['totp_secret']) || $row['totp_secret'] === '') {
            return false;
        }
        $code = trim($code);
        if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
            $secret = $this->decrypt($userId, $row['totp_secret']);
            if ($secret === null) {
                return false; // fail closed: a recovery code still works
            }
            $last = $row['totp_last_step'] !== null ? (int)$row['totp_last_step'] : null;
            $step = Totp::verify($secret, $code, $time, $last);
            if ($step === null) {
                return false;
            }
            // only one request can move the step forward: the same code sent twice at once is accepted once
            return $this->db->run('UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
                [$step, $userId, $step])->rowCount() === 1;
        }
        return $this->useRecoveryCode($userId, $code);
    }

    public function remainingRecoveryCodes(int $userId): int
    {
        return (int)$this->db->value('SELECT COUNT(*) FROM recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    /** @return list<string> new codes; the old ones stop working */
    public function replaceRecoveryCodes(int $userId): array
    {
        $this->db->run('DELETE FROM recovery_codes WHERE user_id = ?', [$userId]);
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = substr($code, 0, 5) . '-' . substr($code, 5);
            $codes[$code] = true;
        }
        foreach (array_keys($codes) as $code) {
            $this->db->insert('recovery_codes', ['user_id' => $userId, 'code_hash' => self::hash($code), 'created_at' => Database::now()]);
        }
        return array_keys($codes);
    }

    private function useRecoveryCode(int $userId, string $code): bool
    {
        $normalized = self::normalize($code);
        if (strlen($normalized) !== 10) {
            return false;
        }
        // one statement: a code can only be marked used once, even by two requests at the same time
        return $this->db->run('UPDATE recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [Database::now(), $userId, self::hash($normalized)])->rowCount() === 1;
    }

    private static function normalize(string $code): string
    {
        return strtolower((string)preg_replace('/[\s\-]+/', '', $code));
    }

    private static function hash(string $code): string
    {
        return hash('sha256', 'blog-recovery:' . self::normalize($code));
    }
}
