<html>
<?php $items = ['bir', 'ikki']; ?>
<ul>
<?php foreach ($items as $i => $item): ?>
  <li id="<?= $i ?>"><?= strtoupper($item) ?></li>
<?php endforeach; ?>
</ul>
<?php if (count($items) > 1): ?>
  <p>Ko'p</p>
<?php endif ?>
</html>
