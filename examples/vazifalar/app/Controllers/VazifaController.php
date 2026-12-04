<?php

namespace App\Controllers;

use App\Models\Vazifa;
use Phpn\Http\Request;

/** REST API: parametrlar nomi bo'yicha keladi ({id} yo'ldan, qolgani query/JSON tanasidan) */
class VazifaController
{
    public function __construct()
    {
        Vazifa::jadval();
    }

    // GET /api/vazifalar?sahifa=2&q=non
    public function index(int $sahifa = 1, string $q = ''): array
    {
        return db()->vazifa->search('matn', $q)->latest()->page($sahifa)->all();
    }

    // POST /api/vazifalar  {"matn": "..."}  -> 201
    public function store(Request $r): array
    {
        $d = $r->validate(matn: 'required|max:200', ustuvorlik: 'in:past,orta,yuqori', muddat: 'date');
        $v = db()->vazifa->create(matn: $d['matn'], ustuvorlik: $d['ustuvorlik'] ?? 'orta', muddat: $d['muddat'] ?? '');
        broadcast('/jonli', ['tur' => 'qoshildi', 'matn' => $v['matn']]);
        return $v;
    }

    // topilmasa -> 404
    public function show(int $id): ?array
    {
        return db()->vazifa->find($id);
    }

    public function toggle(int $id): array
    {
        $v = db()->vazifa->findOrFail($id);
        db()->vazifa->update($id, tayyor: !$v['tayyor']);
        broadcast('/jonli', ['tur' => 'yangilandi', 'id' => $id]);
        return db()->vazifa->find($id);
    }

    // -> 204
    public function destroy(int $id): bool
    {
        db()->vazifa->delete($id) || abort(404);
        broadcast('/jonli', ['tur' => "o'chirildi", 'id' => $id]);
        return true;
    }
}
