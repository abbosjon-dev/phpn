<?php
return "Dear $name, you have $count new " . ($count === 1 ? 'comment' : 'comments') . '. this: ' . var_export(isset($this), true);
