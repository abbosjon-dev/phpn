<?php
// PHP 8.6: json_last_error_msg() and JsonException name where the error is ("near location line:column")

$inputs = [
    '', ' ', '{', '[1,', '[1,]', '{"a" 1}', '{"a":}', "{\n  \"a\": 1,\n  \"b\": tru\n}", "[\r\n1\r\n,\r2 3]", '01', '1.', '-',
    '"abc', "\"a\x01b\"", "[\"\xff\"]", '["\\ud800"]', '["\\x"]', '{"\\u0000a": 1}', "[1]\x00", 'nul', '[[[1]]]',
    '{"é": [1 2]}', "\"\u{1F600}\" x", '{"a":1}}', '  [', "\t\n\n   ]",
];
foreach ($inputs as $s) {
    $r = json_decode($s, false, 3);
    $msg = json_last_error_msg();
    echo bin2hex($s), ' -> ', json_last_error(), ' ', $msg, "\n";
    try {
        json_decode($s, true, 3, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        if ($e->getMessage() !== $msg) {
            echo '  exception: ', $e->getMessage(), "\n";
        }
    }
    var_dump(json_validate($s, 3));
    echo '  validate: ', json_last_error_msg(), "\n";
}
// encoding errors have no location; a success clears it
json_encode(NAN);
echo json_last_error_msg(), "\n";
json_decode('[');
json_decode('[1]');
echo json_last_error_msg(), "\n";
json_decode('{');
echo json_last_error_msg(), "\n";
json_encode("\xff");
echo json_last_error_msg(), "\n";
try {
    json_decode('[1] [', flags: JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    echo get_class($e), ' ', $e->getCode(), ': ', $e->getMessage(), "\n";
}
