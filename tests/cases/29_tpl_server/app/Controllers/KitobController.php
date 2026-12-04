<?php

namespace App\Controllers;

use Phpn\Http\Request;
use Phpn\Http\Response;

class KitobController
{
    public function __construct()
    {
        db()->table('kitob', id: 'pk', nom: 'text', muallif: 'text', sahifa: 'int = 0', oqildi: 'bool = false');
    }

    public function royxat(int $sahifa = 1, string $q = ''): array
    {
        return db()->kitob->search('nom', $q)->oldest()->page($sahifa, 2)->all();
    }

    public function qosh(Request $r): array
    {
        $d = $r->validate(nom: 'required|max:40', muallif: 'required', sahifa: 'int');
        return db()->kitob->create($d);
    }

    public function bitta(int $id): ?array
    {
        return db()->kitob->find($id);
    }

    public function oqildi(int $id): array
    {
        $k = db()->kitob->findOrFail($id);
        db()->kitob->update($id, oqildi: !$k['oqildi']);
        return db()->kitob->find($id);
    }

    public function ochir(int $id): bool
    {
        db()->kitob->delete($id) || abort(404);
        return true;
    }

    public static function statistika(): array
    {
        return ['jami' => db()->kitob->count(), 'oqilgan' => db()->kitob->where('oqildi', true)->count()];
    }

    public function sahifa(): Response
    {
        return view('web/Bosh', ['kitoblar' => db()->kitob->oldest()->all(), 'sarlavha' => 'Kitoblar <ro\'yxati>']);
    }
}
