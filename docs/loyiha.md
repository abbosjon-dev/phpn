# Loyiha tuzilishi

To'liq misol: [`examples/vazifalar`](https://github.com/abbosjon-dev/phpn/tree/main/examples/vazifalar).

```
vazifalar/
├── main.tpl            ilova kirishi: {app}{provide}{route}
├── server.tpl          server kirishi: {server}{group}{get}...
├── theme.phpn          mavzu: Theme(primary: '#7C3AED', radius: 14)
├── lang/*.json         tarjimalar (uz.json, en.json, ...)
├── models/*.phpn       ma'lumot klasslari
├── stores/*.phpn       holat omborlari: class X extends Store { state ... }
├── pages/*.tpl         sahifalar (marshrutlar)
├── components/*.tpl    komponentlar (<PascalCase> teg bo'lib chaqiriladi)
├── api/*.phpn          server handler'lari
└── web/*.tpl           HTML shablonlar
```

| Fayl turi | Nima | Qayerda batafsil |
|---|---|---|
| `.tpl` (UI) | Vidjetlar daraxti, `{script}` ichida mantiq | [Shablonlar](ui/tpl.md) |
| `.tpl` (server) | Marshrutlar, middleware, WebSocket | [server.tpl](server/server-tpl.md) |
| `.tpl` (web) | HTML: `{extends}`, `{block}`, avto-escape | [server.tpl](server/server-tpl.md#html-shablonlar) |
| `.phpn` | Klasslar, store'lar, API | [.phpn dialekti](til/phpn.md) |
| `lang/*.json` | Tarjimalar | [i18n](ui/i18n.md) |

Klass va komponentlar nom bo'yicha avtomatik topiladi: `{VazifaKarta}` → `components/VazifaKarta.tpl`,
`VazifaStore` → `stores/VazifaStore.phpn`. `include` kerak emas.

```bash
phpn run main.tpl       # ilova
phpn run server.tpl     # server
phpn apk main.tpl       # Android
```

![Kod va natija](screenshots/vazifalar-code.png)
