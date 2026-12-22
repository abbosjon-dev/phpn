<?php
// __halt_compiler(): the data after it, and __COMPILER_HALT_OFFSET__
$data = file_get_contents(__FILE__, false, null, __COMPILER_HALT_OFFSET__);
var_dump($data);
var_dump(highlight_string('<?php echo "hi"; // c', true));
highlight_string("<?php\n\$a = 1;\n?>\ntext");
echo "\n";
file_put_contents(sys_get_temp_dir() . '/phpn_strip_test.php', "<?php\n// comment\n/* block */ echo   1 + 2 ;\n\n\$x = 3;\n");
var_dump(php_strip_whitespace(sys_get_temp_dir() . '/phpn_strip_test.php'));
unlink(sys_get_temp_dir() . '/phpn_strip_test.php');
interface DeclIface {}
trait DeclTrait {}
class DeclA { use DeclTrait; }
class DeclB extends DeclA implements DeclIface {}
$user = array_values(array_filter(get_declared_classes(), fn ($c) => str_starts_with($c, 'Decl')));
var_dump($user, in_array('DeclIface', get_declared_interfaces()), in_array('DeclTrait', get_declared_traits()));
var_dump(in_array('DeclIface', get_declared_classes()), in_array('stdClass', get_declared_classes()));
__halt_compiler();raw data here
second line
