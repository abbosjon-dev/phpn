<?php
// phpn kit: .tpl/.phpn loyihalari uchun umumiy yordamchi funksiyalar (global nomlar fazosi).

/** shartga mos elementlar (kalitlar qayta raqamlanadi): filter($vazifalar, fn ($v) => !$v['tayyor']) */
function filter(array $items, ?callable $fn = null): array
{
    $out = [];
    foreach ($items as $v) {
        if ($fn === null ? (bool)$v : $fn($v)) {
            $out[] = $v;
        }
    }
    return $out;
}

/** shartga mos birinchi element yoki null */
function first(array $items, ?callable $fn = null): mixed
{
    foreach ($items as $v) {
        if ($fn === null || $fn($v)) {
            return $v;
        }
    }
    return null;
}

/** shartga mos elementlarni olib tashlash */
function remove_where(array $items, callable $fn): array
{
    return filter($items, fn ($v) => !$fn($v));
}

/** massiv elementlaridagi maydon yoki xossa bo'yicha guruhlash */
function group_by(array $items, string $key): array
{
    $out = [];
    foreach ($items as $v) {
        $out[is_array($v) ? $v[$key] : $v->$key][] = $v;
    }
    return $out;
}
