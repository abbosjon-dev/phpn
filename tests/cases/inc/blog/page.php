<?php /** @var View $this */ ?>
<h1><?= $this->e($title) ?></h1>
template=<?= $__template ?>

<?php if ($items): ?>
<ul>
<?php foreach ($items as $i => $item): ?>
  <?= $this->render('item', ['n' => $i + 1, 'item' => $item]) ?>
<?php endforeach ?>
</ul>
<?php else: ?>
<p>none</p>
<?php endif ?>
<?php
// closures in an included file are bound to the includer's $this
$shout = function (string $s): string {
    return strtoupper($this->e($s));
};
$quiet = fn (string $s): string => strtolower($this->e($s));
?>
closures: <?= $shout('a & b') ?> <?= $quiet('C < D') ?> <?= get_class((fn () => $this)()) ?>

