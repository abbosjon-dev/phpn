<?php
// 62_update: the update feed server (real PHP, php -S). Release key: a fixed test seed (not a real key).
$kp = sodium_crypto_sign_seed_keypair(str_repeat("\x07", 32));
$sk = sodium_crypto_sign_secretkey($kp);
$payload = "PHPN-UPDATE-PAYLOAD v2.0.0\n" . str_repeat(implode('', array_map('chr', range(0, 255))), 400); // binary, ~100 KB
$sha = hash('sha256', $payload);
$platforms = ['linux-x86_64', 'linux-arm64', 'windows-x64', 'macos-arm64', 'macos-x86_64', 'android-arm64', 'android-x86_64'];
$sign = fn (string $version, string $platform, string $sum) =>
    base64_encode(sodium_crypto_sign_detached("phpn-update-v1\n$version\n$platform\n$sum\n", $sk));
$feed = function (string $version, string $url, string $sum, ?string $signedSum = null, ?string $signedVersion = null) use ($platforms, $sign, $payload) {
    $assets = [];
    foreach ($platforms as $p) {
        $assets[$p] = ['url' => $url, 'sha256' => $sum, 'size' => strlen($payload),
            'signature' => $sign($signedVersion ?? $version, $p, $signedSum ?? $sum)];
    }
    header('Content-Type: application/json');
    echo json_encode(['name' => 'demo', 'version' => $version, 'notes' => 'Faster start-up', 'date' => '2026-12-01T10:00:00Z',
        'assets' => $assets], JSON_UNESCAPED_SLASHES);
};
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
switch ($path) {
    case '/feed.json':
        $feed('2.0.0', 'files/app-v2.bin', $sha); // relative to the feed
        break;
    case '/redirect.json':
        $feed('2.0.0', '/go/app', $sha);
        break;
    case '/go/app':
        header('Location: /files/app-v2.bin', true, 302);
        break;
    case '/old.json':
        $feed('1.0.0', 'files/app-v2.bin', $sha);
        break;
    case '/tampered.json': // signed, but the file on the server is not the one that was signed
        $bad = hash('sha256', 'something else');
        $feed('2.0.0', 'files/app-v2.bin', $bad);
        break;
    case '/badsig.json': // the signature is for another version (a replayed signature)
        $feed('2.0.0', 'files/app-v2.bin', $sha, null, '1.9.0');
        break;
    case '/files/app-v2.bin':
        header('Content-Type: application/octet-stream');
        echo $payload;
        break;
    default:
        http_response_code(404);
        echo 'not found';
}
