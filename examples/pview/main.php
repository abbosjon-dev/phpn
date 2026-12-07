<?php
// Platform views on a real platform: a web view (HTML from PHP whose JavaScript talks back), a video and a map.
// The CI runs it in the Android emulator (tools/ci-android-pview.sh), the iOS simulator and on macOS
// (.github/workflows/ci.yml) and checks the lines it prints ("pview: ...") and screenshots.
//   phpn run examples/pview  |  phpn apk examples/pview  |  phpn ios examples/pview

use Phpn\App;

$app = new App(title: 'Platform views', width: 400, height: 720, transition: 'none');
$app->route('/', 'pages/Home');
$app->run();
