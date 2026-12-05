<?php
// phpn: OAuth 2 login ("Sign in with GitHub / Google") — authorization code flow with PKCE (S256) and state.
//
//   $server->get('/auth/github', fn () => OAuth::redirect('github'));
//   $server->get('/auth/github/callback', function () {
//       $user = OAuth::login('github');            // callback() + find or create the local user + session login
//       return Response::redirect('/');
//   });
//
// Providers: github, google (credentials from GITHUB_CLIENT_ID / GITHUB_CLIENT_SECRET / GITHUB_REDIRECT_URI, GOOGLE_...),
// or OAuth::register('gitlab', new OAuthProvider(...)). Tests: OAuth::fake($providerServer) — no network.
// Failures (cancelled, bad state, provider errors) throw Phpn\Http\HttpError (400 / 401 / 409 / 502): JSON errors by default.
// Docs: docs/server/auth.md

namespace Phpn;

use Phpn\Http\HttpError;
use Phpn\Http\Request;
use Phpn\Http\Response;

/** a user as the provider describes them */
final class OAuthUser
{
    public function __construct(
        public string $provider,
        /** the provider's id of the user (a string: ids differ per provider) */
        public string $id,
        public string $name = '',
        public string $email = '',
        /** whether the provider says the e-mail address is verified */
        public bool $emailVerified = false,
        public string $avatar = '',
        /** the provider's access token (call its API with it) */
        public string $token = '',
        /** the provider's answer as it came */
        public array $raw = [],
    ) {
    }
}

/** an OAuth 2 provider: endpoints, scopes and how its user answer maps to OAuthUser */
class OAuthProvider
{
    public function __construct(
        public string $name,
        public string $authorizeUrl,
        public string $tokenUrl,
        public string $userUrl,
        public string $clientId = '',
        public string $clientSecret = '',
        /** the callback URL registered with the provider (relative paths are made absolute with APP_URL) */
        public string $redirectUri = '',
        public array $scopes = [],
        public string $scopeSeparator = ' ',
        /** extra parameters for the authorize URL */
        public array $authorizeParams = [],
        /** @var ?\Closure fn (array $data): array — ['id' => ..., 'name' => ..., 'email' => ..., 'email_verified' => ..., 'avatar' => ...] */
        public ?\Closure $mapUser = null,
        /** send PKCE (code_challenge); every current provider accepts it */
        public bool $pkce = true,
    ) {
    }

    /** credentials from the environment: <NAME>_CLIENT_ID, <NAME>_CLIENT_SECRET, <NAME>_REDIRECT_URI */
    public function fromEnv(): static
    {
        $p = strtoupper($this->name);
        $this->clientId = $this->clientId !== '' ? $this->clientId : (string)getenv("{$p}_CLIENT_ID");
        $this->clientSecret = $this->clientSecret !== '' ? $this->clientSecret : (string)getenv("{$p}_CLIENT_SECRET");
        $this->redirectUri = $this->redirectUri !== '' ? $this->redirectUri : ((string)getenv("{$p}_REDIRECT_URI") ?: "/auth/{$this->name}/callback");
        return $this;
    }

    /** the URL the browser is sent to */
    public function authorizationUrl(string $state, string $challenge): string
    {
        $q = [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => URL::to($this->redirectUri),
            'scope' => implode($this->scopeSeparator, $this->scopes),
            'state' => $state,
        ];
        if ($this->pkce) {
            $q['code_challenge'] = $challenge;
            $q['code_challenge_method'] = 'S256';
        }
        $q += $this->authorizeParams;
        return $this->authorizeUrl . (str_contains($this->authorizeUrl, '?') ? '&' : '?') . http_build_query($q);
    }

    /** exchanges the code for the token answer (['access_token' => ...]) */
    public function token(string $code, string $verifier): array
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => URL::to($this->redirectUri),
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ];
        if ($this->pkce) {
            $form['code_verifier'] = $verifier;
        }
        [$st, , $body] = OAuth::send('POST', $this->tokenUrl, ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], http_build_query($form));
        $data = json_decode($body, true);
        if (!is_array($data)) {
            parse_str($body, $data); // some providers answer form-encoded
        }
        if ($st < 200 || $st >= 300 || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
            $why = is_string($data['error_description'] ?? null) ? $data['error_description'] : (is_string($data['error'] ?? null) ? $data['error'] : "HTTP $st");
            throw new HttpError("{$this->name}: token request failed ($why)", 401);
        }
        return $data;
    }

    /** the user for an access token */
    public function user(string $accessToken): OAuthUser
    {
        $data = $this->getJson($this->userUrl, $accessToken);
        $m = $this->mapUser !== null ? ($this->mapUser)($data) : [
            'id' => $data['id'] ?? $data['sub'] ?? '',
            'name' => $data['name'] ?? '',
            'email' => $data['email'] ?? '',
            'email_verified' => $data['email_verified'] ?? false,
            'avatar' => $data['picture'] ?? $data['avatar_url'] ?? '',
        ];
        $id = (string)($m['id'] ?? '');
        if ($id === '') {
            throw new HttpError("{$this->name}: the user answer has no id", 401);
        }
        return new OAuthUser($this->name, $id, (string)($m['name'] ?? ''), (string)($m['email'] ?? ''),
            ($m['email_verified'] ?? false) === true || ($m['email_verified'] ?? '') === 'true', (string)($m['avatar'] ?? ''), $accessToken, $data);
    }

    /** GET a JSON API with the access token */
    public function getJson(string $url, string $accessToken): array
    {
        [$st, , $body] = OAuth::send('GET', $url, ['Authorization' => "Bearer $accessToken", 'Accept' => 'application/json']);
        $data = json_decode($body, true);
        if ($st < 200 || $st >= 300 || !is_array($data)) {
            throw new HttpError("{$this->name}: user request failed (HTTP $st)", 401);
        }
        return $data;
    }
}

/** GitHub: the e-mail may be private — then the primary verified address comes from /user/emails (scope user:email) */
final class GitHubProvider extends OAuthProvider
{
    public function __construct(string $clientId = '', string $clientSecret = '', string $redirectUri = '', string $base = 'https://github.com', string $api = 'https://api.github.com')
    {
        parent::__construct('github', "$base/login/oauth/authorize", "$base/login/oauth/access_token", "$api/user",
            $clientId, $clientSecret, $redirectUri, ['read:user', 'user:email']);
    }

    public function user(string $accessToken): OAuthUser
    {
        $data = $this->getJson($this->userUrl, $accessToken);
        $email = '';
        $verified = false;
        try {
            foreach ($this->getJson($this->userUrl . '/emails', $accessToken) as $e) {
                if (is_array($e) && ($e['primary'] ?? false) === true) {
                    $email = (string)($e['email'] ?? '');
                    $verified = ($e['verified'] ?? false) === true;
                }
            }
        } catch (HttpError $e) {
            $email = (string)($data['email'] ?? ''); // no user:email scope: the public address, unverified
        }
        $id = (string)($data['id'] ?? '');
        if ($id === '') {
            throw new HttpError('github: the user answer has no id', 401);
        }
        return new OAuthUser('github', $id, (string)($data['name'] ?? $data['login'] ?? ''), $email, $verified,
            (string)($data['avatar_url'] ?? ''), $accessToken, $data);
    }
}

/** Google (OpenID Connect userinfo: sub, name, email, email_verified, picture) */
final class GoogleProvider extends OAuthProvider
{
    public function __construct(string $clientId = '', string $clientSecret = '', string $redirectUri = '',
        string $authorize = 'https://accounts.google.com/o/oauth2/v2/auth', string $token = 'https://oauth2.googleapis.com/token',
        string $user = 'https://openidconnect.googleapis.com/v1/userinfo')
    {
        parent::__construct('google', $authorize, $token, $user, $clientId, $clientSecret, $redirectUri, ['openid', 'email', 'profile']);
    }
}

/** the OAuth 2 flow: redirect() -> provider -> callback() */
final class OAuth
{
    /** minutes between redirect() and callback() */
    public static int $lifetime = 10;
    public static string $table = 'oauth_identities';
    /** link a provider login to an existing user with the same e-mail — only when the provider says it is verified */
    public static bool $linkByEmail = true;
    /** @var ?\Closure transport: fn (string $method, string $url, array $headers, ?string $body): array{0: int, 1: array, 2: string} */
    public static ?\Closure $transport = null;
    /** @var array<string, OAuthProvider> */
    private static array $providers = [];
    private static bool $tableReady = false;

    public static function register(string $name, OAuthProvider $p): void
    {
        self::$providers[$name] = $p;
    }

    /** the provider $name (github and google are built in; settings from the environment) */
    public static function provider(string $name): OAuthProvider
    {
        if (!isset(self::$providers[$name])) {
            self::$providers[$name] = match ($name) {
                'github' => new GitHubProvider(),
                'google' => new GoogleProvider(),
                default => throw new \InvalidArgumentException("OAuth: unknown provider '$name' (OAuth::register())"),
            };
        }
        return self::$providers[$name]->fromEnv();
    }

    /** a 302 to the provider's login page; the state and PKCE verifier are kept in the session */
    public static function redirect(string $name): Response
    {
        return Response::redirect(self::authorizationUrl($name));
    }

    /** the provider's login URL (the state and the PKCE verifier are kept in the session) */
    public static function authorizationUrl(string $name): string
    {
        $p = self::provider($name);
        $state = Security::randomHex(20);
        $verifier = self::base64url(random_bytes(48)); // 64 characters (RFC 7636: 43-128)
        $all = Session::current()->get('_oauth', []);
        $all = is_array($all) ? $all : [];
        $all[$name] = ['state' => $state, 'verifier' => $verifier, 'at' => time()];
        Session::current()->put('_oauth', $all);
        return $p->authorizationUrl($state, self::base64url(hash('sha256', $verifier, true)));
    }

    /** the provider's redirect back: checks the state, exchanges the code (with the PKCE verifier) and returns the user */
    public static function callback(string $name, ?Request $r = null): OAuthUser
    {
        $r ??= RequestContext::$request ?? throw new \LogicException('OAuth::callback(): no request');
        $p = self::provider($name);
        $all = Session::current()->get('_oauth', []);
        $saved = is_array($all) ? ($all[$name] ?? null) : null;
        if (is_array($all) && isset($all[$name])) {
            unset($all[$name]); // the state works once
            Session::current()->put('_oauth', $all);
        }
        $err = $r->query('error');
        if (is_string($err) && $err !== '') {
            throw new HttpError("$name: " . ($err === 'access_denied' ? 'login was cancelled' : $err), 401);
        }
        $state = $r->query('state');
        if (!is_array($saved) || !is_string($state) || !hash_equals((string)$saved['state'], $state) || (int)$saved['at'] < time() - self::$lifetime * 60) {
            throw new HttpError("$name: invalid or expired state (start the login again)", 400);
        }
        $code = $r->query('code');
        if (!is_string($code) || $code === '') {
            throw new HttpError("$name: no authorization code", 400);
        }
        $token = $p->token($code, (string)$saved['verifier']);
        return $p->user((string)$token['access_token']);
    }

    /** callback() + findOrCreateUser() + session login (users with two-factor on get the pending 2FA step instead) */
    public static function login(string $name, ?Request $r = null): Model
    {
        $user = self::findOrCreateUser(self::callback($name, $r));
        Auth::instance()->loginOrChallenge($user);
        return $user;
    }

    /**
     * the local user for a provider login: a linked one (table oauth_identities); else the logged-in user (linking a
     * second login); else a user with the same e-mail when the provider verified it; else a new user
     */
    public static function findOrCreateUser(OAuthUser $o): Model
    {
        self::table();
        $cls = Auth::$model;
        $row = \db()->from(self::$table)->where('provider', $o->provider)->where('provider_user_id', $o->id)->first();
        if ($row !== null && ($u = $cls::find((int)$row['user_id'])) !== null) {
            return $u;
        }
        $user = Auth::instance()->user();
        if ($user === null && self::$linkByEmail && $o->email !== '' && $o->emailVerified) {
            $user = $cls::where(Auth::$username, $o->email)->first();
        }
        if ($user === null) {
            if ($o->email !== '' && $cls::where(Auth::$username, $o->email)->first() !== null) {
                // the address belongs to an account, but the provider did not verify it: never take the account over
                throw new HttpError('An account with this e-mail already exists: log in with your password first, then link ' . $o->provider, 409);
            }
            $user = self::createUser($o);
        }
        if ($row !== null) {
            \db()->from(self::$table)->where('id', (int)$row['id'])->delete();
        }
        \db()->from(self::$table)->insert(['user_id' => $user->id, 'provider' => $o->provider, 'provider_user_id' => $o->id,
            'email' => $o->email, 'created_at' => URL::now()]);
        return $user;
    }

    /** the providers linked to $user: ['github' => '12345', ...] */
    public static function identities(Model $user): array
    {
        self::table();
        $out = [];
        foreach (\db()->from(self::$table)->where('user_id', $user->id)->all() as $row) {
            $out[(string)$row['provider']] = (string)$row['provider_user_id'];
        }
        return $out;
    }

    public static function unlink(Model $user, string $provider): bool
    {
        self::table();
        return \db()->from(self::$table)->where('user_id', $user->id)->where('provider', $provider)->delete() > 0;
    }

    /** tests: requests go to $handler (a Phpn\Http\Server — e.g. a fake provider — or a transport closure), not the network */
    public static function fake(Http\Server|\Closure|null $handler): void
    {
        if ($handler === null || $handler instanceof \Closure) {
            self::$transport = $handler;
            return;
        }
        self::$transport = function (string $method, string $url, array $headers, ?string $body) use ($handler): array {
            $u = parse_url($url);
            $q = [];
            parse_str((string)($u['query'] ?? ''), $q);
            $h = [];
            foreach ($headers as $k => $v) {
                $h[strtolower((string)$k)] = (string)$v;
            }
            $res = $handler->handle(new Request($method, (string)($u['path'] ?? '/'), $q, $h, (string)$body, '127.0.0.1:0'));
            $rh = [];
            foreach ($res->headers as $k => $v) {
                $rh[strtolower((string)$k)] = is_array($v) ? implode(', ', $v) : (string)$v;
            }
            return [$res->status, $rh, $res->body];
        };
    }

    /** @internal one HTTP request: the transport hook, else the http() client */
    public static function send(string $method, string $url, array $headers, ?string $body = null): array
    {
        if (self::$transport !== null) {
            return (self::$transport)($method, $url, $headers, $body);
        }
        $c = new Net\Client('', $headers + ['User-Agent' => 'phpn']);
        try {
            $rep = $c->request($method, $url, $body);
        } catch (Net\FetchError $e) {
            throw new HttpError('OAuth provider unreachable: ' . $e->getMessage(), 502);
        }
        return [$rep->status, $rep->headers, $rep->body];
    }

    private static function createUser(OAuthUser $o): Model
    {
        $cls = Auth::$model;
        $name = $o->name !== '' ? $o->name : ($o->email !== '' ? explode('@', $o->email)[0] : $o->provider . ' user');
        $email = $o->email !== '' ? $o->email : $o->provider . '-' . $o->id . '@users.invalid';
        $data = [Auth::$username => $email, Auth::$password => password_hash(Security::randomHex(32), PASSWORD_DEFAULT)];
        if (property_exists($cls, 'name')) {
            $data['name'] = $name;
        }
        if ($o->emailVerified && property_exists($cls, EmailVerification::$column)) {
            $data[EmailVerification::$column] = URL::now();
        }
        $user = new $cls();
        $user->forceFill($data);
        return $user->save();
    }

    private static function base64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function table(): void
    {
        if (self::$tableReady) {
            return;
        }
        if (!Schema::hasTable(self::$table)) {
            Schema::create(self::$table, function (Blueprint $t) {
                $t->id();
                $t->integer('user_id')->index();
                $t->string('provider', 50);
                $t->string('provider_user_id', 191);
                $t->string('email', 255)->nullable();
                $t->integer('created_at')->nullable();
                $t->unique(['provider', 'provider_user_id']);
            });
        }
        self::$tableReady = true;
    }
}
