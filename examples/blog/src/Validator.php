<?php

declare(strict_types=1);

namespace Blog;

/**
 * Field validation: Validator::check($input, ['title' => 'required|max:200', 'email' => 'email']) returns a message
 * per failing field (translated, see lang/*.json "validation.*"); an empty array means the input is valid. Fields are
 * named by lang "field.<name>" unless $labels names them.
 *
 * Rules: required, min:N, max:N (characters), email, slug.
 */
final class Validator
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $rules
     * @param array<string, string> $labels field => label shown in the messages
     * @return array<string, string>
     */
    public static function check(array $input, array $rules, array $labels = []): array
    {
        $errors = [];
        foreach ($rules as $field => $spec) {
            $value = $input[$field] ?? null;
            $text = is_scalar($value) ? trim((string)$value) : '';
            $label = $labels[$field] ?? t("field.$field");
            foreach (explode('|', $spec) as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, '');
                $message = match ($name) {
                    'required' => $text === '' ? t('validation.required', field: $label) : null,
                    'min' => $text !== '' && mb_strlen($text) < (int)$arg ? t('validation.min', field: $label, n: (int)$arg) : null,
                    'max' => mb_strlen($text) > (int)$arg ? t('validation.max', field: $label, n: (int)$arg) : null,
                    'email' => $text !== '' && !preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $text) ? t('validation.email', field: $label) : null,
                    'slug' => $text !== '' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $text) ? t('validation.slug', field: $label) : null,
                    default => throw new \LogicException("unknown validation rule '$name'"),
                };
                if ($message !== null) {
                    $errors[$field] = $message;
                    break;
                }
            }
        }
        return $errors;
    }
}
