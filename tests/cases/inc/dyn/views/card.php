<div class="card"><h2><?= htmlspecialchars($title) ?></h2>
<?php foreach ($items as $i => $item): ?>
  <p><?= $i + 1 ?>. <?= $item ?></p>
<?php endforeach; ?>
</div>
<?php
$rendered = ($rendered ?? 0) + 1;   // written back to the including scope
$fromView = 'set by ' . basename(__FILE__);
