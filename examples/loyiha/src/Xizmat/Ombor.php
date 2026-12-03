<?php

namespace App\Xizmat;

use App\Model\Mahsulot;
use Matn\Jadval;
use function Matn\som;

final class Ombor
{
    /** @var Mahsulot[] */
    private array $mahsulotlar = [];

    public function qosh(string $nom, int $narx, int $soni): void
    {
        $this->mahsulotlar[] = new Mahsulot($nom, $narx, $soni);
    }

    public function hisobot(): Jadval
    {
        $j = new Jadval(['Mahsulot', 'Narx', 'Soni', 'Jami']);
        foreach ($this->mahsulotlar as $m) {
            $j->qator([$m->nom, som($m->narx), $m->soni, som($m->jami())]);
        }
        return $j;
    }
}
