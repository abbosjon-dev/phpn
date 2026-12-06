# __APP_TITLE__

A JSON API: projects and their tasks, with API resources (the JSON shape), form requests (validation), token
authentication for writes, pagination and tests.

```bash
phpn migrate --seed        # api.db with demo data
phpn run server.php        # http://localhost:8080/api
phpn build server.php      # a native binary: ./__APP_NAME__-server
phpn test
```

```bash
curl localhost:8080/api/projects
curl -H 'Authorization: Bearer dev-token' -d '{"name": "Launch"}' localhost:8080/api/projects
curl -X PATCH -H 'Authorization: Bearer dev-token' -d '{"done": true}' localhost:8080/api/tasks/1
```

| Endpoint | Auth | What |
|---|---|---|
| `GET /api` | | the endpoint list |
| `GET /api/projects?q=&archived=&page=&per=` | | `{"data", "meta", "links"}` |
| `GET /api/projects/{id}` | | a project with its tasks |
| `POST /api/projects`, `PATCH /api/projects/{id}`, `DELETE /api/projects/{id}` | token | 201 + `Location`, 200, 204 |
| `GET /api/projects/{id}/tasks?done=`, `GET /api/tasks/{id}` | | tasks |
| `POST /api/projects/{id}/tasks`, `PATCH /api/tasks/{id}`, `DELETE /api/tasks/{id}` | token | |

| Path | What |
|---|---|
| `app/Http/Resources/` | `ProjectResource`, `TaskResource`: model → JSON |
| `app/Http/Requests/` | `ProjectRequest`, `TaskRequest`: rules (POST requires the name / title, PATCH takes any subset) |
| `routes/api.php` | the endpoints (`phpn route:list`), all under `/api` |
| `config/app.php`, `.env.example` | settings (copy `.env.example` to `.env`) |
| `app/Http/Middleware/RequireToken.php` | `Authorization: Bearer <API_TOKEN>` (default `dev-token` — set your own) |
| `app/Controllers/` | `ProjectController`, `TaskController` |
| `tests/ApiTest.php` | the API, in-process |
