<?php
// included from a method: $this is the object
if (!function_exists('dyn_widget_frame')) {
    function dyn_widget_frame(string $s): string
    {
        return "[$s]";
    }
}
echo dyn_widget_frame($this->name . ' x' . $count), "\n";
return strtoupper($this->name);
