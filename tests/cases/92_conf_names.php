<?php
namespace App\Models {
    class User {}
    function helper() { return __FUNCTION__; }
}

namespace App {
    // class names are case-insensitive, ::class keeps the spelling as written, namespace\ is relative
    var_dump(new models\user instanceof Models\User);
    var_dump(Models\USER::class, namespace\Models\User::class);
    var_dump(\get_class(new namespace\Models\User));
    var_dump(Models\HELPER());
    $d = new \Datetime('2020-01-02 03:04:05 UTC');
    var_dump($d->format('Y-m-d'));
    var_dump(\STRTOUPPER('abc'));
}
