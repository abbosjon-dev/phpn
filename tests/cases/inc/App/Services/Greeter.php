<?php
namespace App\Services {
    use App\Models\{User, Role};
    use App\Contracts\HasName as Named;
    use function App\Models\helper;
    use const App\Models\VERSION;

    class Greeter
    {
        public function greet(Named $who): string
        {
            $role = $who instanceof User ? $who->role : '-';
            return sprintf("Salom, %s (%s) v%s | %s | %s", $who->name(), $role, VERSION, helper(), strtoupper('ok'));
        }

        public static function make(): static { return new static(); }
    }
}

namespace {
    function global_fn() { return 'global'; }
}
