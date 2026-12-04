# Hot reload

```bash
bin/phpn dev            # main.php
```

Loyiha fayli (`.php`, `.tpl`, `lang/*.json`) o'zgarsa — qayta yig'iladi va holat saqlanib qayta ishga tushadi.

| Saqlanadi | |
|---|---|
| Sahifalar steki | ochiq marshrutlar |
| Tungi rejim, til | `$app->dark`, `$app->locale` |
| Store'lar | ochiq (`public`) xossalar |
| Komponentlar | `{state}` qiymatlari |
| Formalar | kiritilgan qiymatlar |

Kompilyatsiya xatosi terminalda chiqadi; fayl tuzatilgach dastur oxirgi saqlangan holat bilan qayta ochiladi.

Holat `PHPN_DEV_STATE` fayli orqali uzatiladi. Jarayon qayta ishga tushadi (oyna qayta ochiladi) — kod
xotirada almashtirilmaydi.
