# Android

```bash
bin/phpn apk main.php -o vazifalar.apk --name "Vazifalar"
bin/phpn aab main.php -o vazifalar.aab --name "Vazifalar" --package uz.misol.vazifalar --icon icon.png \
    --version-code 3 --version-name 1.2 --keystore release.jks --alias upload
bin/phpn build --target android-arm64 app.php -o app   # statik ARM64 binary
bin/phpn run --target android-arm64 app.php            # qemu-aarch64 orqali
```

## Talablar

| Nima | Qiymat |
|---|---|
| `ANDROID_NDK_HOME` | NDK r27 |
| `ANDROID_HOME` | `platforms;android-34`, `build-tools;34` |
| JDK | `apksigner` uchun |
| `bundletool` | faqat AAB |

Release imzo parollari: `PHPN_KS_PASS`, `PHPN_KEY_PASS` (buyruq qatorida emas). Imzosiz `apk` — debug kalit.

## Kutubxonalar (bir marta yig'iladi)

```bash
tools/build-sqlite-android.sh sqlite-amalgamation-3460100   # PDO SQLite, db()
tools/build-pcre2-android.sh pcre2-10.44                    # preg_*
PHPN_TARGET=android-arm64 tools/build-mbedtls.sh mbedtls-3.6.2   # https://
```

Natija `~/.cache/phpn/android-arm64/` ga yoziladi va avtomatik ulanadi.

## APK tuzilishi

| Dastur turi | APK |
|---|---|
| UI (`.tpl` yoki `Phpn\Ui`) | NativeActivity: `libphpnapp.so` + manifest, Java/dex yo'q |
| Konsol | Java Activity + JNI, chiqish ekranda |

UI backend: dasturiy renderer + ANativeWindow, touch, ekran klaviaturasi, dpi, "orqaga" tugmasi, stdout → logcat.
Shrift: Roboto. Tarmoq ishlatilsa `INTERNET` ruxsati avtomatik. Qo'shimcha: `--permission CAMERA`.

`tools/apk-info.sh app.apk` — APK tarkibi va imzosi.

## Mavjud emas

`curl_*`, PostgreSQL, MySQL. HTTPS `http()` orqali (mbedTLS) ishlaydi.

!!! note "Sinov holati"
    Butun test to'plami ARM64'da qemu ostida o'tadi; APK'lar `aapt2` bilan tekshirilgan. Haqiqiy qurilmada
    sinalmagan. Qemu'dagi statik binary DNS'ni hal qila olmaydi — sinovda IP manzil ishlating.
