x=<?= $v_x ?> y=<?= $v_y ?> numeric=<?= $v_7 ?? 'unset' ?> isset this=<?= var_export(isset($this), true) ?>

<?php $probe = function (): string { return isset($this) ? 'bound' : 'unbound'; }; ?>
closure in a file included without an object: <?= $probe() ?>

