<?php

namespace App\Models;

/** Vazifa modeli: bazadagi qator -> obyekt */
class Vazifa
{
    const USTUVORLIK = ['past' => 'Past', 'orta' => "O'rta", 'yuqori' => 'Yuqori'];

    public function __construct(
        public int $id,
        public string $matn,
        public bool $tayyor = false,
        public int $yaratilgan = 0,
        public string $ustuvorlik = 'orta',
        public string $muddat = '',
    ) {
    }

    /** jadval sxemasi (ilova va server bir xil) */
    public static function jadval(): void
    {
        db()->table('vazifa', id: 'pk', matn: 'text', tayyor: 'bool = false', yaratilgan: 'now',
            ustuvorlik: "text = 'orta'", muddat: "text = ''");
    }

    public static function from(array $r): Vazifa
    {
        return new Vazifa($r['id'], $r['matn'], $r['tayyor'], $r['yaratilgan'], $r['ustuvorlik'] ?: 'orta', $r['muddat'] ?? '');
    }

    public function holat(): string
    {
        return $this->tayyor ? 'Bajarildi' : 'Jarayonda';
    }

    public function rang(): string
    {
        return match ($this->ustuvorlik) {
            'yuqori' => 'danger',
            'past' => 'muted',
            default => 'primary',
        };
    }

    /** muddati o'tganmi */
    public function kechikkan(): bool
    {
        return !$this->tayyor && $this->muddat !== '' && $this->muddat < date('Y-m-d');
    }
}
