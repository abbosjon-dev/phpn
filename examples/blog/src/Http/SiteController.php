<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\Assets;
use Blog\Authors;
use Blog\OgImage;
use Blog\Sitemap;
use Blog\CommentMail;
use Blog\Comments;
use Blog\Feed;
use Blog\Markdown;
use Blog\Post;
use Blog\Posts;
use Blog\RateLimiter;
use Blog\Search;
use Blog\Uploads;
use Blog\View;
use Blog\Views;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/**
 * The public pages: posts, tags, authors, search, comments, the RSS and Atom feeds, the sitemap, robots.txt and
 * static files. Pages pass `seo` to the layout: canonical path, link preview (Open Graph, Twitter card), JSON-LD and
 * noindex.
 */
final class SiteController
{
    public function __construct(
        private Posts $posts,
        private Comments $comments,
        private RateLimiter $limiter,
        private Uploads $uploads,
        private View $view,
        private CommentMail $mail,
        private Authors $authors,
        private Views $views,
    ) {
    }

    public function home(Context $c): Response
    {
        $page = $this->posts->paginate($c->page(), $c->config->perPage);
        return $this->view->page($c, 'home', [
            'page' => $page,
            'tags' => $this->posts->tagCloud(),
            'heading' => null,
            'seo' => ['canonical' => self::paged('/', $page->page), 'jsonLd' => [
                '@context' => 'https://schema.org', '@type' => 'Blog', 'name' => $c->config->title, 'url' => $c->baseUrl() . '/',
                'description' => t('home.tagline'), 'inLanguage' => locale()]],
        ]);
    }

    /** GET /tags: every tag with published posts, by name, with the number of posts */
    public function tags(Context $c): Response
    {
        return $this->view->page($c, 'tags', [
            'title' => t('tags.title'),
            'description' => t('tags.description', title: $c->config->title),
            'tags' => $this->posts->tagIndex(),
            'seo' => ['canonical' => '/tags'],
        ]);
    }

    public function tag(Context $c): Response
    {
        $slug = $c->param('tag');
        $name = $this->posts->tagName($slug) ?? throw new HttpError(t('error.not_found'), 404);
        $page = $this->posts->paginate($c->page(), $c->config->perPage, $slug);
        if ($page->total === 0) {
            throw new HttpError(t('error.not_found'), 404); // a tag of drafts only
        }
        $path = '/tags/' . rawurlencode($slug);
        $feed = self::tagFeedPath($slug);
        return $this->view->page($c, 'home', [
            'title' => t('tag.title', tag: $name),
            'description' => t('tag.description', tag: $name, n: $page->total, title: $c->config->title),
            'page' => $page,
            'tags' => $this->posts->tagCloud(),
            'heading' => t('tag.title', tag: $name),
            'feed' => $feed,
            'seo' => ['canonical' => self::paged($path, $page->page),
                'feeds' => [['title' => t('tag.feed_title', title: $c->config->title, tag: $name), 'href' => $feed]]],
        ]);
    }

    /** a tag's feed address: /tag/{slug}/feed.xml (/tags/{slug}/feed.xml answers too) */
    public static function tagFeedPath(string $slug): string
    {
        return '/tag/' . rawurlencode($slug) . '/feed.xml';
    }

    /**
     * GET /tag/{tag}/feed.xml (and /tags/{tag}/feed.xml): RSS 2.0 of the newest published posts with the tag; 404 for
     * an unknown tag or one of drafts and scheduled posts only, like the tag page.
     */
    public function tagFeed(Context $c): Response
    {
        $slug = $c->param('tag');
        $name = $this->posts->tagName($slug) ?? throw new HttpError(t('error.not_found'), 404);
        $posts = $this->posts->paginate(1, Feed::SIZE, $slug)->items;
        if ($posts === []) {
            throw new HttpError(t('error.not_found'), 404);
        }
        return $this->feedResponse($c, 'rss', 'application/rss+xml', $posts, t('tag.feed_title', title: $c->config->title, tag: $name),
            self::tagFeedPath($slug), '/tags/' . rawurlencode($slug));
    }

    /** GET /authors/{slug}/feed.xml: RSS 2.0 of the author's newest published posts */
    public function authorFeed(Context $c): Response
    {
        $author = $this->authors->findBySlug($c->param('slug')) ?? throw new HttpError(t('error.not_found'), 404);
        $posts = $this->posts->paginate(1, Feed::SIZE, null, false, $author->id)->items;
        return $this->feedResponse($c, 'rss', 'application/rss+xml', $posts, t('author.feed_title', title: $c->config->title, name: $author->name),
            $author->url() . '/feed.xml', $author->url());
    }

    /** GET /authors/{slug}: the author's profile and published posts, paginated */
    public function author(Context $c): Response
    {
        $author = $this->authors->findBySlug($c->param('slug')) ?? throw new HttpError(t('error.not_found'), 404);
        $page = $this->posts->paginate($c->page(), $c->config->perPage, null, false, $author->id);
        $base = $c->baseUrl();
        $person = ['@context' => 'https://schema.org', '@type' => 'Person', 'name' => $author->name, 'url' => $base . $author->url()];
        if ($author->bio !== '') {
            $person['description'] = $author->summary(300);
        }
        if ($author->avatar !== null) {
            $person['image'] = $base . $author->avatarUrl(256);
        }
        if ($author->links) {
            $person['sameAs'] = $author->links;
        }
        $feed = $author->url() . '/feed.xml';
        return $this->view->page($c, 'author', [
            'title' => $author->name,
            'feed' => $feed,
            'description' => $author->bio !== '' ? $author->summary(160) : t('author.description', name: $author->name, title: $c->config->title),
            'author' => $author,
            'page' => $page,
            'seo' => [
                'canonical' => self::paged($author->url(), $page->page),
                'type' => 'profile',
                'image' => $author->avatar !== null ? ['url' => $author->avatarUrl(256), 'width' => 256, 'height' => 256, 'alt' => $author->name] : null,
                'card' => $author->avatar !== null ? 'summary' : null,
                'jsonLd' => $person,
                'feeds' => [['title' => t('author.feed_title', title: $c->config->title, name: $author->name), 'href' => $feed]],
            ],
        ]);
    }

    /** GET /search?q=: ranked results (FTS5, or LIKE), the words marked in the title and a snippet of the text */
    public function search(Context $c): Response
    {
        $q = trim(mb_substr((string)$c->input('q', ''), 0, 200));
        $page = $this->posts->search($q, $c->page(), $c->config->perPage);
        $words = Search::words($q);
        return $this->view->page($c, 'search', [
            'title' => $q !== '' ? t('search.title', q: $q) : t('search.heading'),
            'q' => $q,
            'page' => $page,
            'words' => $words,
            'seo' => ['noindex' => true],
        ]);
    }

    public function show(Context $c): Response
    {
        // signed-in admins also see drafts (the editor's "view" link)
        $post = $this->posts->findBySlug($c->param('slug'), $c->user() !== null);
        if ($post === null) {
            // an address the post had before its slug changed: moved permanently
            $new = $this->posts->renamedTo($c->param('slug'), $c->user() !== null) ?? throw new HttpError(t('error.not_found'), 404);
            $query = $c->request->query ? '?' . http_build_query($c->request->query) : '';
            return Response::redirect('/posts/' . rawurlencode($new) . $query, 301);
        }
        // a read by a person: not a bot, a prefetch or a signed-in editor (the author reading the post)
        if ($post->published && $c->request->method === 'GET' && $c->user() === null
            && !Views::isBot((string)$c->request->header('user-agent', ''), $c->request->header('sec-purpose') ?? $c->request->header('purpose'))) {
            $this->views->record($post->id, $c->ip() . '|' . $c->request->header('user-agent', ''));
        }
        return $this->postPage($c, $post);
    }

    /**
     * GET /admin/posts/{id}/preview: the post as readers will see it, drafts and scheduled posts included, with a
     * banner; only for signed-in editors (App guards /admin), never indexed and not counted as a view.
     */
    public function preview(Context $c): Response
    {
        $id = $c->param('id');
        $post = (ctype_digit($id) ? $this->posts->find((int)$id) : null) ?? throw new HttpError(t('error.not_found'), 404);
        return $this->postPage($c, $post, preview: true);
    }

    /**
     * POST /posts/{slug}/comments: validation errors show the form again with the input; too many -> 429. With
     * COMMENT_MODERATION (the default) the comment waits for approval, except from a signed-in admin.
     */
    public function comment(Context $c): Response
    {
        $post = $this->posts->findBySlug($c->param('slug')) ?? throw new HttpError(t('error.not_found'), 404);
        $input = ['author' => (string)$c->input('author', ''), 'email' => (string)$c->input('email', ''), 'body' => (string)$c->input('body', '')];
        if ((string)$c->input('website', '') !== '') {
            return Response::redirect("/posts/{$post->slug}#comments", 303); // the hidden honeypot field: a bot
        }
        try {
            $data = $this->comments->validate($input);
        } catch (HttpError $e) {
            return $this->postPage($c, $post, $input, $e->errors(), 422);
        }
        // only valid comments count towards the limit, so a typo does not lock anyone out; signed-in admins have none
        $user = $c->user();
        $bucket = 'comment:' . $c->ip();
        if ($user === null && !$this->limiter->hit($bucket, $c->config->commentLimit, $c->config->commentWindow)) {
            $wait = max(1, $this->limiter->retryAfter($bucket));
            return $this->postPage($c, $post, $input, ['body' => t('comment.too_fast', n: $wait)], 429)->header('Retry-After', (string)$wait);
        }
        $status = $c->config->commentModeration && $user === null ? Comments::PENDING : Comments::APPROVED;
        $id = $this->comments->add($post, $data, $c->ip(), $status);
        $this->mail->send($post, $id, $data, $status, $c->baseUrl(), $user['id'] ?? null);
        if ($status === Comments::PENDING) {
            return Response::redirect("/posts/{$post->slug}?comment=held#comment-form", 303);
        }
        return Response::redirect("/posts/{$post->slug}#comment-$id", 303);
    }

    /** GET /feed.xml: RSS 2.0 of the 20 newest posts */
    public function feed(Context $c): Response
    {
        return $this->feedResponse($c, 'rss', 'application/rss+xml');
    }

    /** GET /atom.xml: the same posts as an Atom 1.0 feed */
    public function atom(Context $c): Response
    {
        return $this->feedResponse($c, 'atom', 'application/atom+xml');
    }

    /**
     * The feed, with Last-Modified (the newest change of a listed post): readers that send If-Modified-Since get 304.
     * @param ?list<Post> $posts default: the newest posts
     */
    private function feedResponse(Context $c, string $format, string $type, ?array $posts = null, ?string $title = null, string $self = '/feed.xml', string $home = '/'): Response
    {
        $posts ??= $this->posts->latest(Feed::SIZE);
        $title ??= $c->config->title;
        return $this->cached($c, Feed::updated($posts), "$type; charset=utf-8", static fn (): string => $format === 'atom'
            ? Feed::atom($title, $c->baseUrl(), $posts) : Feed::rss($title, $c->baseUrl(), $posts, $self, $home));
    }

    /**
     * GET /sitemap.xml: every public address with its last change; with more than Sitemap::MAX_URLS addresses an
     * index of /sitemap-<n>.xml parts.
     */
    public function sitemap(Context $c): Response
    {
        $entries = Sitemap::entries($this->posts, $this->authors);
        return $this->cached($c, Sitemap::updated($entries), 'application/xml; charset=utf-8', static fn (): string => count($entries) > Sitemap::MAX_URLS
            ? Sitemap::index($c->baseUrl(), $entries) : Sitemap::urlset($c->baseUrl(), $entries));
    }

    /** GET /sitemap-<n>.xml: the n-th part of a sitemap index */
    public function sitemapPart(Context $c): Response
    {
        $n = $c->param('n');
        $entries = Sitemap::entries($this->posts, $this->authors);
        $chunk = ctype_digit($n) && $n[0] !== '0' && count($entries) > Sitemap::MAX_URLS ? array_slice($entries, ((int)$n - 1) * Sitemap::MAX_URLS, Sitemap::MAX_URLS) : [];
        if ($chunk === []) {
            throw new HttpError(t('error.not_found'), 404);
        }
        return $this->cached($c, Sitemap::updated($chunk), 'application/xml; charset=utf-8', static fn (): string => Sitemap::urlset($c->baseUrl(), $chunk));
    }

    /** a generated document with Last-Modified; If-Modified-Since not older than $updated -> 304 */
    private function cached(Context $c, int $updated, string $type, \Closure $body): Response
    {
        $headers = ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=300', 'Last-Modified' => gmdate('D, d M Y H:i:s', $updated) . ' GMT'];
        $since = $c->request->header('if-modified-since');
        if ($since !== null && ($t = strtotime($since)) !== false && $t >= $updated) {
            return new Response('', 304, $headers);
        }
        return new Response($body(), 200, $headers);
    }

    /** GET /og-image.png: the default link preview picture */
    public function ogImage(Context $c): Response
    {
        $png = OgImage::png();
        $etag = '"' . substr(md5($png), 0, 16) . '"';
        if ($c->request->header('if-none-match') === $etag) {
            return new Response('', 304, ['ETag' => $etag]);
        }
        return new Response($png, 200, ['Content-Type' => 'image/png', 'ETag' => $etag, 'Cache-Control' => 'public, max-age=86400']);
    }

    public function asset(Context $c): Response
    {
        $name = $c->param('file');
        $body = Assets::get($name) ?? throw new HttpError(t('error.not_found'), 404);
        $etag = '"' . Assets::version($name) . '"';
        if ($c->request->header('if-none-match') === $etag) {
            return new Response('', 304, ['ETag' => $etag]);
        }
        return new Response($body, 200, ['Content-Type' => Assets::TYPES[$name], 'ETag' => $etag,
            'Cache-Control' => isset($c->request->query['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=3600']);
    }

    /**
     * GET /uploads/{name}: an uploaded image. Only names of the uploads table (32 hex digits + extension) are served,
     * with the type detected at upload time. Names are never reused, so browsers may keep the file for a year.
     */
    public function upload(Context $c): Response
    {
        $file = $this->uploads->find($c->param('name')) ?? throw new HttpError(t('error.not_found'), 404);
        $etag = '"' . substr($file['name'], 0, 32) . '"';
        $headers = ['Content-Type' => $file['mime'], 'ETag' => $etag, 'Cache-Control' => 'public, max-age=31536000, immutable',
            // should a browser ever render it as a document: no scripts, no plugins, nothing loaded
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
            'Content-Disposition' => 'inline'];
        if ($c->request->header('if-none-match') === $etag) {
            return new Response('', 304, $headers);
        }
        return new Response((string)file_get_contents($file['path']), 200, $headers);
    }

    public function robots(Context $c): Response
    {
        return Response::text("User-agent: *\nDisallow: /admin\nDisallow: /login\n\nSitemap: {$c->baseUrl()}/sitemap.xml\n");
    }

    /** "/tags/php" on page 1, "/tags/php?page=2" after it */
    private static function paged(string $path, int $page): string
    {
        return $page > 1 ? "$path?page=$page" : $path;
    }

    private function postPage(Context $c, Post $post, array $old = [], array $errors = [], int $status = 200, bool $preview = false): Response
    {
        $html = $post->html();
        $base = $c->baseUrl();
        $url = $base . '/posts/' . rawurlencode($post->slug);
        // the link preview picture: the cover image, or the first image of the text
        $image = $post->coverImage(1200) ?? $this->uploads->firstImage($html);
        $description = $post->excerpt(160);
        $ld = ['@context' => 'https://schema.org', '@type' => 'BlogPosting', 'headline' => mb_substr($post->title, 0, 110),
            'description' => $description, 'url' => $url, 'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
            'datePublished' => Post::iso($post->date()), 'dateModified' => Post::iso($post->modified()),
            'image' => $base . ($image['url'] ?? '/og-image.png'), 'inLanguage' => locale(),
            'wordCount' => str_word_count(Markdown::plain($post->body)),
            'publisher' => ['@type' => 'Organization', 'name' => $c->config->title, 'url' => "$base/", 'logo' => ['@type' => 'ImageObject', 'url' => "$base/og-image.png"]]];
        if ($post->author !== null) {
            $ld['author'] = ['@type' => 'Person', 'name' => $post->author] + ($post->authorSlug !== null ? ['url' => $base . '/authors/' . rawurlencode($post->authorSlug)] : []);
        }
        if ($post->tags) {
            $ld['keywords'] = array_column($post->tags, 'name');
        }
        $gallery = $this->uploads->gallery($post->id);
        return $this->view->page($c, 'post', [
            'title' => $post->title,
            'gallery' => $gallery,
            'scripts' => $gallery !== [] ? ['gallery.js'] : [], // the lightbox
            'description' => $description,
            'seo' => [
                'canonical' => '/posts/' . rawurlencode($post->slug),
                'type' => 'article',
                'noindex' => !$post->published || $preview,
                'image' => $image !== null ? $image + ['alt' => $post->title] : null,
                'article' => ['published' => Post::iso($post->date()), 'modified' => Post::iso($post->modified()),
                    'author' => $post->authorSlug !== null ? $base . '/authors/' . rawurlencode($post->authorSlug) : null, 'tags' => array_column($post->tags, 'name')],
                'jsonLd' => $post->published ? $ld : null,
            ],
            'post' => $post,
            'body' => $this->uploads->responsive($html), // uploaded images with their resized copies (srcset)
            'comments' => $this->comments->forPost($post->id),
            'old' => $old + ['author' => '', 'email' => '', 'body' => ''],
            'errors' => $errors,
            'held' => !$errors && ($c->request->query['comment'] ?? '') === 'held',
            'preview' => $preview,
        ], $status);
    }
}
