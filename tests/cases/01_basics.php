<?php
// asosiy: o'zgaruvchilar, arifmetika, satrlar
$a = 10; $b = 3;
echo $a + $b, " ", $a - $b, " ", $a * $b, " ", $a / $b, " ", $a % $b, " ", $a ** $b, "\n";
echo 10 / 2, " ", 7 / 2, " ", -7 % 3, " ", 2 ** -1, " ", 2 ** 63, "\n";
echo PHP_INT_MAX + 1, " ", PHP_INT_MAX, " ", PHP_INT_MIN, "\n";
echo 0.1 + 0.2, " ", 1e100, " ", 1.0, " ", -0.0, " ", 1/3, " ", 1e15, " ", 123456789012345678, "\n";
echo intdiv(17, 5), " ", 17 <=> 5, " ", "a" <=> "b", "\n";
echo "5" + "10", " ", "1.5" + 1, " ", "3" * "4", " ", 10 - "2.5", "\n";
echo 7 & 3, " ", 7 | 8, " ", 7 ^ 2, " ", ~5, " ", 1 << 10, " ", -16 >> 2, "\n";
$s = "Salom";
$s .= ", ";
$s .= "dunyo";
echo $s, " (", strlen($s), ")\n";
$n = 5;
$arr = ['k' => 'qiymat', 3 => 'uch'];
echo "n=$n, arr[k]={$arr['k']}, arr[3]=$arr[3], arr[k]=$arr[k]\n";
echo 'single $n\n', "\n";
echo "tab:\t| esc: \\ \$n \x41\101\u{1F600}\n";
$x = <<<EOT
    Heredoc: $n
      indent saqlanadi
    oxiri {$arr['k']}
    EOT;
echo $x, "\n";
$y = <<<'EOT'
Nowdoc $n {$x}
EOT;
echo $y, "\n";
$i = 5;
echo $i++ + ++$i, " ", $i, " ", $i--, " ", --$i, "\n";
$z = null;
$z++;
echo $z, "\n";
$str = "a"; $str++; echo $str, " ";
$str = "Az"; $str++; echo $str, " ";
$str = "zz"; $str++; echo $str, " ";
$str = "a9"; $str++; echo $str, "\n";
echo true, "|", false, "|", null, "|", 3.0, "|", "abc"[1], "|", "abc"[-1], "\n";
$q = 10;
$q += 5; $q -= 3; $q *= 2; $q /= 4; echo $q, " ";
$q = 17; $q %= 5; $q **= 3; $q <<= 1; $q |= 1; $q ^= 2; $q &= 0xFF; echo $q, "\n";
echo 0x1F, " ", 0b101, " ", 017, " ", 0o17, " ", 1_000_000, "\n";
echo (int)"12abc", " ", (float)"3.14xyz", " ", (string)42, " ", (bool)"0" ? "t" : "f", " ", (int)3.99, " ", (int)-3.99, "\n";
echo 'Echo bir nechta', ' ', 'argument', PHP_EOL;
print "print ham ishlaydi\n";
$r = print "";
echo $r, "\n";
