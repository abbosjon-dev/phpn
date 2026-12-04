<?php
// phpn kit (UI): app(), go(), back(), toast(), Theme(), form(), reload()

/** current app: app()->dark = true; app()->version */
function app(): \Phpn\View\Host
{
    return \Phpn\View\Host::$cur;
}

/** navigate to a page: go("/task/3") */
function go(string $path): void
{
    \Phpn\View\Host::$cur->go($path);
}

/** go back to the previous page */
function back(): void
{
    \Phpn\View\Host::$cur->back();
}

/** short message at the bottom of the screen */
function toast(string $msg): void
{
    \Phpn\View\Host::$cur?->toast($msg);
}

/** app theme: Theme(primary: '#7C3AED', radius: 14)->with(bg: '#FAFAFF') */
function Theme(...$v): \Phpn\View\ThemeData
{
    return new \Phpn\View\ThemeData($v);
}

/** form: form(text: 'required|max:200', email: 'email') */
function form(...$rules): \Phpn\View\Form
{
    return new \Phpn\View\Form($rules);
}

/** reload {await} blocks */
function reload(string $prefix = ''): void
{
    \Phpn\View\View::reload($prefix);
    \Phpn\View\Host::$cur?->ui->invalidate();
}
