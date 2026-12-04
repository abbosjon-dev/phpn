# Ma'lumotlar bazasi

## db()

SQLite ustidagi qisqa API (ilovada ham, serverda ham). Sxema `table()` bilan e'lon qilinadi va avtomatik yaratiladi;
yangi ustunlar keyinroq qo'shilsa — `ALTER TABLE` avtomatik.

```php
db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false', yaratilgan: 'now', ustuvorlik: "text = 'orta'");

$v = db()->vazifa->create(matn: 'Non olish');
db()->vazifa->update($v['id'], tayyor: true);
db()->vazifa->where('tayyor', false)->latest()->page(2)->all();
db()->vazifa->delete($id);
```

| Ustun turi | SQLite |
|---|---|
| `pk` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `int`, `bool` | `INTEGER` (`bool` PHP'da `true/false` bo'lib qaytadi) |
| `float` | `REAL` |
| `json` | `TEXT` (massiv avtomatik kodlanadi) |
| `?text` | `NULL` bo'lishi mumkin |
| `text` | `TEXT` |
| `now` | yaratilgan vaqt (timestamp) |
| `tur = qiymat` | standart qiymat |

| Query metodi | Ma'nosi |
|---|---|
| `where('ustun', qiymat)`, `where('narx', '>', 10)`, `where([...])` | shart |
| `search('ustun', 'matn')` | `LIKE` (bo'sh matn — shartsiz) |
| `orderBy('ustun', 'desc')`, `latest()`, `oldest()` | tartib |
| `limit(n, offset)`, `page(n, per: 20)` | sahifalash |
| `all()`, `first()`, `find($id)`, `findOrFail($id)` | o'qish (`findOrFail` → 404) |
| `count()`, `exists()`, `pluck('ustun')` | agregat |
| `create(...)`, `update($id, ...)`, `delete($id)` | yozish |

Xom SQL: `db()->sql('SELECT … WHERE id = ?', [$id])`. Tranzaksiya: `db()->transaction(fn () => …)`.
Fayl: serverda `new Server(db: 'x.db')`, aks holda `PHPN_DB` yoki joriy papkadagi `app.db`.

## PDO

To'liq `PDO` / `PDOStatement`: prepare, bind (`bindParam` ham), fetch rejimlari, tranzaksiyalar, `ERRMODE`, SQLSTATE.

| DSN | Kutubxona | Platforma |
|---|---|---|
| `sqlite:fayl.db` | libsqlite3 | barchasi |
| `pgsql:host=…;dbname=…` | libpq (haqiqiy prepared, `$1`) | native |
| `mysql:host=…;dbname=…` | libmariadb (utf8mb4) | native |

Drayver DSN prefiksidan aniqlanadi, faqat kerakli kutubxona ulanadi. Natijalar haqiqiy PHP bilan solishtirilgan
(PostgreSQL 16 va MariaDB serverlarida).
