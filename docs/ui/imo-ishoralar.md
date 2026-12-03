# Imo-ishoralar

![Jonli yangilanish va imo-ishoralar](../screenshots/jonli.png)

```smarty
{list $items as $it gap=10 refresh=yangila}
    {card tap={ochish($it.id)}
          hold={menyu($it.id)}
          swipe={ochir($it.id)} swipe_label="O'chirish" swipe_icon=trash}
        {text}{$it.nom}{/text}
    {/card}
{/list}
```

| Imo-ishora | Atribut | Qayerda | Xatti-harakat |
|---|---|---|---|
| Bosish | `tap` | `card`, `image_card`, `text` | — |
| Uzoq bosish | `hold` | `card`, `image_card` | 0.5 s; keyin `tap` ishlamaydi; aylantirish boshlansa bekor |
| Chapga surish | `swipe` | `card`, `image_card` | orqada qizil fon; eni 35% dan oshsa ishlaydi, aks holda qaytadi |
| Tortib yangilash | `refresh` | `list`, `scroll` | 64 px dan oshsa: indikator aylanadi, funksiya bajariladi |

Surish foni: `swipe_label`, `swipe_icon` (standart `trash`), `swipe_color`.

Desktop'da sichqoncha bilan ham ishlaydi (bosib-sudrash).
