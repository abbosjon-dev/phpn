# __APP_TITLE__

A blog: server-rendered HTML pages, Markdown posts with tags and comments, an admin area, pagination, an RSS
feed — and a native reader app that reads the same posts through the server's JSON API.

```bash
phpn migrate --seed        # create blog.db with demo posts
phpn run server.php        # http://localhost:8080   (admin: /admin — user admin, password secret)
phpn run                   # the reader app (desktop); phpn apk / phpn build --target web for the others
phpn test
```

| URL | What |
|---|---|
| `/`, `/?page=2` | published posts, newest first, 5 per page |
| `/posts/{slug}` | a post (Markdown → HTML) with its comments and a comment form |
| `/tags/{slug}` | posts with a tag |
| `/feed.xml` | RSS 2.0 |
| `/admin` | posts: create, edit, publish, delete (HTTP Basic auth: `ADMIN_USER` / `ADMIN_PASSWORD`) |
| `/api/posts`, `/api/posts/{slug}`, `/api/posts/{slug}/comments`, `/api/tags` | JSON for the app |

| Path | What |
|---|---|
| `server.php` | the server: database, global middleware |
| `routes/web.php`, `routes/api.php` | routes (`phpn route:list`); `api.php` is under `/api` |
| `config/app.php`, `.env.example` | settings: `config('app.name')`, `env('ADMIN_PASSWORD')` (copy `.env.example` to `.env`; `phpn new` put a new `APP_KEY` there) |
| `app/Controllers/` | `BlogController` (pages, comments), `AdminController`, `FeedController` (RSS), `ApiController` |
| `app/Models/` | `Post` (tags: many-to-many through `post_tag`, comments: has many), `Tag`, `Comment` |
| `app/Support/Markdown.php` | the Markdown renderer, used by the server (HTML) and the app (widgets) |
| `app/Http/Middleware/AdminAuth.php` | the admin password check (middleware) |
| `views/web/` | HTML templates; `views/pages/`, `views/components/` — the app |
| `app/Stores/BlogStore.php` | the app's state, loaded with `http()->async()` |
| `database/` | migration, factories, the demo seeder |

Set `ADMIN_PASSWORD` before you put the server online. The app reads `http://127.0.0.1:8080` (or `BLOG_SERVER`);
the gear icon on its home page changes the address.
