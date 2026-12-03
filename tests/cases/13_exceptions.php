<?php
class ValidationError extends InvalidArgumentException
{
    public function __construct(string $message, private string $field)
    {
        parent::__construct($message, 422);
    }
    public function getField(): string { return $this->field; }
}

function tekshir(array $user): void
{
    if (!isset($user['ism'])) throw new ValidationError("Ism kerak", 'ism');
    if ($user['yosh'] < 18) throw new RangeException("Yosh kichik: {$user['yosh']}");
    echo "OK: {$user['ism']}\n";
}

foreach ([['ism' => 'Ali', 'yosh' => 20], ['yosh' => 30], ['ism' => 'Vali', 'yosh' => 10]] as $u) {
    try {
        tekshir($u);
    } catch (ValidationError $e) {
        echo get_class($e), ": ", $e->getMessage(), " (", $e->getField(), ", ", $e->getCode(), ")\n";
    } catch (LogicException | RuntimeException $e) {
        echo "Boshqa: ", get_class($e), " - ", $e->getMessage(), "\n";
    } finally {
        echo "finally\n";
    }
}

function f($n) {
    try {
        if ($n == 0) return "nol";
        if ($n == 1) throw new Exception("bir");
        return "boshqa";
    } catch (Exception $e) {
        return "ushlandi: " . $e->getMessage();
    } finally {
        echo "[f($n) finally] ";
    }
}
echo f(0), "\n", f(1), "\n", f(2), "\n";

// ichma-ich va qayta otish
try {
    try {
        throw new RuntimeException("ichki", 5);
    } catch (RuntimeException $e) {
        echo "ichki ushlandi\n";
        throw new LogicException("tashqi", 0, $e);
    } finally {
        echo "ichki finally\n";
    }
} catch (Exception $e) {
    echo $e->getMessage(), " <- ", $e->getPrevious()->getMessage(), " ", $e->getPrevious()->getCode(), "\n";
}

// runtime xatolar ham exception
try { echo intdiv(1, 0); } catch (DivisionByZeroError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo 1 % 0; } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
try { $x = null; $x->metod(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { echo "abc" * 2; } catch (TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo match(99) { 1 => 'a' }; } catch (\UnhandledMatchError $e) { echo $e->getMessage(), "\n"; }
try { $cls = "DateTimeYoq"; new $cls(); } catch (Error $e) { echo "Error: ", $e->getMessage(), "\n"; } catch (Throwable $t) { echo "throwable\n"; }

// sikl ichida break/continue bilan finally
for ($i = 0; $i < 4; $i++) {
    try {
        if ($i == 1) continue;
        if ($i == 3) break;
        echo "i=$i ";
    } finally {
        echo "(fin $i) ";
    }
}
echo "\n";

// throw ifoda sifatida
function ism(?string $s): string { return $s ?? throw new InvalidArgumentException("null"); }
try { echo ism("Ali"), " "; echo ism(null); } catch (InvalidArgumentException $e) { echo "xato: ", $e->getMessage(), "\n"; }

// exception obyekti
$e = new Exception("xabar", 42);
echo $e->getMessage(), " ", $e->getCode(), " ", $e->getLine(), " ", basename($e->getFile()), " ", $e instanceof Throwable ? "throwable" : "", "\n";
$lines = explode("\n", (string)$e);
echo str_replace(__FILE__, 'FILE', $lines[0]), "\n";

class Resurs
{
    public static array $log = [];
    public function __construct(private string $nom) { self::$log[] = "ochildi:$nom"; }
    public function ishlat(bool $xato) { if ($xato) throw new RuntimeException("$this->nom buzildi"); return "$this->nom ishladi"; }
}
function ishlov(bool $xato) {
    $r = new Resurs($xato ? 'B' : 'A');
    try {
        return $r->ishlat($xato);
    } finally {
        Resurs::$log[] = "yopildi";
    }
}
echo ishlov(false), "\n";
try { ishlov(true); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
echo implode(",", Resurs::$log), "\n";

$count = 0;
function rekursiv($n) { global $count; $count++; if ($n == 0) throw new OverflowException("tub"); try { rekursiv($n - 1); } finally { } }
try { rekursiv(50); } catch (OverflowException $e) { echo "chuqurlik $count\n"; }
echo "oxiri\n";
throw new LogicException("ushlanmagan");
