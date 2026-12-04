# Forms

```smarty
{use TaskStore as $store}
{state $f = form(title: 'required|min:2|max:200', priority: 'in:low,normal,high', due: 'date')}

{input form=$f name=title label="Task"}
{dropdown form=$f name=priority options=['low' => 'Low', 'normal' => 'Normal', 'high' => 'High']}
{date_picker form=$f name=due label="Due date"}
{button primary full click={$f->submit(save)}}Add{/button}

{script}
function save(array $d): void
{
    $store->add($d);
}
{/script}
```

`form=$f name=...` gives the widget its value, binding and error text. An error is shown when the field loses focus (blur) or
on submit.

## Form API

| Method | Purpose |
|---|---|
| `form(field: 'rules', ...)` | create |
| `->fill([...])` | initial values |
| `->submit(fn, reset: true)` | validate; if valid, call `fn(data)` and reset (no reset if `fn` returns `false`) |
| `->valid()` | validate everything and show errors |
| `->data()` | values cast to their types |
| `->error('name')` | error for a field |
| `->serverErrors($e->fields())` | show server-side 422 errors |
| `->reset()`, `->dirty()` | reset, whether anything changed |
| `$f->name` | field value |

## Rules

The same rules as `$r->validate()`, form requests and `Model::RULES` on the server (`validate_rules()`): one rule set
works on both sides.

| Rule | Check |
|---|---|
| `required`, `accepted` | not empty / accepted |
| `nullable` | documents that an empty value is allowed (empty values are only checked by `required`) |
| `int`, `float`, `bool`, `string` | type (the result is cast to it) |
| `min:N`, `max:N` | length or numeric value |
| `email`, `url`, `date` (`Y-m-d`) | format |
| `in:a,b,c` | one of the list |
| `regex:/…/` | pattern |
| `same:other` | equal to another field |

## Server errors

A 422 response has the shape `{"error": "...", "errors": {"title": "title is required"}}`; `$e->fields()` returns the `errors` map.

```php
try {
    http($url)->post('/api/tasks', $d);
} catch (FetchError $e) {
    if ($e->status === 422) {
        $f->serverErrors($e->fields());
    }
}
```
