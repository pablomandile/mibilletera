<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * La última categoría que la persona le dio a un comercio de un archivo
 * importado («Carrefour» → Supermercado). Se usa para precargarla la próxima
 * vez que aparece ese nombre. Reglas en BUSINESS_RULES.md §13.
 */
class MerchantCategory extends Model
{
    protected $fillable = ['user_id', 'type', 'nombre', 'category_id'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** «  Carrefour  Market » y «carrefour market» son el mismo comercio. */
    public static function normalizar(string $comercio): string
    {
        return mb_substr(Str::lower(Str::squish(Str::ascii($comercio))), 0, 100);
    }

    public static function recordar(User $user, string $type, string $comercio, int $categoryId): void
    {
        $nombre = self::normalizar($comercio);
        if ($nombre === '') {
            return;
        }

        self::updateOrCreate(
            ['user_id' => $user->id, 'type' => $type, 'nombre' => $nombre],
            ['category_id' => $categoryId],
        );
    }

    /**
     * Las categorías recordadas para estas filas, por external_id.
     *
     * @param  list<array{external_id: string, type: string, comercio: ?string}>  $filas
     * @return array<string, int>
     */
    public static function para(User $user, array $filas): array
    {
        $conNombre = array_filter($filas, fn ($f) => ($f['comercio'] ?? null) !== null);
        if ($conNombre === []) {
            return [];
        }

        $recordadas = self::where('user_id', $user->id)
            ->whereIn('nombre', array_map(fn ($f) => self::normalizar($f['comercio']), $conNombre))
            ->get(['type', 'nombre', 'category_id'])
            ->mapWithKeys(fn ($m) => [$m->type.'|'.$m->nombre => $m->category_id]);

        $resultado = [];
        foreach ($conNombre as $f) {
            $categoria = $recordadas[$f['type'].'|'.self::normalizar($f['comercio'])] ?? null;
            if ($categoria !== null) {
                $resultado[$f['external_id']] = $categoria;
            }
        }

        return $resultado;
    }
}
