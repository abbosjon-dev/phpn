<?php

use App\Service\Inventory;

// No require/include: App\* and Text\* classes are found automatically via phpn.json
$inventory = new Inventory();
$inventory->add('Teapot', 85000, 3);
$inventory->add('Tea bowl', 12000, 12);
$inventory->add('Tablecloth', 140000, 1);
echo $inventory->report();

function risky(Inventory $inv): void
{
    $inv->add('Broken', -5, 1);
}

try {
    risky($inventory);
} catch (InvalidArgumentException $e) {
    echo "Caught: ", $e->getMessage(), "\n", $e->getTraceAsString(), "\n";
}
