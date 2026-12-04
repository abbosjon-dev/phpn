# Vidjetlar

![Vidjetlar](../screenshots/vidjetlar.png)

Bayroqlar qiymatsiz yoziladi: `{button primary full}`. Barcha vidjetlarda: `key`, `grow`, `width`, `height`.

## Tuzilish

| Vidjet | Atributlar |
|---|---|
| `scaffold` | sahifa ramkasi: `appbar`, `body`, `fab`, `bottom_nav` joylari |
| `appbar` | `title`, `back`; ichida `icon_button`lar |
| `body` | `pad`, `gap`; aylantiriladi |
| `row`, `column` | `gap`, `pad`, `align`, `justify`, `bg`, `border`, `radius` |
| `center`, `spacer` (`size`), `divider` (`space`) | joylashtirish |
| `card` | `tap`, `hold`, `swipe`, `row`, `pad`, `radius`, `bg` |
| `scroll` | `gap`, `pad`, `height`, `refresh` |
| `grid` | `min` (ustun eni) yoki `cols`, `gap`, `pad` |

## Matn va tasvir

| Vidjet | Atributlar |
|---|---|
| `text` | `size`, `bold`, `muted`, `upper`, `strike`, `wrap`, `align`, `color`, `tap` |
| `title` | `size` |
| `icon` | `name`, `size`, `color`, `muted` |
| `image` | `src`, `width`, `height`, `radius`, `fit` (`cover|contain|fill`) |
| `image_card` | `"Sarlavha"`, `src`, `subtitle`, `ratio`, `badge`, `radius`, `tap` |
| `empty_state` | `icon`, `title`, `text` |
| `progress` (`value` 0..1), `spinner` (`size`) | holat |

## Boshqaruv

| Vidjet | Atributlar |
|---|---|
| `button` | `icon`, `primary`, `danger`, `ghost`, `small`, `full`, `disabled`, `click` |
| `icon_button` | `icon`, `primary`, `ghost`, `size`, `click` |
| `fab` | `icon`, `click` |
| `input` | `bind`, `label`, `hint`, `password`, `full`, `enter`, `change`, `blur`, `disabled`, `form`/`name` |
| `checkbox`, `toggle` | `bind`, `label`, `change`, `disabled` |
| `segmented` | `bind`, `options` (`['k' => 'Matn']`), `change` |
| `dropdown` | `bind`, `options`, `label`, `hint`, `form`/`name` |
| `date_picker` | `bind`, `label`, `form`/`name` (qiymat `Y-m-d`) |

## Ro'yxat

```smarty
{list $vs->korinadigan() as $v gap=10 animate refresh=yangila}
    {VazifaKarta v=$v}
{empty}
    {empty_state icon=check title="Hammasi bajarildi!"}
{/list}
```

Virtual: faqat ko'rinadigan qatorlar quriladi (10 000 qator muammosiz). `animate` — yangi qatorlar surilib kiradi,
`refresh` — tortib yangilash ([Imo-ishoralar](imo-ishoralar.md)), `row_height` — qat'iy balandlik.

## Overlay va bo'limlar

| Vidjet | Atributlar |
|---|---|
| `dialog` | `"Sarlavha"`/`title`, `bind` (ochiq/yopiq), `width`, `persistent`, `close` |
| `sheet` | pastdan chiquvchi panel: `title`, `bind` |
| `tabs` + `tab` | `bind`; `tab "Nomi" icon=… badge=3` |
| `bottom_nav` + `nav_item` | `bind`; `nav_item "Nomi" icon=home value=bosh` yoki `to="/yol"` |

Overlay'lar tashqariga bosish, Escape yoki Android "orqaga" bilan yopiladi (`persistent` bo'lmasa).

## Ikonkalar

Vektor chiziqlardan chiziladi: `plus close check back chevron-left chevron-right chevron-up chevron-down menu search
trash settings edit moon sun user list info home calendar grid star heart more`.

## Mavzu

```php
// main.php
$app = new App(title: 'Vazifalar', theme: Theme(primary: '#7C3AED', radius: 14));
```

Tungi rejim: `{toggle bind=$app->dark}`. Ranglar chizish paytida joriy palitradan olinadi.
