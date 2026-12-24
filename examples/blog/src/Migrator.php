<?php

declare(strict_types=1);

namespace Blog;

use Phpn\Encrypter;

/**
 * Schema migrations, in order. Each runs once and is recorded in the `migrations` table; the SQL is written for both
 * SQLite and PostgreSQL. Add a new one at the end — never change one that has shipped.
 */
final class Migrator
{
    /** @param ?Encrypter $encrypter the application key: 009 encrypts the 2FA secrets stored before it */
    public function __construct(private Database $db, private ?Encrypter $encrypter = null)
    {
    }

    /** @return array<string, callable(Database): void> name => migration */
    private function migrations(): array
    {
        return [
            '001_create_users' => $this->createUsers(...),
            '002_create_posts' => $this->createPosts(...),
            '003_create_comments' => $this->createComments(...),
            '004_create_sessions_and_rate_limits' => $this->createSessions(...),
            '005_posts_full_text_search' => $this->createSearchIndex(...),
            '006_create_uploads' => $this->createUploads(...),
            '007_create_drafts' => $this->createDrafts(...),
            '008_two_factor_auth' => $this->addTwoFactor(...),
            '009_encrypt_totp_secrets' => $this->encryptTotpSecrets(...),
            '010_upload_variants' => $this->addUploadVariants(...),
            '011_comment_moderation' => $this->addCommentModeration(...),
            '012_author_profiles' => $this->addAuthorProfiles(...),
            '013_post_slug_history' => $this->createPostSlugs(...),
            '014_post_status_and_schedule' => $this->addPostStatus(...),
            '015_post_cover_image' => $this->addPostCover(...),
            '016_post_views' => $this->addPostViews(...),
            '017_post_gallery' => $this->addPostGallery(...),
            '018_moderation_and_notifications' => $this->addModerationAndNotifications(...),
            '019_translations_roles_activity_log' => $this->addTranslationsRolesActivity(...),
        ];
    }

    /** runs the pending migrations; returns their names */
    public function migrate(): array
    {
        $this->db->pdo->exec('CREATE TABLE IF NOT EXISTS migrations (name VARCHAR(190) PRIMARY KEY, ran_at VARCHAR(19) NOT NULL)');
        $done = array_column($this->db->all('SELECT name FROM migrations'), 'name', 'name');
        $ran = [];
        foreach ($this->migrations() as $name => $migration) {
            if (isset($done[$name])) {
                continue;
            }
            $this->db->transaction(function (Database $db) use ($name, $migration): void {
                $migration($db);
                $db->run('INSERT INTO migrations (name, ran_at) VALUES (?, ?)', [$name, Database::now()]);
            });
            $ran[] = $name;
        }
        return $ran;
    }

    /** @return array<string, ?string> every migration => when it ran (null: pending) */
    public function status(): array
    {
        $done = $this->db->hasTable('migrations') ? array_column($this->db->all('SELECT name, ran_at FROM migrations'), 'ran_at', 'name') : [];
        $out = [];
        foreach (array_keys($this->migrations()) as $name) {
            $out[$name] = $done[$name] ?? null;
        }
        return $out;
    }

    private function id(): string
    {
        return $this->db->driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    private function createUsers(Database $db): void
    {
        $db->pdo->exec("CREATE TABLE users (
            id {$this->id()},
            email VARCHAR(190) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            created_at VARCHAR(19) NOT NULL
        )");
    }

    private function createPosts(Database $db): void
    {
        $db->pdo->exec("CREATE TABLE posts (
            id {$this->id()},
            user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
            title VARCHAR(200) NOT NULL,
            slug VARCHAR(220) NOT NULL UNIQUE,
            body TEXT NOT NULL,
            published INTEGER NOT NULL DEFAULT 0,
            published_at VARCHAR(19),
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )");
        $db->pdo->exec('CREATE INDEX posts_published ON posts (published, published_at)');
        $db->pdo->exec("CREATE TABLE tags (
            id {$this->id()},
            name VARCHAR(50) NOT NULL,
            slug VARCHAR(60) NOT NULL UNIQUE
        )");
        $db->pdo->exec('CREATE TABLE post_tag (
            post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            tag_id BIGINT NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
            PRIMARY KEY (post_id, tag_id)
        )');
    }

    private function createComments(Database $db): void
    {
        $db->pdo->exec("CREATE TABLE comments (
            id {$this->id()},
            post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            author VARCHAR(80) NOT NULL,
            email VARCHAR(190),
            body TEXT NOT NULL,
            ip VARCHAR(64),
            created_at VARCHAR(19) NOT NULL
        )");
        $db->pdo->exec('CREATE INDEX comments_post ON comments (post_id, created_at)');
    }

    private function createSessions(Database $db): void
    {
        // id: SHA-256 of the cookie value, so a leaked database does not hand out live sessions
        $db->pdo->exec('CREATE TABLE sessions (
            id CHAR(64) PRIMARY KEY,
            user_id BIGINT REFERENCES users(id) ON DELETE CASCADE,
            csrf CHAR(64) NOT NULL,
            data TEXT NOT NULL,
            expires_at BIGINT NOT NULL
        )');
        $db->pdo->exec('CREATE TABLE rate_limits (
            bucket VARCHAR(190) PRIMARY KEY,
            hits INTEGER NOT NULL,
            reset_at BIGINT NOT NULL
        )');
    }

    /**
     * SQLite with FTS5: an external-content index over posts (title, body), kept in sync by triggers. Without FTS5
     * (or on PostgreSQL) nothing is created and search falls back to LIKE / ILIKE.
     */
    private function createSearchIndex(Database $db): void
    {
        if (!$db->supportsFts5()) {
            return;
        }
        $db->pdo->exec("CREATE VIRTUAL TABLE posts_fts USING fts5(title, body, content='posts', content_rowid='id', tokenize='unicode61 remove_diacritics 2')");
        $db->pdo->exec("CREATE TRIGGER posts_ai AFTER INSERT ON posts BEGIN
            INSERT INTO posts_fts (rowid, title, body) VALUES (new.id, new.title, new.body);
        END");
        $db->pdo->exec("CREATE TRIGGER posts_ad AFTER DELETE ON posts BEGIN
            INSERT INTO posts_fts (posts_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
        END");
        $db->pdo->exec("CREATE TRIGGER posts_au AFTER UPDATE ON posts BEGIN
            INSERT INTO posts_fts (posts_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
            INSERT INTO posts_fts (rowid, title, body) VALUES (new.id, new.title, new.body);
        END");
        $db->pdo->exec("INSERT INTO posts_fts (posts_fts) VALUES ('rebuild')");
    }

    private function createUploads(Database $db): void
    {
        // name: the random file name in UPLOAD_DIR; post_id stays NULL until the post the image was uploaded for is saved
        $db->pdo->exec("CREATE TABLE uploads (
            id {$this->id()},
            post_id BIGINT REFERENCES posts(id) ON DELETE SET NULL,
            user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
            name VARCHAR(64) NOT NULL UNIQUE,
            original VARCHAR(200) NOT NULL,
            mime VARCHAR(40) NOT NULL,
            size BIGINT NOT NULL,
            width INTEGER NOT NULL,
            height INTEGER NOT NULL,
            created_at VARCHAR(19) NOT NULL
        )");
        $db->pdo->exec('CREATE INDEX uploads_post ON uploads (post_id)');
    }

    private function createDrafts(Database $db): void
    {
        // post_key: a post id, or "new" for a post that was never saved
        $db->pdo->exec("CREATE TABLE drafts (
            id {$this->id()},
            user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            post_key VARCHAR(20) NOT NULL,
            title VARCHAR(200) NOT NULL,
            slug VARCHAR(220) NOT NULL,
            tags VARCHAR(300) NOT NULL,
            body TEXT NOT NULL,
            published INTEGER NOT NULL DEFAULT 0,
            saved_at VARCHAR(19) NOT NULL,
            UNIQUE (user_id, post_key)
        )");
    }

    private function addTwoFactor(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE users ADD COLUMN totp_secret VARCHAR(64)');
        $db->pdo->exec('ALTER TABLE users ADD COLUMN totp_last_step BIGINT');
        // code_hash: SHA-256 of the code; used_at is set when it is used
        $db->pdo->exec("CREATE TABLE recovery_codes (
            id {$this->id()},
            user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            code_hash CHAR(64) NOT NULL,
            used_at VARCHAR(19),
            created_at VARCHAR(19) NOT NULL
        )");
        $db->pdo->exec('CREATE INDEX recovery_codes_user ON recovery_codes (user_id, code_hash)');
    }

    /** users.totp_secret holds "v2:..." payloads (APP_KEY) instead of the plain Base32 secret */
    private function encryptTotpSecrets(Database $db): void
    {
        if ($db->driver === 'pgsql') {
            $db->pdo->exec('ALTER TABLE users ALTER COLUMN totp_secret TYPE TEXT');
        }
        $plain = (int)$db->value("SELECT COUNT(*) FROM users WHERE totp_secret IS NOT NULL AND totp_secret <> ''");
        if ($plain === 0) {
            return;
        }
        if ($this->encrypter === null) {
            throw new \RuntimeException("APP_KEY is not set: it is needed to encrypt the 2FA secrets of $plain account(s)");
        }
        TwoFactor::encryptStored($db, $this->encrypter);
    }

    private function addUploadVariants(Database $db): void
    {
        // the widths of an upload's resized copies, comma-separated ("400,1200"; empty: none)
        $db->pdo->exec("ALTER TABLE uploads ADD COLUMN variants VARCHAR(100) NOT NULL DEFAULT ''");
    }

    private function addCommentModeration(Database $db): void
    {
        // pending (held for moderation), approved (shown) or spam; comments from before moderation were public
        $db->pdo->exec("ALTER TABLE comments ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'approved'");
        $db->pdo->exec('CREATE INDEX comments_status ON comments (status, created_at)');
    }

    /** a public profile per user: /authors/{slug} with a bio (Markdown), links and an avatar (an upload's name) */
    private function addAuthorProfiles(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE users ADD COLUMN slug VARCHAR(120)');
        $db->pdo->exec("ALTER TABLE users ADD COLUMN bio TEXT NOT NULL DEFAULT ''");
        // one http(s) URL a line
        $db->pdo->exec("ALTER TABLE users ADD COLUMN links TEXT NOT NULL DEFAULT ''");
        $db->pdo->exec('ALTER TABLE users ADD COLUMN avatar VARCHAR(64)');
        $db->pdo->exec('ALTER TABLE users ADD COLUMN updated_at VARCHAR(19)');
        foreach ($db->all('SELECT id, name, email FROM users ORDER BY id') as $u) {
            $db->run('UPDATE users SET slug = ? WHERE id = ?', [Authors::uniqueSlug($db, (string)$u['name'], (string)$u['email'], (int)$u['id']), (int)$u['id']]);
        }
        $db->pdo->exec('CREATE UNIQUE INDEX users_slug ON users (slug)');
    }

    /** the URL names a post had before: /posts/<old slug> answers 301 to the post's current address */
    private function createPostSlugs(Database $db): void
    {
        $db->pdo->exec('CREATE TABLE post_slugs (
            slug VARCHAR(220) PRIMARY KEY,
            post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            created_at VARCHAR(19) NOT NULL
        )');
        $db->pdo->exec('CREATE INDEX post_slugs_post ON post_slugs (post_id)');
    }

    /**
     * status: draft, scheduled or published (posts.published stays, kept in step: every public query reads it);
     * publish_at: when a scheduled post goes live (UTC). The editor's autosave keeps both too.
     */
    private function addPostStatus(Database $db): void
    {
        $db->pdo->exec("ALTER TABLE posts ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'draft'");
        $db->pdo->exec('ALTER TABLE posts ADD COLUMN publish_at VARCHAR(19)');
        $db->pdo->exec("UPDATE posts SET status = 'published' WHERE published = 1");
        $db->pdo->exec('CREATE INDEX posts_status ON posts (status, publish_at)');
        $db->pdo->exec("ALTER TABLE drafts ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT ''");
        $db->pdo->exec("ALTER TABLE drafts ADD COLUMN publish_at VARCHAR(19) NOT NULL DEFAULT ''");
    }

    /** cover: the name of an upload of the post (uploads.name), shown above the text, on cards and in link previews */
    private function addPostCover(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE posts ADD COLUMN cover VARCHAR(64)');
    }

    /** views: how often the post page was read (not by bots, not by signed-in editors), added up in batches */
    private function addPostViews(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE posts ADD COLUMN views BIGINT NOT NULL DEFAULT 0');
        $db->pdo->exec('CREATE INDEX posts_views ON posts (views)');
    }

    /**
     * A post's gallery: its uploads with a gallery_position (1, 2, ...; NULL: not in the gallery, e.g. an image of
     * the text or the cover) and an alt text each.
     */
    private function addPostGallery(Database $db): void
    {
        $db->pdo->exec('ALTER TABLE uploads ADD COLUMN gallery_position INTEGER');
        $db->pdo->exec("ALTER TABLE uploads ADD COLUMN alt VARCHAR(300) NOT NULL DEFAULT ''");
        $db->pdo->exec('CREATE INDEX uploads_gallery ON uploads (post_id, gallery_position)');
    }

    /**
     * settings: what the admin changes on the site (the moderation mode, the link limit, the word blocklist) and the
     * content version of the feed and sitemap caches; per-user notification settings; per comment the reason it was
     * held, whether its writer wants an e-mail once it is approved and the language it was written in; the addresses
     * that unsubscribed from a kind of mail; and the mail queue (MAIL_QUEUE=database, delivered by `blog queue:work`).
     */
    private function addModerationAndNotifications(Database $db): void
    {
        $db->pdo->exec('CREATE TABLE settings (
            name VARCHAR(64) PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at VARCHAR(19) NOT NULL
        )');
        $db->pdo->exec('ALTER TABLE users ADD COLUMN notify_comments INTEGER NOT NULL DEFAULT 1');
        $db->pdo->exec('ALTER TABLE users ADD COLUMN notify_moderation INTEGER NOT NULL DEFAULT 1');
        $db->pdo->exec('ALTER TABLE comments ADD COLUMN reason VARCHAR(20)');
        $db->pdo->exec('ALTER TABLE comments ADD COLUMN notify INTEGER NOT NULL DEFAULT 0');
        $db->pdo->exec('ALTER TABLE comments ADD COLUMN locale VARCHAR(5)');
        $db->pdo->exec('CREATE INDEX comments_email ON comments (email, status)');
        $db->pdo->exec('CREATE TABLE mail_unsubscribes (
            email VARCHAR(190) NOT NULL,
            kind VARCHAR(20) NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            PRIMARY KEY (email, kind)
        )');
        // message: the JSON of the message (Mailer::encode()); available_at: Unix time of the next attempt
        $db->pdo->exec("CREATE TABLE mail_queue (
            id {$this->id()},
            message TEXT NOT NULL,
            attempts INTEGER NOT NULL DEFAULT 0,
            available_at BIGINT NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            sent_at VARCHAR(19),
            error TEXT
        )");
        $db->pdo->exec('CREATE INDEX mail_queue_due ON mail_queue (sent_at, available_at)');
    }

    /**
     * Post translations: per language a title, slug, body, excerpt and SEO title / description (the default language
     * keeps its own in posts; excerpt and seo_*: empty means "made from the text"); source_hash is the hash of the
     * default text the translation was made from (Translations::sourceHash()): when the original changes the editor
     * marks the translation outdated. SQLite with FTS5 indexes them like the posts (search in a language).
     * users.role: admin (everything) or editor (posts and comments; not the settings, users or the activity log).
     * activity_log: who did what, from which address and browser (ActivityLog), pruned after the retention setting.
     */
    private function addTranslationsRolesActivity(Database $db): void
    {
        $db->pdo->exec("ALTER TABLE posts ADD COLUMN excerpt TEXT NOT NULL DEFAULT ''");
        $db->pdo->exec("ALTER TABLE posts ADD COLUMN seo_title VARCHAR(200) NOT NULL DEFAULT ''");
        $db->pdo->exec("ALTER TABLE posts ADD COLUMN seo_description VARCHAR(300) NOT NULL DEFAULT ''");
        $db->pdo->exec("CREATE TABLE post_translations (
            id {$this->id()},
            post_id BIGINT NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
            locale VARCHAR(5) NOT NULL,
            title VARCHAR(200) NOT NULL,
            slug VARCHAR(220) NOT NULL,
            body TEXT NOT NULL,
            excerpt TEXT NOT NULL DEFAULT '',
            seo_title VARCHAR(200) NOT NULL DEFAULT '',
            seo_description VARCHAR(300) NOT NULL DEFAULT '',
            source_hash CHAR(64) NOT NULL,
            created_at VARCHAR(19) NOT NULL,
            updated_at VARCHAR(19) NOT NULL,
            UNIQUE (post_id, locale),
            UNIQUE (locale, slug)
        )");
        if ($db->supportsFts5()) {
            $db->pdo->exec("CREATE VIRTUAL TABLE post_translations_fts USING fts5(title, body, content='post_translations', content_rowid='id', tokenize='unicode61 remove_diacritics 2')");
            $db->pdo->exec("CREATE TRIGGER post_translations_ai AFTER INSERT ON post_translations BEGIN
                INSERT INTO post_translations_fts (rowid, title, body) VALUES (new.id, new.title, new.body);
            END");
            $db->pdo->exec("CREATE TRIGGER post_translations_ad AFTER DELETE ON post_translations BEGIN
                INSERT INTO post_translations_fts (post_translations_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
            END");
            $db->pdo->exec("CREATE TRIGGER post_translations_au AFTER UPDATE ON post_translations BEGIN
                INSERT INTO post_translations_fts (post_translations_fts, rowid, title, body) VALUES ('delete', old.id, old.title, old.body);
                INSERT INTO post_translations_fts (rowid, title, body) VALUES (new.id, new.title, new.body);
            END");
        }
        $db->pdo->exec("ALTER TABLE users ADD COLUMN role VARCHAR(10) NOT NULL DEFAULT 'admin'");
        // user_id: NULL for the system (the scheduler, the command line, the API token) and for failed logins of
        // unknown addresses; actor: the name shown (the user's e-mail address then, or "scheduler", "api", ...)
        $db->pdo->exec("CREATE TABLE activity_log (
            id {$this->id()},
            user_id BIGINT REFERENCES users(id) ON DELETE SET NULL,
            actor VARCHAR(190) NOT NULL,
            action VARCHAR(40) NOT NULL,
            subject_type VARCHAR(20),
            subject_id BIGINT,
            summary VARCHAR(300) NOT NULL DEFAULT '',
            details TEXT NOT NULL DEFAULT '',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            user_agent VARCHAR(300) NOT NULL DEFAULT '',
            created_at VARCHAR(19) NOT NULL
        )");
        $db->pdo->exec('CREATE INDEX activity_log_created ON activity_log (created_at)');
        $db->pdo->exec('CREATE INDEX activity_log_action ON activity_log (action, created_at)');
        $db->pdo->exec('CREATE INDEX activity_log_user ON activity_log (user_id, created_at)');
    }
}
