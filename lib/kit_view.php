<?php
// phpn kit (UI): app(), go(), back(), toast(), Theme(), Store

/** joriy ilova: app()->dark = true; app()->version */
function app(): \Phpn\View\Host
{
    return \Phpn\View\Host::$cur;
}

/** sahifaga o'tish: go("/vazifa/3") */
function go(string $path): void
{
    \Phpn\View\Host::$cur->go($path);
}

/** oldingi sahifaga qaytish */
function back(): void
{
    \Phpn\View\Host::$cur->back();
}

/** qisqa xabar ekran pastida */
function toast(string $msg): void
{
    \Phpn\View\Host::$cur?->toast($msg);
}

/** ilova mavzusi: Theme(primary: '#7C3AED', radius: 14)->with(fon: '#FAFAFF') */
function Theme(...$v): \Phpn\View\ThemeData
{
    return new \Phpn\View\ThemeData($v);
}

/** forma: form(matn: 'required|max:200', email: 'email') */
function form(...$rules): \Phpn\View\Form
{
    return new \Phpn\View\Form($rules);
}

/** {await} bloklarini qayta yuklash */
function reload(string $prefix = ''): void
{
    \Phpn\View\View::reload($prefix);
    \Phpn\View\Host::$cur?->ui->invalidate();
}

/**
 * Holat ombori (Flutter'dagi ChangeNotifier/Provider kabi): {provide VazifaStore} bilan ilovaga beriladi,
 * komponentlarda {use VazifaStore as $vs}. Har hodisadan keyin ekran qayta quriladi, shuning uchun
 * odatda notify() chaqirish shart emas — faqat taymer yoki tarmoq javobidan keyin.
 */
abstract class Store
{
    public function notify(): void
    {
        \Phpn\Ui\App::$current?->invalidate();
    }
}
