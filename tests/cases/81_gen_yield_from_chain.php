<?php
// `yield from` chains (runtime/gen.c resume_in()): the consumer resumes the innermost generator directly. Sent values,
// return values, exceptions thrown inside the chain or into it, and keys must behave as when every level is resumed.
function leaf($n) { for ($i = 0; $i < $n; $i++) { $x = yield "v$i"; if ($x !== null) echo "leaf got $x\n"; } return "ret$n"; }
function mid($n) { $r = yield from leaf($n); echo "mid got $r\n"; yield "mid-after"; return "m$r"; }
function top() { $r = yield from mid(3); echo "top got $r\n"; try { yield from thrower(); } catch (Exception $e) { echo "caught ", $e->getMessage(), "\n"; } yield "end"; }
function thrower() { yield 1; throw new Exception("boom"); }
foreach (top() as $k => $v) echo "$k => $v\n";
$g = top();
echo $g->current(), "\n";
echo $g->send("S1"), "\n";
echo $g->send("S2"), "\n";
$g->next(); echo $g->current(), "\n";
// throw into a delegating generator
function t2() { try { yield from leaf(5); } catch (Exception $e) { echo "t2 caught ", $e->getMessage(), "\n"; yield "after"; } }
$g = t2(); echo $g->current(), "\n"; $g->next(); echo $g->current(), "\n";
echo $g->throw(new Exception("in")), "\n";
// uncaught from the leaf
function t3() { yield from thrower(); }
try { foreach (t3() as $v) echo "t3 $v\n"; } catch (Exception $e) { echo "outer caught ", $e->getMessage(), "\n"; }
// deep chain
function chain($d) { if ($d == 0) { yield 1; yield 2; return 7; } $r = yield from chain($d - 1); return $r + 1; }
$g = chain(20); $s = 0; foreach ($g as $v) $s += $v; echo $s, " ", $g->getReturn(), "\n";
// keys from delegated generators
function kg() { yield 'a' => 1; yield 'b' => 2; }
function ko() { yield 0; yield from kg(); yield 9; }
foreach (ko() as $k => $v) echo "$k:$v ";
echo "\n";
// a large number of delegations (template blocks)
$t = 0;
for ($i = 0; $i < 2000; $i++) foreach (top() as $v) $t++;
echo $t, "\n";
