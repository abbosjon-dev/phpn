<?php
declare(strict_types=1);
// Mobile calculator: our own widgets (Key, Display) — inherit from Widget, drawn via __ui_*.
// Desktop:   phpn run examples/calculator.php
// Android:   phpn apk examples/calculator.php -o calculator.apk --name Calculator

use Phpn\Ui\{App, VBox, HBox, Label, Widget, Theme};

/** A large key with rounded corners: three styles */
final class Key extends Widget
{
    private bool $pressed = false;

    public function __construct(public string $label, private \Closure $onPress, private string $kind = 'digit')
    {
        $this->grow = true;
    }

    public function measure(float $maxW): array { return [64, 64]; }

    public function draw(): void
    {
        [$bg, $fg] = match ($this->kind) {
            'op' => [0xF59E0B, 0xFFFFFF],
            'system' => [0xD4D4D8, 0x18181B],
            'equals' => [Theme::PRIMARY, 0xFFFFFF],
            default => [0xFFFFFF, 0x18181B],
        };
        if ($this->pressed) {
            $bg = self::dim($bg);
        }
        __ui_rect($this->x, $this->y, $this->w, $this->h, $bg, 18, $this->kind === 'digit' ? 0xE4E4E7 : -1, 1);
        $size = 26;
        $tw = __ui_text_width($this->label, $size, false);
        __ui_text($this->x + ($this->w - $tw) / 2, $this->y + ($this->h - $size * 1.25) / 2, $this->label, $size, $fg, false);
    }

    public function event(array $e, App $app): bool
    {
        $inside = $this->contains($e['x'], $e['y']);
        if ($e['type'] === 'down' && $inside) {
            return $this->pressed = true;
        }
        if ($e['type'] === 'up' && $this->pressed) {
            $this->pressed = false;
            if ($inside) {
                ($this->onPress)($this->label);
            }
            return true;
        }
        return false;
    }

    private static function dim(int $c): int
    {
        $k = fn(int $s) => (int)(((($c >> $s) & 0xFF)) * 0.85) << $s;
        return $k(16) | $k(8) | $k(0);
    }
}

/** Result display: expression (small) and value (large, right-aligned) */
final class Display extends Widget
{
    public string $expr = '';
    public string $value = '0';

    public function measure(float $maxW): array { return [$maxW, 150]; }

    public function draw(): void
    {
        $size = 56;
        while ($size > 24 && __ui_text_width($this->value, $size, false) > $this->w - 16) {
            $size -= 4;
        }
        $ew = __ui_text_width($this->expr, 20, false);
        __ui_text($this->x + $this->w - $ew - 8, $this->y + 30, $this->expr, 20, Theme::MUTED, false);
        $vw = __ui_text_width($this->value, $size, false);
        __ui_text($this->x + $this->w - $vw - 8, $this->y + $this->h - $size * 1.3, $this->value, $size, 0x18181B, false);
    }
}

final class Calculator
{
    private Display $display;
    private ?float $previous = null;
    private ?string $op = null;
    private bool $newNumber = true;
    private array $history = [];

    public function __construct()
    {
        $this->display = new Display();
    }

    public function press(string $t): void
    {
        match (true) {
            ctype_digit($t) => $this->digit($t),
            $t === ',' => $this->comma(),
            $t === 'C' => $this->clear(),
            $t === '±' => $this->negate(),
            $t === '%' => $this->percent(),
            $t === '=' => $this->evaluate(),
            default => $this->chooseOp($t),
        };
    }

    private function digit(string $d): void
    {
        $v = $this->display->value;
        if ($this->newNumber || $v === '0') {
            $v = '';
        }
        if (strlen(str_replace(['-', ','], '', $v)) < 12) {
            $this->display->value = $v . $d;
        }
        $this->newNumber = false;
    }

    private function comma(): void
    {
        if ($this->newNumber) {
            $this->display->value = '0';
            $this->newNumber = false;
        }
        if (!str_contains($this->display->value, ',')) {
            $this->display->value .= ',';
        }
    }

    private function number(): float
    {
        return (float)str_replace(',', '.', $this->display->value);
    }

    private static function format(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) {
            return 'Error';
        }
        if (abs($x) >= 1e12 || ($x != 0 && abs($x) < 1e-9)) {
            return str_replace('.', ',', sprintf('%.6e', $x));
        }
        $s = rtrim(rtrim(number_format($x, 9, ',', ' '), '0'), ',');
        return $s === '-0' ? '0' : $s;
    }

    private function clear(): void
    {
        [$this->previous, $this->op, $this->newNumber] = [null, null, true];
        $this->display->value = '0';
        $this->display->expr = '';
    }

    private function negate(): void
    {
        $v = $this->display->value;
        if ($v !== '0') {
            $this->display->value = str_starts_with($v, '-') ? substr($v, 1) : "-$v";
        }
    }

    private function percent(): void
    {
        $x = $this->number() / 100;
        if ($this->previous !== null && in_array($this->op, ['+', '−'], true)) {
            $x *= $this->previous; // 200 + 10% = 220
        }
        $this->display->value = str_replace(' ', '', self::format($x));
        $this->newNumber = true;
    }

    private function chooseOp(string $o): void
    {
        if ($this->op !== null && !$this->newNumber) {
            $this->evaluate(false);
        }
        $this->previous = $this->number();
        $this->op = $o;
        $this->display->expr = self::format($this->previous) . " $o";
        $this->newNumber = true;
    }

    private function evaluate(bool $final = true): void
    {
        if ($this->op === null || $this->previous === null) {
            return;
        }
        $b = $this->number();
        $result = match ($this->op) {
            '+' => $this->previous + $b,
            '−' => $this->previous - $b,
            '×' => $this->previous * $b,
            '÷' => $b == 0 ? NAN : $this->previous / $b,
        };
        $expr = self::format($this->previous) . " {$this->op} " . self::format($b);
        $this->history[] = "$expr = " . self::format($result);
        $this->display->expr = $final ? "$expr =" : '';
        $this->display->value = str_replace(' ', '', self::format($result));
        $this->previous = $final ? null : $result;
        $this->op = null;
        $this->newNumber = true;
    }

    public function ui(): VBox
    {
        $press = $this->press(...);
        $row = fn(array $keys) => new HBox(array_map(
            fn(array $k) => new Key($k[0], $press, $k[1] ?? 'digit'), $keys), 10);
        return new VBox([
            new Label('Calculator', 22, Theme::TEXT, true),
            new Label('phpn · PHP → C → ARM64', 13, Theme::MUTED),
            $this->display,
            $row([['C', 'system'], ['±', 'system'], ['%', 'system'], ['÷', 'op']]),
            $row([['7'], ['8'], ['9'], ['×', 'op']]),
            $row([['4'], ['5'], ['6'], ['−', 'op']]),
            $row([['1'], ['2'], ['3'], ['+', 'op']]),
            $row([['0'], [','], ['=', 'equals']]),
        ], 10, 20);
    }
}

$app = new App('Calculator', 360, 640, 0xF4F4F5);
$app->run((new Calculator())->ui());
