<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\QrCode;
use Blog\RateLimiter;
use Blog\Totp;
use Blog\TwoFactor;
use Blog\Users;
use Blog\View;
use Phpn\Http\Response;

/**
 * /admin/security: two-factor authentication of the signed-in user. Setting it up: a new secret is kept in the
 * session (encrypted with APP_KEY; shown as a QR code and as text) until a code from the authenticator app proves it, then it is stored
 * and ten recovery codes are shown once — in the answer to that POST, so they are never written anywhere in plain
 * text. Turning it off and new recovery codes need the password.
 */
final class SecurityController
{
    /** session keys */
    private const SETUP = 'totp_setup';

    public function __construct(private Users $users, private TwoFactor $twoFactor, private RateLimiter $limiter, private View $view, private \Blog\ActivityLog $activity)
    {
    }

    /** @param ?list<string> $codes new recovery codes to show */
    public function show(Context $c, array $errors = [], int $status = 200, ?array $codes = null): Response
    {
        $user = $c->user();
        $secret = $this->twoFactor->openSetup($user['id'], $c->startSession()->get(self::SETUP));
        $uri = is_string($secret) ? Totp::uri($secret, $user['email'], $c->config->title) : null;
        return $this->view->page($c, 'admin/security', [
            'title' => t('security.title'),
            'enabled' => $this->twoFactor->enabled($user['id']),
            'remaining' => $this->twoFactor->remainingRecoveryCodes($user['id']),
            'secret' => is_string($secret) ? $secret : null,
            'uri' => $uri,
            'qr' => $uri !== null ? QrCode::svg($uri, t('security.qr_title')) : null,
            'codes' => $codes,
            'errors' => $errors,
        ], $status);
    }

    /** POST /admin/security/2fa/setup: a new secret to scan */
    public function setup(Context $c): Response
    {
        if (!$this->twoFactor->enabled($c->user()['id'])) {
            $c->startSession()->set(self::SETUP, $this->twoFactor->sealSetup($c->user()['id'], Totp::secret()));
        }
        return Response::redirect('/admin/security#setup', 303);
    }

    /** POST /admin/security/2fa/cancel */
    public function cancel(Context $c): Response
    {
        $c->session()?->forget(self::SETUP);
        return Response::redirect('/admin/security', 303);
    }

    /** POST /admin/security/2fa/enable (code): the first code from the app turns 2FA on */
    public function enable(Context $c): Response
    {
        $user = $c->user();
        $secret = $this->twoFactor->openSetup($user['id'], $c->session()?->get(self::SETUP));
        if ($secret === null || $this->twoFactor->enabled($user['id'])) {
            return Response::redirect('/admin/security', 303);
        }
        if (($limited = $this->limited($c, 'totp-setup:' . $user['id'])) !== null) {
            return $limited;
        }
        $step = Totp::verify($secret, (string)$c->input('code', ''), time());
        if ($step === null) {
            return $this->show($c, ['code' => t('security.wrong_code')], 422);
        }
        $this->limiter->clear('totp-setup:' . $user['id']);
        $codes = $this->twoFactor->enable($user['id'], $secret, $step);
        $c->startSession()->forget(self::SETUP);
        $this->activity->record($c, 'user.2fa_enabled', 'user', $user['id'], $user['email']);
        $c->session()?->flash(t('security.enabled_now'));
        return $this->show($c, [], 200, $codes);
    }

    /** POST /admin/security/2fa/disable (password) */
    public function disable(Context $c): Response
    {
        $user = $c->user();
        if (($error = $this->confirmPassword($c)) !== null) {
            return $error;
        }
        $this->twoFactor->disable($user['id']);
        $this->activity->record($c, 'user.2fa_disabled', 'user', $user['id'], $user['email']);
        $c->session()?->flash(t('security.disabled_now'));
        return Response::redirect('/admin/security', 303);
    }

    /** POST /admin/security/recovery-codes (password): ten new codes, the old ones stop working */
    public function recoveryCodes(Context $c): Response
    {
        $user = $c->user();
        if (!$this->twoFactor->enabled($user['id'])) {
            return Response::redirect('/admin/security', 303);
        }
        if (($error = $this->confirmPassword($c)) !== null) {
            return $error;
        }
        $codes = $this->twoFactor->replaceRecoveryCodes($user['id']);
        $c->session()?->flash(t('security.codes_replaced'));
        return $this->show($c, [], 200, $codes);
    }

    /** null when the `password` field is right; otherwise the page with the error (or 429 after 5 tries) */
    private function confirmPassword(Context $c): ?Response
    {
        $id = $c->user()['id'];
        if (($limited = $this->limited($c, "confirm:$id")) !== null) {
            return $limited;
        }
        if (!$this->users->verifyPassword($id, (string)$c->input('password', ''))) {
            return $this->show($c, ['password' => t('security.wrong_password')], 422);
        }
        $this->limiter->clear("confirm:$id");
        return null;
    }

    /** 5 attempts per 5 minutes and bucket; the page with a 429 once they are used */
    private function limited(Context $c, string $bucket): ?Response
    {
        if ($this->limiter->hit($bucket, 5, 300)) {
            return null;
        }
        $wait = max(1, $this->limiter->retryAfter($bucket));
        $message = t('login.too_many', n: max(1, (int)ceil($wait / 60)));
        return $this->show($c, ['code' => $message, 'password' => $message], 429)->header('Retry-After', (string)$wait);
    }
}
