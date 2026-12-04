<?php

namespace App\Stores;

use App\Models\Vazifa;
use Phpn\Net\FetchError;
use Phpn\Net\Ws;
use Phpn\Store;

/** Holat ombori: ma'lumotlar SQLite'da (db()), server bilan sinxronlash — http(), jonli yangilanish — ws() */
class VazifaStore extends Store
{
    /** @var list<Vazifa> */
    public array $vazifalar = [];
    public string $filtr = 'hammasi';
    public string $server = 'http://127.0.0.1:8080';
    public string $sinxronVaqt = '';
    public bool $jonli = false;
    private ?Ws $ws = null;

    public function __construct()
    {
        Vazifa::jadval();
        $this->yukla();
    }

    public function yukla(): void
    {
        $this->vazifalar = array_map(fn ($r) => Vazifa::from($r), db()->vazifa->latest()->all());
    }

    /** forma ma'lumotlari: ['matn' => ..., 'ustuvorlik' => ..., 'muddat' => ...] */
    public function qosh(array $d): void
    {
        db()->vazifa->create(matn: $d['matn'], ustuvorlik: $d['ustuvorlik'] ?? 'orta', muddat: $d['muddat'] ?? '');
        $this->yukla();
        toast("Qo'shildi: {$d['matn']}");
    }

    public function almashtir(int $id): void
    {
        $v = $this->top($id);
        db()->vazifa->update($id, tayyor: !$v->tayyor);
        $this->yukla();
    }

    public function ochir(int $id): void
    {
        db()->vazifa->delete($id);
        $this->yukla();
        toast("O'chirildi");
    }

    public function tozala(): void
    {
        db()->vazifa->where('tayyor', true)->delete();
        $this->yukla();
    }

    /** serverdagi ro'yxat bilan birlashtirish: yo'qlari ikki tomonga qo'shiladi */
    public function sinxron(): string
    {
        $api = http($this->server);
        $uzoq = $api->get('/api/vazifalar', cache: true);
        if ($api->offline) {
            return "Tarmoq yo'q — keshdagi " . count($uzoq) . " ta vazifa ko'rsatildi";
        }
        $bor = array_column($uzoq, 'matn');
        $yuborildi = 0;
        foreach ($this->vazifalar as $v) {
            if (!in_array($v->matn, $bor, true)) {
                $api->post('/api/vazifalar', ['matn' => $v->matn, 'ustuvorlik' => $v->ustuvorlik, 'muddat' => $v->muddat]);
                $yuborildi++;
            }
        }
        $mahalliy = array_map(fn ($v) => $v->matn, $this->vazifalar);
        $olindi = 0;
        foreach ($uzoq as $r) {
            if (!in_array($r['matn'], $mahalliy, true)) {
                db()->vazifa->create(matn: $r['matn'], tayyor: $r['tayyor'], ustuvorlik: $r['ustuvorlik'] ?? 'orta', muddat: $r['muddat'] ?? '');
                $olindi++;
            }
        }
        $this->yukla();
        $this->sinxronVaqt = date('H:i');
        return "Yuborildi: $yuborildi, olindi: $olindi";
    }

    /** WebSocket: serverda o'zgarish bo'lsa — darhol sinxronlash */
    public function jonliAlmashtir(bool $yoq): void
    {
        $this->jonli = $yoq;
        if (!$yoq) {
            $this->ws?->close();
            $this->ws = null;
            return;
        }
        $url = preg_replace('#^http#', 'ws', $this->server) . '/jonli';
        $this->ws = ws($url)->on(function ($x) {
            toast("Server: {$x['tur']}");
            try {
                $this->sinxron();
            } catch (FetchError $e) {
            }
        });
    }

    public function ulangan(): bool
    {
        return $this->ws?->connected ?? false;
    }

    public function top(int $id): ?Vazifa
    {
        return first($this->vazifalar, fn ($v) => $v->id === $id);
    }

    public function korinadigan(): array
    {
        return match ($this->filtr) {
            'faol' => filter($this->vazifalar, fn ($v) => !$v->tayyor),
            'tayyor' => filter($this->vazifalar, fn ($v) => $v->tayyor),
            default => $this->vazifalar,
        };
    }

    public function qolgan(): int
    {
        return count(filter($this->vazifalar, fn ($v) => !$v->tayyor));
    }

    public function foiz(): float
    {
        return $this->vazifalar ? 1 - $this->qolgan() / count($this->vazifalar) : 0.0;
    }
}
