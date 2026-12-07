<?php

use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;

$loader = new ArrayLoader();
$loader->addMessages('en', 'validation', [
    'required' => 'The :attribute field is required.',
    'min' => ['string' => 'The :attribute must be at least :min characters.', 'numeric' => 'The :attribute must be at least :min.'],
    'max' => ['string' => 'The :attribute may not be greater than :max characters.', 'numeric' => 'The :attribute may not be greater than :max.'],
    'integer' => 'The :attribute must be an integer.',
    'in' => 'The selected :attribute is invalid.',
    'array' => 'The :attribute must be an array.',
    'confirmed' => 'The :attribute confirmation does not match.',
    'regex' => 'The :attribute format is invalid.',
    'between' => ['numeric' => 'The :attribute must be between :min and :max.'],
    'date' => 'The :attribute is not a valid date.',
    'boolean' => 'The :attribute field must be true or false.',
    'alpha_num' => 'The :attribute must only contain letters and numbers.',
    'custom' => ['age' => ['min' => 'Too young.']],
]);
$factory = new Factory(new Translator($loader, 'en'), new \Illuminate\Container\Container());

$rules = [
    'name' => 'required|string|min:3|max:10',
    'age' => ['required', 'integer', 'min:18'],
    'role' => 'in:admin,user',
    'tags' => 'array',
    'tags.*' => 'alpha_num',
    'password' => 'required|confirmed',
    'zip' => ['regex:/^\d{5}$/'],
    'score' => 'nullable|numeric|between:1,10',
    'born' => 'date',
    'agree' => 'boolean',
];
$good = ['name' => 'Ann', 'age' => 30, 'role' => 'admin', 'tags' => ['a1', 'b2'], 'password' => 'x', 'password_confirmation' => 'x',
    'zip' => '12345', 'score' => null, 'born' => '2000-01-02', 'agree' => true];
$v = $factory->make($good, $rules);
echo $v->passes() ? "good passes\n" : "good fails\n";
echo json_encode($v->validated()), "\n";

$bad = ['name' => 'A', 'age' => 12, 'role' => 'root', 'tags' => ['ok', 'b-d'], 'password' => 'x', 'password_confirmation' => 'y',
    'zip' => 'abc', 'score' => 11, 'born' => 'not a date', 'agree' => 'maybe'];
$v = $factory->make($bad, $rules);
echo $v->fails() ? "bad fails\n" : "bad passes\n";
foreach ($v->errors()->toArray() as $field => $msgs) {
    echo "$field: ", implode(' / ', $msgs), "\n";
}
$v = $factory->make(['email' => 'a@b.co', 'kind' => 'x', 'n' => '7'], [
    'email' => 'required|email',
    'kind' => [\Illuminate\Validation\Rule::in(['a', 'b'])],
    'n' => 'sometimes|integer|max:5',
    'missing' => 'sometimes|required',
], ['kind.in' => 'Kind must be a or b.']);
echo json_encode($v->errors()->messages()), "\n";
try {
    $factory->make([], ['x' => 'required'])->validate();
} catch (\Illuminate\Validation\ValidationException $e) {
    echo get_class($e), ': ', json_encode($e->errors()), "\n";
}
