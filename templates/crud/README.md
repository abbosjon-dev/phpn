# __APP_TITLE__

An admin app over a JSON API. Every resource is generated:

```bash
phpn make:crud Customer name:string email:email phone:string? vip:boolean since:date?
```

writes the migration, the model (`RULES`, `FILLABLE`, `SEARCH`, `SORTABLE`), a factory, the API controller and its
routes in `routes/api.php` (`Route::apiResource()`), the app store and two pages (a list with search, sort and pages; a form with validation and
delete), a menu entry, and `tests/CustomerTest.php`. Types: `string`, `email`, `text`, `integer`, `decimal`,
`boolean`, `date`; `name:type?` is nullable (optional).

```bash
phpn migrate --seed        # admin.db with demo products
phpn run server.php        # http://localhost:8080/api/products
phpn run                   # the admin app (desktop); phpn build --target web -o dist/index.html, phpn apk
phpn test
```

| Endpoint | What |
|---|---|
| `GET /api/products?q=&sort=&dir=asc\|desc&page=&per=` | a page: `{"data": [...], "page", "perPage", "total", "lastPage"}` |
| `POST /api/products`, `PUT|PATCH /api/products/{id}` | validated against `Product::RULES` (422 with an error per field) |
| `GET`, `DELETE /api/products/{id}` | one row (404 when missing), delete (204) |

The app talks to `http://127.0.0.1:8080` (or `API_SERVER`). Add authentication before you put it online.
