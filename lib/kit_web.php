<?php
// phpn kit (server): db(), abort()

/** standart ma'lumotlar bazasi: {server db="..."} yoki PHPN_DB, bo'lmasa app.db (SQLite) */
function db(): \Phpn\Web\Db
{
    return \Phpn\Web\Db::$default ?? \Phpn\Web\Db::connect(getenv('PHPN_DB') ?: 'app.db');
}

/** so'rovni xato bilan to'xtatish: abort(404), abort(403, 'Ruxsat yo\'q') */
function abort(int $code, string $message = ''): void
{
    $default = match ($code) {
        400 => "Noto'g'ri so'rov", 401 => 'Avtorizatsiya kerak', 403 => "Ruxsat yo'q", 404 => 'Topilmadi',
        409 => 'Ziddiyat', 422 => "Ma'lumotlar noto'g'ri", 429 => "Juda ko'p so'rov", default => 'Xato',
    };
    throw new \Phpn\Http\HttpError($message !== '' ? $message : $default, $code);
}
