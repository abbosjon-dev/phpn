<?php
// Havolalar, named arguments, anonim klass, first-class callable, ArrayAccess

// 1) havolalar: foreach (&$v), use (&$x), &$param
$narxlar = ['non' => 4000, 'sut' => 12000, 'olma' => 15000];
foreach ($narxlar as &$narx) {
    $narx = (int)round($narx * 1.12);      // QQS qo'shildi — massivning o'zi o'zgaradi
}
unset($narx);

$jami = 0;
$hisobla = function (int $soni, int $narx) use (&$jami) { $jami += $soni * $narx; };
$hisobla(2, $narxlar['non']);
$hisobla(3, $narxlar['olma']);

function chegirma(int &$summa, int $foiz = 10): void { $summa -= intdiv($summa * $foiz, 100); }
chegirma($jami, foiz: 5);                // named argument
echo "Narxlar: ", json_encode($narxlar), "\nJami (5% chegirma bilan): $jami\n";

// 2) named arguments + konstruktor
final class Foydalanuvchi
{
    public function __construct(
        public string $ism,
        public string $rol = 'mehmon',
        public bool $faol = true,
        public ?string $email = null,
    ) {}
}
$u = new Foydalanuvchi(ism: 'Dilnoza', email: 'dilnoza@misol.uz');
echo json_encode($u), "\n";

// 3) anonim klass + interfeys
interface Formatlovchi { public function __invoke(string $s): string; }
$qavs = new class('[', ']') implements Formatlovchi {
    public function __construct(private string $chap, private string $ong) {}
    public function __invoke(string $s): string { return $this->chap . $s . $this->ong; }
};

// 4) first-class callable
$katta = strtoupper(...);
$teskari = strrev(...);
echo implode(' ', array_map($qavs, array_map($katta, ['php', 'native']))), ' ', $teskari('nphp'), "\n";

// 5) ArrayAccess
final class Kesh implements ArrayAccess
{
    private array $d = [];
    public int $hit = 0;
    public function offsetExists(mixed $k): bool { return isset($this->d[$k]); }
    public function offsetGet(mixed $k): mixed { $this->hit++; return $this->d[$k] ?? null; }
    public function offsetSet(mixed $k, mixed $v): void { $this->d[$k] = $v; }
    public function offsetUnset(mixed $k): void { unset($this->d[$k]); }
}
$kesh = new Kesh;
$kesh['user:1'] = $u;
echo $kesh['user:1']->ism, " | ", $kesh['user:2']?->ism ?? 'topilmadi', " | ", isset($kesh['user:1']) ? 'bor' : "yo'q", " | hit=", $kesh->hit, "\n";
