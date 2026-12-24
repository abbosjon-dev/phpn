<?php

declare(strict_types=1);

namespace Blog\Http;

use Blog\ActivityLog;
use Blog\Comments;
use Blog\Database;
use Blog\Post;
use Blog\Posts;
use Blog\Uploads;
use Phpn\Http\HttpError;
use Phpn\Http\Response;

/**
 * JSON API. Reading is public; writing needs "Authorization: Bearer $API_TOKEN".
 *
 *   GET    /api/health
 *   GET    /api/posts?page=1&per_page=10&tag=php&q=search
 *   GET    /api/posts/{slug}
 *   POST   /api/posts            {"title", "body", "tags": ["a", "b"], "published": true, "slug"?}
 *                                 or "status": "draft" | "scheduled" | "published", with "publish_at" (UTC) for scheduled
 *   PUT    /api/posts/{slug}     the fields to change (PATCH too)
 *   DELETE /api/posts/{slug}
 */
final class ApiController
{
    public const VERSION = '1.0.0';

    public function __construct(private Database $db, private Posts $posts, private Comments $comments, private Uploads $uploads, private ActivityLog $activity)
    {
    }

    public function health(Context $c): Response
    {
        try {
            $posts = (int)$this->db->value('SELECT COUNT(*) FROM posts');
        } catch (\Throwable) {
            return Response::json(['status' => 'error', 'database' => $this->db->driver], 503);
        }
        return Response::json(['status' => 'ok', 'version' => self::VERSION, 'database' => $this->db->driver,
            'search' => $this->db->fullText() ? 'fts5' : 'like', 'posts' => $posts, 'time' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public function index(Context $c): Response
    {
        $perPage = max(1, min(50, (int)$c->input('per_page', 10)));
        $q = trim((string)$c->input('q', ''));
        $tag = $c->input('tag');
        $page = $q !== '' ? $this->posts->search($q, $c->page(), $perPage)
            : $this->posts->paginate($c->page(), $perPage, is_string($tag) && $tag !== '' ? $tag : null);
        $base = $c->baseUrl();
        return Response::json([
            'data' => array_map(static fn (Post $p): array => $p->toArray($base), $page->items),
            'meta' => $page->meta(),
        ]);
    }

    public function show(Context $c): Response
    {
        $post = $this->posts->findBySlug($c->param('slug'), $this->authorized($c)) ?? throw new HttpError('Post not found', 404);
        $comments = array_map(static fn (array $cm): array => array_replace($cm, ['created_at' => Post::iso($cm['created_at'])]), $this->comments->forPost($post->id));
        return Response::json(['data' => $post->toArray($c->baseUrl(), true) + ['comments' => $comments]]);
    }

    public function store(Context $c): Response
    {
        $this->requireToken($c);
        $post = $this->posts->create($this->body($c), null);
        $this->log($c, 'post.created', $post);
        if ($post->status !== Posts::DRAFT) {
            $this->log($c, $post->published ? 'post.published' : 'post.scheduled', $post);
        }
        return Response::json(['data' => $post->toArray($c->baseUrl(), true)], 201)->header('Location', "/api/posts/{$post->slug}");
    }

    public function update(Context $c): Response
    {
        $this->requireToken($c);
        $post = $this->posts->findBySlug($c->param('slug'), true) ?? throw new HttpError('Post not found', 404);
        $old = $post;
        $post = $this->posts->update($post, $this->body($c));
        $this->log($c, match (true) {
            $post->published && !$old->published => 'post.published',
            !$post->published && $old->published => 'post.unpublished',
            $post->scheduled() && $old->publishAt !== $post->publishAt => $old->scheduled() ? 'post.rescheduled' : 'post.scheduled',
            default => 'post.updated',
        }, $post);
        return Response::json(['data' => $post->toArray($c->baseUrl(), true)]);
    }

    public function destroy(Context $c): Response
    {
        $this->requireToken($c);
        $post = $this->posts->findBySlug($c->param('slug'), true) ?? throw new HttpError('Post not found', 404);
        $this->uploads->deleteForPost($post->id); // its images (and cover) too
        $this->posts->delete($post);
        $this->log($c, 'post.deleted', $post);
        return new Response('', 204, []);
    }

    /** API writes in the activity log: the actor is the API token (no user), with the client's address */
    private function log(Context $c, string $action, Post $post): void
    {
        $this->activity->record($c, $action, 'post', $post->id, $post->title, ['status' => $post->status, 'api' => true], ['id' => null, 'email' => 'api']);
    }

    private function authorized(Context $c): bool
    {
        $token = $c->request->bearerToken();
        return $c->config->apiToken !== '' && $token !== null && hash_equals($c->config->apiToken, $token);
    }

    private function requireToken(Context $c): void
    {
        if (!$this->authorized($c)) {
            throw new HttpError($c->config->apiToken === '' ? 'API writes are disabled: set API_TOKEN' : 'Unauthorized', 401);
        }
    }

    /** the JSON object of the request; only the known fields */
    private function body(Context $c): array
    {
        $data = $c->request->json();
        if (!is_array($data)) {
            throw new HttpError('Expected a JSON object', 400);
        }
        return array_intersect_key($data, array_flip(['title', 'slug', 'body', 'tags', 'published', 'status', 'publish_at']));
    }
}
