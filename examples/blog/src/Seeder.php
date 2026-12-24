<?php

declare(strict_types=1);

namespace Blog;

/**
 * Demo content: an admin account, a dozen posts with tags (one of them a draft), a few comments and Uzbek
 * translations of three posts (their texts are in lang/uz.json, "seed.*").
 */
final class Seeder
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @return array{email: string, password: string, generated: bool, posts: int, comments: int, translations: int}|null null when the
     *   database already has posts
     */
    public function run(string $email, ?string $password): ?array
    {
        if ((int)$this->db->value('SELECT COUNT(*) FROM posts') > 0) {
            return null;
        }
        $generated = $password === null || $password === '';
        $password = $generated ? rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=') : $password;
        $userId = (new Users($this->db))->save($email, 'Admin', $password, Users::ADMIN);
        (new ActivityLog($this->db))->system('seed', 'user.created', 'user', $userId, mb_strtolower($email), ['role' => Users::ADMIN]);
        // the author page (/authors/admin): a bio in Markdown and a link
        $this->db->run('UPDATE users SET bio = ?, links = ?, updated_at = ? WHERE id = ?', [self::BIO, 'https://github.com/abbosjon-dev/phpn', Database::now(), $userId]);

        $posts = new Posts($this->db);
        $comments = new Comments($this->db);
        $now = time();
        $count = $commentCount = 0;
        $translated = [];
        foreach (self::POSTS as $i => [$title, $tags, $body, $published]) {
            $post = $posts->create(['title' => $title, 'body' => $body, 'tags' => $tags, 'published' => $published], $userId);
            // spread the dates over the last weeks, newest first
            $at = gmdate('Y-m-d H:i:s', $now - ($i * 3 + 1) * 86400 - $i * 3700);
            $this->db->run('UPDATE posts SET published_at = ?, created_at = ?, updated_at = ? WHERE id = ?',
                [$published ? $at : null, $at, $at, $post->id]);
            foreach (self::COMMENTS[$i] ?? [] as $comment) {
                [$author, $text] = $comment;
                $id = $comments->add($post, ['author' => $author, 'body' => $text], '127.0.0.1', $comment[2] ?? Comments::APPROVED);
                $this->db->run('UPDATE comments SET created_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', strtotime("$at UTC") + 3600 * (++$commentCount % 7 + 1)), $id]);
            }
            $count++;
            if (in_array($i, self::TRANSLATED, true)) {
                $translated[$post->id] = $at;
            }
        }
        return ['email' => $email, 'password' => $password, 'generated' => $generated, 'posts' => $count, 'comments' => $commentCount,
            'translations' => $this->translate($posts, $translated)];
    }

    /** the posts (by their index in POSTS) that get a translation into every other language */
    private const TRANSLATED = [0, 1, 10];

    /**
     * The translations of the seeded posts: "seed.<index>.title" (body, excerpt, slug) of each language's lang file,
     * dated like the post (a fresh database's sitemap stays as old as its posts).
     * @param array<int, string> $translated post id => its date
     */
    private function translate(Posts $posts, array $translated): int
    {
        $translations = new Translations($this->db);
        $before = locale();
        $n = 0;
        try {
            foreach ($translated as $id => $at) {
                $post = $posts->find($id);
                $index = array_search($id, array_keys($translated), true);
                $input = [];
                foreach (Locales::others() as $l) {
                    locale($l);
                    $key = 'seed.' . self::TRANSLATED[$index];
                    if (!\Phpn\I18n::has("$key.title") || t("$key.title") === "$key.title") {
                        continue;
                    }
                    $input[$l] = ['title' => t("$key.title"), 'slug' => t("$key.slug"), 'body' => t("$key.body"), 'excerpt' => t("$key.excerpt"),
                        'seo_title' => '', 'seo_description' => ''];
                }
                $n += count($translations->save($post, $input));
                $this->db->run('UPDATE post_translations SET created_at = ?, updated_at = ? WHERE post_id = ?', [$at, $at, $id]);
            }
        } finally {
            locale($before);
        }
        return $n;
    }

    private const BIO = <<<'MD'
Writes about **compiling PHP** to native code, small servers and shipping software as one file.

This page, the posts and the feeds come from a single binary built with phpn.
MD;

    /** title, tags, Markdown body, published */
    private const POSTS = [
        ['One binary, zero dependencies', 'phpn, deployment', <<<'MD'
This blog is a PHP program. It is also a **single native binary**: the PHP source was compiled to C and then to
machine code, together with the templates, the stylesheet and the translations.

## What is inside

- an HTTP server with keep-alive and several worker processes
- SQLite (or PostgreSQL, when `DATABASE_URL` says so)
- sessions, CSRF tokens, password hashing and rate limiting
- a JSON API next to the HTML pages

Copy it to a server, run `./blog migrate` and `./blog serve`, and that is the whole deployment.

> The best dependency is the one you do not have to install.
MD, true],
        ['Writing posts in Markdown', 'markdown, writing', <<<'MD'
Posts are written in Markdown and rendered to HTML on the server. The renderer is about two hundred lines of
plain PHP: no library, no extension.

### Supported syntax

1. Headings, paragraphs and *emphasis*
2. **Bold**, ~~strike-through~~ and `inline code`
3. Links like [the phpn docs](https://github.com/abbosjon-dev/phpn) and images
4. Lists, quotes and fenced code blocks

```php
echo Markdown::toHtml('# Hello **world**');
```

Raw HTML is escaped, so a post — or a comment — cannot smuggle in a `<script>` tag.
MD, true],
        ['Full-text search with SQLite FTS5', 'sqlite, search', <<<'MD'
The search box uses SQLite's **FTS5** extension when the SQLite library has it. Posts are indexed by triggers,
results are ranked with `bm25()` and every word matches as a prefix: *compil* finds *compiler* and *compiled*.
The words found are marked in the title and in a short snippet of the text.

Without FTS5 — or on PostgreSQL — the same search falls back to `LIKE` (or `ILIKE`). Slower on a large blog,
but the results are the same for a small one.
MD, true],
        ['Sessions without a framework', 'security, php', <<<'MD'
Logging in creates a server-side session: the cookie holds a random token, the database holds its SHA-256 hash,
the user and a CSRF token. Every form that changes something sends the CSRF token back.

- cookies are `HttpOnly` and `SameSite=Lax` (and `Secure` behind HTTPS)
- passwords are hashed with `password_hash()`
- failed logins are rate limited per client
MD, true],
        ['Pagination that keeps its place', 'php, web', <<<'MD'
Five posts per page, newest first. The pager keeps the other query values, so page two of a search is still a
search. Ask for page 999 and you get the last page instead of an empty one.
MD, true],
        ['A JSON API next to the HTML', 'api, web', <<<'MD'
Everything on this site is also available as JSON:

```bash
curl https://blog.example.com/api/posts
curl https://blog.example.com/api/posts/a-json-api-next-to-the-html
```

Writing needs a token: `Authorization: Bearer $API_TOKEN`. Without `API_TOKEN` set, the API is read-only.
MD, true],
        ['Comments, validation and rate limits', 'security, web', <<<'MD'
Anyone can comment. The name and the text are required, the e-mail address is optional, and a client can post
three comments a minute. A hidden field catches the simplest bots, and new comments wait in the moderation queue
(*Admin*, *Comments*) until they are approved — or marked as spam.

When something is wrong, the form comes back with a message next to the field and the text you typed.
MD, true],
        ['RSS still matters', 'web, writing', <<<'MD'
Feed readers never went away. `/feed.xml` (RSS 2.0) and `/atom.xml` (Atom) list the twenty newest posts with
their full text, tags and dates.
MD, true],
        ['Deploying to Fly.io', 'deployment, docker', <<<'MD'
The Dockerfile builds the binary in one stage and copies it into a slim image in the next. SQLite lives on a Fly
volume mounted at `/data`; the health check calls `/api/health`.

```bash
fly launch --no-deploy --copy-config
fly volumes create blog_data --size 1 --region fra
fly deploy
```
MD, true],
        ['PostgreSQL when you outgrow one file', 'postgresql, deployment', <<<'MD'
SQLite is the default and handles a lot of traffic. When several machines need the same data, set
`DATABASE_URL=postgres://user:password@host:5432/blog` and run the migrations again — the same binary speaks both.
MD, true],
        ['Translations', 'i18n, writing', <<<'MD'
The interface is in English and Uzbek. The texts live in `lang/en.json` and `lang/uz.json` and are compiled
into the binary; `?lang=uz` switches the language and a cookie remembers it.
MD, true],
        ['Hello, world', 'phpn', <<<'MD'
The first post. Everything starts somewhere.
MD, true],
        ['Ideas for the next posts', 'writing', <<<'MD'
A draft: only signed-in admins see it.

- image uploads
- scheduled publishing
MD, false],
    ];

    /** index of the post => [author, text] */
    private const COMMENTS = [
        0 => [['Dilnoza', 'Deployed my own copy in five minutes. The binary is smaller than most Docker base images!'],
            ['Sam', 'Does it really run with no PHP installed on the server?'],
            ['Admin', 'Yes — the server only needs the binary (and libpq for PostgreSQL).']],
        1 => [['Ravi', "Comments are plain text, but links work: https://github.com/abbosjon-dev/phpn.\n\nAnd *stars* stay stars."]],
        2 => [['Jonas', 'bm25 ranking with a 5x weight on the title is a good default.']],
        5 => [['Aziz', 'The API made it easy to write posts from my editor.']],
        6 => [['Mira', 'Does moderation also hold comments from people who commented before?', Comments::PENDING],
            ['Cheap Pills', 'Great post!!! Visit https://spam.example/pills for discounts', Comments::SPAM]],
    ];
}
