<?php
// phpn kit: shared helper functions for projects (global namespace).

/** items matching a condition (keys are renumbered): filter($tasks, fn ($t) => !$t['done']) */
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

/** first item matching a condition, or null */
function first(array $items, ?callable $fn = null): mixed
{
    foreach ($items as $v) {
        if ($fn === null || $fn($v)) {
            return $v;
        }
    }
    return null;
}

/** remove items matching a condition */
function remove_where(array $items, callable $fn): array
{
    return filter($items, fn ($v) => !$fn($v));
}

/** group items by an array key or object property */
function group_by(array $items, string $key): array
{
    $out = [];
    foreach ($items as $v) {
        $out[is_array($v) ? $v[$key] : $v->$key][] = $v;
    }
    return $out;
}

/**
 * Shared validator (server: $r->validate, UI: form()). Rules: "required|max:200|email".
 * required, nullable, string, int, float, bool, email, url, date (Y-m-d), min:N, max:N, in:a,b, regex:/.../, same:field
 * An empty value (null, '') is skipped unless the field is required; "nullable" only documents that.
 * @return array{0: array, 1: array<string, string>, 2: array<string, string>} [cleaned values, errors, field -> failed rule name]
 */
function validate_rules(array $in, array $rules): array
{
    $out = [];
    $errors = [];
    $failed = [];
    foreach ($rules as $field => $spec) {
        $v = $in[$field] ?? null;
        if (is_string($v)) {
            $v = trim($v);
        }
        $list = explode('|', (string)$spec);
        if ($v === null || $v === '' || $v === false && in_array('accepted', $list, true)) {
            if (in_array('required', $list, true) || in_array('accepted', $list, true)) {
                $errors[$field] = in_array('accepted', $list, true) ? "$field must be accepted" : "$field is required";
                $failed[$field] = in_array('accepted', $list, true) ? 'accepted' : 'required';
            }
            continue;
        }
        foreach ($list as $rule) {
            [$name, $arg] = str_contains($rule, ':') ? explode(':', $rule, 2) : [$rule, ''];
            $num = in_array('int', $list, true) || in_array('float', $list, true);
            $len = $num && is_numeric($v) ? (float)$v : (is_string($v) ? mb_strlen($v) : (is_array($v) ? count($v) : (float)$v));
            $err = match ($name) {
                'int' => is_numeric($v) && (int)$v == $v ? null : "$field must be an integer",
                'float' => is_numeric($v) ? null : "$field must be a number",
                'bool' => in_array($v, [true, false, 0, 1, '0', '1', 'true', 'false'], true) ? null : "$field must be true or false",
                'email' => preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', (string)$v) ? null : "$field must be a valid email address",
                'url' => preg_match('#^https?://[^\s/]+#', (string)$v) ? null : "$field must be a valid URL",
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? null : "$field must be a valid date (YYYY-MM-DD)",
                'min' => $len >= (float)$arg ? null : ($num ? "$field must be at least $arg" : "$field must be at least $arg characters"),
                'max' => $len <= (float)$arg ? null : ($num ? "$field must be at most $arg" : "$field must be at most $arg characters"),
                'in' => in_array((string)$v, explode(',', $arg), true) ? null : "$field must be one of: " . str_replace(',', ', ', $arg),
                'regex' => preg_match($arg, (string)$v) ? null : "$field format is invalid",
                'same' => $v === ($in[$arg] ?? null) ? null : "$field must match $arg",
                'string' => is_string($v) ? null : "$field must be a string",
                default => null,
            };
            if ($err !== null) {
                $errors[$field] = $err;
                $failed[$field] = $name;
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
    return [$out, $errors, $failed];
}
