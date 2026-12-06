<?php
// http_build_query: nested arrays, null / bool values, encoding

echo http_build_query(['a' => 1, 'b' => 'x y', 'c' => 'ä&='] ), "\n";
echo http_build_query(['tags' => ['a', 'b'], 'f' => ['x' => 1, 'y' => ['z' => 'deep']]]), "\n";
echo http_build_query(['n' => null, 't' => true, 'f' => false, 'z' => 0, 'e' => '']), "\n";
echo http_build_query([3 => 'three', 'k' => 1.5]), "\n";
echo http_build_query([]), "|\n";
echo http_build_query(['only' => null]), "|\n";
