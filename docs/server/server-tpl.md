# server.tpl

```smarty
{server port=8080 db="vazifalar.db" workers=4}
    {middleware Cors Log}

    {group "/api" middleware=Auth}
        {get    "/vazifalar"      do=VazifaApi::royxat}
        {post   "/vazifalar"      do=VazifaApi::qosh}
        {get    "/vazifalar/{id}" do=VazifaApi::bitta}
        {patch  "/vazifalar/{id}" do=VazifaApi::almashtir}
        {delete "/vazifalar/{id}" do=VazifaApi::ochir}
    {/group}

    {ws "/jonli" message=Chat::xabar open=Chat::ulandi close=Chat::uzildi}
    {every 60 do=Tozalash::eski}

    {get "/" page=web/Bosh with=VazifaApi::sahifa}
{/server}
```

```bash
phpn run server.tpl          # PORT muhit o'zgaruvchisi port'ni almashtiradi
```

## `{server}` atributlari

| Atribut | Standart | Ma'nosi |
|---|---|---|
| `port` | 8080 | `PORT` muhit o'zgaruvchisi ustun |
| `host` | `0.0.0.0` | |
| `db` | — | `db()` uchun SQLite fayli yoki DSN |
| `workers` | 1 | jarayonlar soni (`SO_REUSEPORT`, yiqilgani qayta ishga tushadi) |
| `log` | true | so'rovlar logi |

## Teglar

| Teg | Ma'nosi |
|---|---|
| `{get\|post\|put\|patch\|delete "/yol/{id}" do=…}` | marshrut |
| `{group "/prefiks" middleware=A,B}…{/group}` | guruh |
| `{middleware Cors Log}` | global oraliq qatlam |
| `{ws "/yol" message=… open=… close=…}` | WebSocket; handler'siz ham bo'ladi (faqat `broadcast` uchun) |
| `{every 60 do=…}` | taymer (soniya) |
| `{get "/" page=web/Bosh with=…}` | HTML sahifa; `with` qaytargan massiv shablon o'zgaruvchilari bo'ladi |

`do=` qiymati: `Klass::metod`, `funksiya` yoki `{ifoda}`.

## Handler

Parametrlar **nomi bo'yicha** keladi: `{id}` — yo'ldan, qolgani query yoki JSON tanadan, `Request $r` — so'rovning o'zi.

```php
class VazifaApi {
    fn royxat(int $sahifa = 1, string $q = ''): array => db()->vazifa->search('matn', $q)->page($sahifa)->all()
    fn qosh(Request $r): array => db()->vazifa->create($r->validate(matn: 'required|max:200'))
    fn bitta(int $id): ?array => db()->vazifa->find($id)
    fn ochir(int $id): bool => db()->vazifa->delete($id) > 0 || abort(404)
}
```

| Qaytgan qiymat | Javob |
|---|---|
| massiv / obyekt | 200 JSON (`POST` → 201) |
| `null` | 404 |
| `true` | 204 |
| satr | 200 matn |
| `Response` | o'zi |
| `validate` xatosi | 422 `{"xato": …, "maydonlar": {…}}` |
| `abort(403, 'matn')` | 403 |

## Middleware

```php
class Auth {
    static fn handle(Request $r, callable $next): mixed {
        if (bearer($r) !== getenv('API_TOKEN')) abort(401)
        return $next($r)
    }
}
```

Tayyorlari: `Cors`, `Log`. `bearer($r)` — `Authorization: Bearer` qiymati.

## HTML shablonlar

```smarty
{* web/Layout.tpl *}
<html><body><main>{block content}{/block}</main></body></html>

{* web/Bosh.tpl *}
{extends "web/Layout"}
{block content}
  {foreach $vazifalar as $v}
    <li>{$v@iteration}. {$v.matn|truncate:60} — {$v.yaratilgan|ago}</li>
  {foreachelse}
    <li>Bo'sh</li>
  {/foreach}
{/block}
```

Chiqish avtomatik escape qilinadi; xom HTML: `{$html nofilter}`. `{include "web/x" a=1}`, `{literal}…{/literal}`.

![Server](../screenshots/vazifalar-server.png)

## Tarmoqsiz test

```php
Site::$testing = true
require 'server.tpl'
$r = Site::request('POST', '/api/vazifalar', ['matn' => 'a'])
```
