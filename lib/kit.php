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

/**
 * Umumiy tekshiruvchi (server: $r->validate, UI: form()). Qoidalar: "required|max:200|email".
 * required, string, int, float, bool, email, url, date (Y-m-d), min:N, max:N, in:a,b, regex:/.../, same:maydon
 * @return array{0: array, 1: array<string, string>} [tozalangan qiymatlar, xatolar]
 */
function validate_rules(array $in, array $rules): array
{
    $out = [];
    $errors = [];
    foreach ($rules as $field => $spec) {
        $v = $in[$field] ?? null;
        if (is_string($v)) {
            $v = trim($v);
        }
        $list = explode('|', (string)$spec);
        if ($v === null || $v === '' || $v === false && in_array('accepted', $list, true)) {
            if (in_array('required', $list, true) || in_array('accepted', $list, true)) {
                $errors[$field] = in_array('accepted', $list, true) ? "$field tasdiqlanishi kerak" : "$field majburiy";
            }
            continue;
        }
        foreach ($list as $rule) {
            [$name, $arg] = str_contains($rule, ':') ? explode(':', $rule, 2) : [$rule, ''];
            $num = in_array('int', $list, true) || in_array('float', $list, true);
            $len = $num && is_numeric($v) ? (float)$v : (is_string($v) ? mb_strlen($v) : (is_array($v) ? count($v) : (float)$v));
            $err = match ($name) {
                'int' => is_numeric($v) && (int)$v == $v ? null : "$field butun son bo'lishi kerak",
                'float' => is_numeric($v) ? null : "$field son bo'lishi kerak",
                'bool' => in_array($v, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? null : "$field true/false bo'lishi kerak",
                'email' => preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', (string)$v) ? null : "$field — email noto'g'ri",
                'url' => preg_match('#^https?://[^\s/]+#', (string)$v) ? null : "$field — manzil noto'g'ri",
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? null : "$field — sana YYYY-MM-DD bo'lishi kerak",
                'min' => $len >= (float)$arg ? null : ($num ? "$field kamida $arg" : "$field kamida $arg belgi"),
                'max' => $len <= (float)$arg ? null : ($num ? "$field ko'pi bilan $arg" : "$field ko'pi bilan $arg belgi"),
                'in' => in_array((string)$v, explode(',', $arg), true) ? null : "$field qiymati noto'g'ri",
                'regex' => preg_match($arg, (string)$v) ? null : "$field formati noto'g'ri",
                'same' => $v === ($in[$arg] ?? null) ? null : "$field $arg bilan bir xil emas",
                'string' => is_string($v) ? null : "$field matn bo'lishi kerak",
                default => null,
            };
            if ($err !== null) {
                $errors[$field] = $err;
                break;
            }
        }
        if (!isset($errors[$field])) {
            $out[$field] = match (true) {
                in_array('int', $list, true) => (int)$v,
                in_array('float', $list, true) => (float)$v,
                in_array('bool', $list, true) => in_array($v, [true, 1, '1', 'true'], true),
                default => $v,
            };
        }
    }
    return [$out, $errors];
}

/** fon vazifalari (WebSocket va h.k.): UI ilovada har kadrda, boshqa joyda PhpnLoop::run() bilan */
final class PhpnLoop
{
    /** @var list<\Closure(): bool> true qaytarsa — UI qayta chiziladi */
    public static array $tasks = [];

    public static function run(): bool
    {
        $changed = false;
        foreach (self::$tasks as $t) {
            if ($t()) {
                $changed = true;
            }
        }
        return $changed;
    }
}
