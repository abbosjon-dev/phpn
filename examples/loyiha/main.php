<?php

use App\Xizmat\Ombor;

// require/include yo'q: App\* va Matn\* klasslari phpn.json orqali avtomatik topiladi
$ombor = new Ombor();
$ombor->qosh('Choynak', 85000, 3);
$ombor->qosh('Piyola', 12000, 12);
$ombor->qosh('Dasturxon', 140000, 1);
echo $ombor->hisobot();

function xavfli(Ombor $o): void
{
    $o->qosh('Xato', -5, 1);
}

try {
    xavfli($ombor);
} catch (InvalidArgumentException $e) {
    echo "Ushlandi: ", $e->getMessage(), "\n", $e->getTraceAsString(), "\n";
}
