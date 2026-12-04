<html>
<?php $items = ['one', 'two']; ?>
<ul>
<?php foreach ($items as $i => $item): ?>
  <li id="<?= $i ?>"><?= strtoupper($item) ?></li>
<?php endforeach; ?>
</ul>
<?php if (count($items) > 1): ?>
  <p>Many</p>
<?php endif ?>
</html>
