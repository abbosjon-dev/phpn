# Tutorial: an admin panel with `make:crud`

Generate a complete admin for your data: a JSON API with validation, search, sorting and pagination, and an app with a
list and a form for every resource — from one command per model.

| Resources | List (sorted by price) | Form with validation |
|---|---|---|
| ![Menu](../screenshots/tutorial-crud-home.png) | ![List](../screenshots/tutorial-crud-list.png) | ![Form](../screenshots/tutorial-crud-form.png) |

## 1. Create the project

```bash
phpn new shop --template crud
cd shop
phpn migrate --seed        # admin.db with 28 demo products
phpn run server.php        # http://localhost:8080/api/products
phpn run                   # the admin app
```

The template already ran `phpn make:crud Product name:string price:decimal stock:integer description:text? active:boolean`.

## 2. Add a resource

```bash
phpn make:crud Customer name:string email:email phone:string? vip:boolean since:date?
```

```
Created: database/migrations/2026_12_05_101500_create_customers_table.php
Created: app/Models/Customer.php
Created: database/factories/CustomerFactory.php
Created: app/Controllers/CustomerController.php
Created: app/Stores/CustomerStore.php
Created: views/pages/Customers.tpl
Created: views/pages/CustomerForm.tpl
Created: tests/CustomerTest.php
Updated: routes/api.php (routes)
Updated: main.php (store, pages)
Updated: views/pages/Home.tpl (menu)
```

Restart the server (the new migration runs when it opens the database) and the app: **Customers** is in the menu.

| Type | Column | PHP | Rule | Widget |
|---|---|---|---|---|
| `string` | `VARCHAR(255)` | `string` | `string\|max:255` | input |
| `email` | `VARCHAR(255)` | `string` | `email\|max:255` | input |
| `text` | `TEXT` | `string` | `string` | input (not in the list summary, not sortable) |
| `integer` (`int`) | `INTEGER` | `int` | `int` | input |
| `decimal` (`float`) | `DECIMAL(10, 2)` | `float` | `float` | input |
| `boolean` (`bool`) | `BOOLEAN`, default false | `bool` | `bool` | toggle |
| `date` | `DATE` | `string` (`Y-m-d`) | `date` | date picker |

A field is `required` unless it ends in `?` (or `:nullable`): then the column is nullable and the field optional.
Booleans are never required. The first `string`/`email` field names a row in lists and dialogs.

`make:crud` works in any project: the resource goes at the marker comment in `routes/api.php` (or at its end); a
project without `routes/api.php` gets an `/api` group before `$server->run()` in `server.php`. The pages go before
`$app->run()`, and `app/Stores/ResourceStore.php` is written if it is missing.

## 3. What was generated

### The model

```php
class Customer extends Model
{
    const RULES = [
        'name' => 'required|string|max:255',
        'email' => 'required|email|max:255',
        'phone' => 'nullable|string|max:255',
        'vip' => 'bool',
        'since' => 'nullable|date',
    ];
    const FILLABLE = ['name', 'email', 'phone', 'vip', 'since'];
    const SEARCH = ['name', 'email', 'phone'];
    const SORTABLE = ['id', 'name', 'email', 'phone', 'vip', 'since', 'created_at'];

    public string $name = '';
    public string $email = '';
    public ?string $phone = null;
    public bool $vip = false;
    public ?string $since = null;
    public ?int $created_at = null;
    public ?int $updated_at = null;
}
```

Change the rules freely — the API and the app's form both read them (the form copies them when generated; keep the
two in step if you edit one).

### The API

```php
// routes/api.php — under /api
Route::apiResource('products', ProductController::class);
Route::apiResource('customers', CustomerController::class);
// phpn make:crud: api routes
```

[`Route::apiResource()`](../server/routing.md#resources) adds `GET /api/customers` (`customers.index`),
`POST /api/customers`, `GET`, `PUT|PATCH` and `DELETE /api/customers/{customer}` — `phpn route:list` shows them.

`index()` searches every `SEARCH` column, sorts by a `SORTABLE` column (anything else falls back to `id`) and returns
a [`Paginator`](../server/database.md#pagination):

```bash
curl 'localhost:8080/api/customers?q=ada&sort=name&dir=asc&page=1&per=10'
# {"data": [{"id": 1, "name": "Ada Lovelace", ...}], "page": 1, "perPage": 10, "total": 1, "lastPage": 1}
curl -X POST -d '{"name": "", "email": "nope"}' localhost:8080/api/customers
# 422 {"error": "Validation failed", "errors": {"name": "name is required", "email": "email must be a valid email address"}}
```

`store()` and `update()` check the request against `Customer::RULES` and cast it (`"12.5"` → `12.5`) before
`create()` / `update()`; `{customer}` is [route model binding](../server/server.md#route-model-binding), so an
unknown id is a 404.

### The app

`CustomerStore` extends `ResourceStore` (`app/Stores/ResourceStore.php`), which does the HTTP work with
`http()->async()`: `load($page)`, `search($q)`, `sortBy($column)` (the same column again flips the direction),
`save($id, $data, $form)` and `remove($id)`. Rows stay arrays, exactly as the API returns them.

`views/pages/Customers.tpl` is the list: a search field, a sort sheet, one card per row with a delete button (and a
confirmation dialog), and previous / next buttons. `views/pages/CustomerForm.tpl` serves both `/customers/new` and
`/customers/{id}`:

```smarty
{props int $id = 0}
{use CustomerStore as $customers}
{state $f = form(name: 'required|string|max:255', email: 'required|email|max:255', phone: 'nullable|string|max:255', since: 'nullable|date')->fill($customers->row($id)), $confirm = false, $vip = (bool)($customers->row($id)['vip'] ?? false)}

{scaffold}
    {appbar title=($id > 0 ? 'Edit customer' : 'New customer') back}
    {body gap=12}
        {input form=$f name=name label="Name" full}
        {input form=$f name=email label="Email" full}
        {input form=$f name=phone label="Phone" full}
        {toggle label="Vip" bind=$vip}
        {date_picker form=$f name=since label="Since" clearable full}
        {button primary full icon=check click={$f->submit(save)}}Save{/button}
        ...
```

The [form](../ui/forms.md) validates as you type; whatever only the server can know comes back as a 422 and is shown
under the field (`$form->serverErrors($e->fields())` in `ResourceStore::save()`).

![Sort sheet](../screenshots/tutorial-crud-sort.png)

## 4. Tests

```bash
phpn test             # every resource's test, plus tests/AppTest.php
phpn test Customer    # just tests/CustomerTest.php
```

Each generated test creates rows with the factory and checks create (201), validation (422), pagination, sorting,
search, show, update and delete (204, then 404).

## 5. Build

```bash
phpn build server.php                                 # ./shop-server
phpn build --target web main.php -o dist/index.html   # the admin in a browser (CORS is on)
phpn apk main.php                                     # Android
```

The app talks to `http://127.0.0.1:8080`, or `API_SERVER`. Before putting the API online, protect it — e.g. with a
[middleware](../server/server.md#middleware) on the `/api` group that checks a token, as the `api` template does.
