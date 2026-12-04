<?php
// objects and method calls: binary-trees (allocation-heavy)
final class Node
{
    public function __construct(public ?Node $left = null, public ?Node $right = null)
    {
    }

    public function check(): int
    {
        return 1 + ($this->left === null ? 0 : $this->left->check() + $this->right->check());
    }
}

function bottomUp(int $depth): Node
{
    return $depth > 0 ? new Node(bottomUp($depth - 1), bottomUp($depth - 1)) : new Node();
}

$maxDepth = 15;
$stretch = bottomUp($maxDepth + 1)->check();
$long = bottomUp($maxDepth);
$out = "stretch=$stretch";
for ($d = 4; $d <= $maxDepth; $d += 2) {
    $iters = 1 << ($maxDepth - $d + 4);
    $check = 0;
    for ($i = 0; $i < $iters; $i++) {
        $check += bottomUp($d)->check();
    }
    $out .= " $d:$check";
}
echo "binary_trees: $out long=" . $long->check() . "\n";
