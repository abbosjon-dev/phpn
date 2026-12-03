<?php
// ---- fayllar va oqimlar ----
$dir = sys_get_temp_dir() . '/phpn_test_' . getmypid_safe();
function getmypid_safe() { return 'x'; }
@mkdir($dir);
mkdir("$dir/a/b/c", 0777, true);
var_dump(is_dir("$dir/a/b/c"), file_exists("$dir/yoq.txt"));
file_put_contents("$dir/data.txt", "birinchi qator\nikkinchi\n\noxirgi");
file_put_contents("$dir/data.txt", "\nqo'shimcha", FILE_APPEND);
echo file_get_contents("$dir/data.txt"), "\n---\n";
var_dump(file("$dir/data.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
echo filesize("$dir/data.txt"), " ", count(file("$dir/data.txt")), "\n";
$f = fopen("$dir/log.csv", "w");
foreach ([[1, 'olma', 2.5], [2, 'nok', 3]] as $row) fwrite($f, implode(",", $row) . "\n");
fclose($f);
$f = fopen("$dir/log.csv", "r");
while (($line = fgets($f)) !== false) { echo "> ", trim($line), "\n"; }
var_dump(feof($f));
fclose($f);
echo json_encode(scandir($dir)), " ", json_encode(array_map('basename', glob("$dir/*.txt"))), "\n";
echo json_encode(pathinfo('/var/www/sayt/index.blade.php')), "\n";
rename("$dir/log.csv", "$dir/log2.csv");
copy("$dir/log2.csv", "$dir/log3.csv");
var_dump(file_exists("$dir/log.csv"), file_exists("$dir/log3.csv"), unlink("$dir/log2.csv"), unlink("$dir/log3.csv"));
unlink("$dir/data.txt"); rmdir("$dir/a/b/c"); rmdir("$dir/a/b"); rmdir("$dir/a"); rmdir($dir);
var_dump(is_dir($dir), is_resource_like(STDOUT));
function is_resource_like($r) { return gettype($r); }
fwrite(STDOUT, "STDOUT orqali\n");

// ---- regex ----
var_dump(preg_match('/(\d{4})-(\d{2})-(\d{2})/', 'Sana: 2024-03-15 kuni', $m), $m);
preg_match('/(?<yil>\d{4})-(?<oy>\d+)/', 'x 2023-7 y', $m);
echo json_encode($m), "\n";
echo preg_match_all('/\b(\w)(\w*)\b/', 'salom katta dunyo', $m), " ", json_encode($m), "\n";
preg_match_all('/(\d+)([a-z])/', '1a 22b 333c', $m, PREG_SET_ORDER);
echo json_encode($m), "\n";
echo preg_replace('/\s+/', ' ', "  ko'p    bo'sh   joy  "), "|", preg_replace('/(\w+)@(\w+)\.com/', '$2 da ${1}', 'ali@gmail.com'), "\n";
echo preg_replace(['/a/', '/b/'], ['b', 'c'], 'aabb'), " ", preg_replace('/x/', 'y', 'xxxx', 2), "\n";
echo preg_replace_callback('/\d+/', fn($m) => $m[0] * 2, 'a1 b22 c333'), "\n";
echo json_encode(preg_split('/[\s,]+/', "olma, nok  uzum,gilos")), json_encode(preg_split('//', 'abc', -1, PREG_SPLIT_NO_EMPTY)), json_encode(preg_split('/(-)/', 'a-b-c', -1, PREG_SPLIT_DELIM_CAPTURE)), "\n";
echo preg_quote("Narx: $5.00 (taxminan)?"), " ", json_encode(preg_grep('/^\d+$/', ['1', 'a', '22', 'b3'])), "\n";
var_dump(preg_match('/^[\p{L} ]+$/u', "Oʻzbekiston Respublikasi"), preg_match('/SALOM/i', 'salom dunyo'), preg_match('/^abc$/m', "x\nabc\ny"));
echo preg_replace('/(?<=\d)(?=(\d{3})+$)/', ' ', '1234567'), "\n";

// ---- json_decode ----
$j = '{"ism":"Ali","yosh":30,"ball":[90,85.5,true,null],"manzil":{"shahar":"Toshkent","kod":"100000"},"bo\'sh":{},"u":"ü😀"}';
var_dump(json_decode($j, true));
$o = json_decode($j);
echo $o->ism, " ", $o->manzil->shahar, " ", $o->ball[1], " ", get_class($o), " ", json_encode($o), "\n";
var_dump(json_decode('[1, 2'), json_last_error(), json_last_error_msg(), json_decode('"matn"'), json_decode('12345678901234567890'), json_decode(' 3.5e2 '));
try { json_decode('{bad}', false, 512, JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }

// ---- sana ----
$t = 1710498645; // 2024-03-15 10:30:45 UTC
echo date('Y-m-d H:i:s', $t), " | ", date('D, d M Y', $t), " | ", date('l jS \of F Y h:i:s A', $t), "\n";
echo date('N w z t L W y n G g a', $t), " | ", date('c', $t), " | ", date('r', $t), " | ", date('U', $t), "\n";
echo mktime(0, 0, 0, 1, 1, 2000), " ", mktime(12, 30, 0, 13, 1, 2023), " ", date('Y-m-d', mktime(0, 0, 0, 2, 30, 2024)), "\n";
echo strtotime('2024-03-15 10:30:45'), " ", strtotime('2024-01-31'), " ", date('Y-m-d', strtotime('+1 day', $t)), " ", date('Y-m-d H:i', strtotime('+2 weeks 3 hours', $t)), "\n";
var_dump(checkdate(2, 29, 2024), checkdate(2, 29, 2023), strtotime('bema\'ni'));

// ---- UTF-8 ----
$s = "Oʻzbekiston — Тошкент 🇺🇿";
echo strlen($s), " ", mb_strlen($s), " ", mb_substr($s, 0, 11), " ", mb_substr($s, -6, 4), " ", mb_strtoupper("salom Тошкент ü"), " ", mb_strtolower("ÀÉÎ ДУНЁ"), "\n";
echo json_encode(mb_str_split("Олма")), " ", mb_strpos("Тошкент шаҳри", "шаҳ"), " ", mb_convert_case("салом дунё", MB_CASE_TITLE), " ", mb_str_pad("Ёз", 5, "*", STR_PAD_BOTH), "\n";

// ---- satr / massiv / matematika qo'shimchalari ----
echo substr_count("olma olma nok", "olma"), " ", strstr("user@mail.uz", "@"), " ", strstr("user@mail.uz", "@", true), " ", strrchr("a/b/c", "/"), " ", strtr("salom", "ao", "AO"), " ", strtr("Hi all", ["Hi" => "Salom", "all" => "hammaga"]), "\n";
echo wordwrap("Tez qo'ng'ir tulki dangasa itning ustidan sakraydi", 15, "\n", true), "\n";
echo htmlspecialchars("<a href='x'>T&C</a>"), " ", strip_tags("<b>qalin</b> matn"), " ", nl2br("a\nb"), " ", addslashes("O'Reilly"), "\n";
echo vsprintf("%s - %05.1f", ["narx", 3.14159]), " ", strcasecmp("SALOM", "salom"), strncmp("abcd", "abcf", 3), strnatcmp("img12", "img10"), " ", str_word_count("Bu yerda besh so'z bor"), " ", levenshtein("kitten", "sitting"), " ", similar_text("World", "Word"), "\n";
echo base64_encode("Salom, dunyo!"), " ", base64_decode("U2Fsb20sIGR1bnlvIQ=="), " ", bin2hex("abc"), " ", hex2bin("616263"), " ", urlencode("a b&c=d/é"), " ", rawurlencode("a b"), " ", urldecode("a+b%26c"), " ", http_build_query(['q' => 'php native', 'p' => 2]), "\n";
echo md5("salom"), " ", sha1("salom"), " ", crc32("salom"), " ", hash('sha256', 'salom'), " ", hash('crc32b', 'salom'), "\n";
echo md5(str_repeat("x", 1000)), " ", sha1(""), "\n";
echo json_encode(array_diff([1, 2, 3, 4], [2, 4])), json_encode(array_intersect_key(['a' => 1, 'b' => 2, 'c' => 3], ['a' => 0, 'c' => 0])), json_encode(array_pad([1, 2], 4, 0)), json_encode(array_pad([1], -3, 'x')), json_encode(array_count_values(['a', 'b', 'a', 1, 1])), "\n";
$arr = [1, 2, 3, 4, 5];
$removed = array_splice($arr, 1, 2, ['X', 'Y', 'Z']);
echo json_encode($arr), json_encode($removed), "\n";
$prices = ['olma' => 100, 'nok' => 200];
array_walk($prices, function ($v, $k) { echo "$k=$v;"; });
echo "\n", bindec('1101'), " ", decbin(13), " ", hexdec('ff'), " ", dechex(255), " ", octdec('777'), " ", base_convert('ff', 16, 2), " ", round(atan2(1, 1) * 4, 10), " ", log10(1000), " ", hypot(3, 4), "\n";
