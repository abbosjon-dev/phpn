<?php
// Standard enums of newer PHP versions (module 'enums' in src/Driver.php: linked only when the program uses one).

/** PHP 8.6: a sort direction (https://wiki.php.net/rfc/sort_direction_enum) */
enum SortDirection
{
    case Ascending;
    case Descending;
}
