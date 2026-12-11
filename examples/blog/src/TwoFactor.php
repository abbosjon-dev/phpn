<?php

declare(strict_types=1);

namespace Blog;

/**
 * Two-factor authentication of admin accounts: a TOTP secret per user (users.totp_secret, set once the first code
 * from the authenticator app was right) and ten one-time recovery codes, stored as SHA-256 hashes. A used TOTP step
 * is remembered (users.totp_last_step), so a code cannot be used twice.
 */
final class TwoFactor
{
    public const RECOVERY_CODES = 10;
    /** recovery code letters: lowercase, without 0/o, 1/l/i */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public function __construct(private Database $db)
    {
    }

    public function enabled(int $userId): bool
    {
        return $this->secret($userId) !== null;
    }

    public function secret(int $userId): ?string
    {
        $s = $this->db->value('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        return is_string($s) && $s !== '' ? $s : null;
    }

    /**
     * Turns 2FA on with a secret the user has just proven (a right code, at $step); returns the new recovery codes,
     * to be shown once.
     * @return list<string>
     */
    public function enable(int $userId, string $secret, int $step): array
    {
        return $this->db->transaction(function (Database $db) use ($userId, $secret, $step): array {
            $db->update('users', $userId, ['totp_secret' => $secret, 'totp_last_step' => $step]);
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
            $last = $row['totp_last_step'] !== null ? (int)$row['totp_last_step'] : null;
            $step = Totp::verify($row['totp_secret'], $code, $time, $last);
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
