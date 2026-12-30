<?php
namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\{Cache, DB};

class ServicioLogrosService
{
    public const HABILITADO_DESDE = '2026-11-18';

    public const ROTACION_DESDE = '2026-11-26';

    public const CINE_DESDE = '2026-12-03';

    public const METAS_ANTERIORES = [
        ['cantidad' => 5, 'nombre' => 'Brújula de Jack Sparrow', 'material' => 'Brújula de Jack Sparrow'],
        ['cantidad' => 10, 'nombre' => 'Sable de luz', 'material' => 'Sable de luz'],
        ['cantidad' => 15, 'nombre' => 'Anillo Único', 'material' => 'Anillo Único'],
        ['cantidad' => 20, 'nombre' => 'DeLorean', 'material' => 'DeLorean'],
        ['cantidad' => 25, 'nombre' => 'Stormbreaker', 'material' => 'Stormbreaker'],
        ['cantidad' => 30, 'nombre' => 'Guantelete del Infinito', 'material' => 'Guantelete del Infinito'],
        ['cantidad' => 35, 'nombre' => 'TemPad de Aquel que Permanece', 'material' => 'TemPad de Aquel que Permanece'],
        ['cantidad' => 40, 'nombre' => 'Trono de Yggdrasil (Dios Loki)', 'material' => 'Trono de Yggdrasil (Dios Loki)'],
        ['cantidad' => 45, 'nombre' => 'Máscara de Doctor Doom', 'material' => 'Máscara de Doctor Doom'],
        ['cantidad' => 50, 'nombre' => 'Las Pastillas Roja y Azul', 'material' => 'Las Pastillas Roja y Azul'],
        ['cantidad' => 55, 'nombre' => 'Bombilla de Thomas Edison', 'material' => 'Bombilla de Thomas Edison'],
        ['cantidad' => 60, 'nombre' => 'Un gran salto · La Luna', 'material' => 'Un gran salto · La Luna'],
    ];

    public const METAS = [
        ['cantidad' => 5, 'nombre' => 'Guantelete del Infinito', 'material' => 'Guantelete del Infinito'],
        ['cantidad' => 10, 'nombre' => 'TemPad de Aquel que Permanece', 'material' => 'TemPad de Aquel que Permanece'],
        ['cantidad' => 15, 'nombre' => 'Trono de Yggdrasil (Dios Loki)', 'material' => 'Trono de Yggdrasil (Dios Loki)'],
        ['cantidad' => 20, 'nombre' => 'Máscara de Doctor Doom', 'material' => 'Máscara de Doctor Doom'],
        ['cantidad' => 25, 'nombre' => 'Las Pastillas Roja y Azul', 'material' => 'Las Pastillas Roja y Azul'],
        ['cantidad' => 30, 'nombre' => 'Bombilla de Thomas Edison', 'material' => 'Bombilla de Thomas Edison'],
        ['cantidad' => 35, 'nombre' => 'Un gran salto · La Luna', 'material' => 'Un gran salto · La Luna'],
        ['cantidad' => 40, 'nombre' => 'Estación Espacial Internacional', 'material' => 'Estación Espacial Internacional'],
        ['cantidad' => 45, 'nombre' => 'Voyager 1', 'material' => 'Voyager 1'],
    ];

    public const METAS_CINE = [
        ['cantidad' => 5, 'nombre' => 'Wilson', 'material' => 'Wilson'],
        ['cantidad' => 10, 'nombre' => 'El boleto dorado', 'material' => 'El boleto dorado'],
        ['cantidad' => 15, 'nombre' => 'La bicicleta voladora', 'material' => 'La bicicleta voladora'],
        ['cantidad' => 20, 'nombre' => 'La capa de invisibilidad', 'material' => 'La capa de invisibilidad'],
        ['cantidad' => 25, 'nombre' => 'El neuralizador', 'material' => 'El neuralizador'],
        ['cantidad' => 30, 'nombre' => 'La mochila de protones', 'material' => 'La mochila de protones'],
        ['cantidad' => 35, 'nombre' => 'El tablero de Jumanji', 'material' => 'El tablero de Jumanji'],
        ['cantidad' => 40, 'nombre' => 'El control remoto universal', 'material' => 'El control remoto universal'],
        ['cantidad' => 45, 'nombre' => 'La lámpara del Genio', 'material' => 'La lámpara del Genio'],
    ];

    private const ROTACIONES_CINE = [
        '2026-12-10' => [
            5 => 'El látigo de Indiana Jones',
            10 => 'El paraguas volador de Mary Poppins',
            15 => 'El Sombrero Seleccionador',
            20 => 'La kryptonita de Superman',
            25 => 'La Máscara',
        ],
        '2026-12-17' => [
            5 => 'Los guantes de Rocky',
            10 => 'El ámbar del dinosaurio',
            15 => 'El escudo del Capitán América',
            20 => 'El tridente de Aquaman',
            25 => 'La Daga del Tiempo',
            30 => 'TARS',
            35 => 'La Varita de Saúco',
            40 => 'El anillo de portales',
            45 => 'La Estrella de la Muerte',
        ],
        '2026-12-24' => [
            5 => 'La casa voladora de Up',
            10 => 'La máquina de escribir de El resplandor',
            15 => 'El Corazón del Océano',
            20 => 'El huevo de Alien',
            25 => 'El casco de Iron Man',
            30 => 'La máscara del Depredador',
            35 => 'El casco de Darth Vader',
            40 => 'El endoesqueleto T-800',
            45 => 'El monolito de 2001',
        ],
        '2026-12-31' => [
            5 => 'El teléfono satelital del Espinosaurio',
            10 => 'La peonza de El origen',
            15 => 'Jar Jar Binks',
            20 => 'La máquina FLDSMDFR',
            25 => 'Isidorito Cañones',
            30 => 'La pistola del Depredador',
            35 => 'El brazo de Cobra',
            40 => 'El disco de identidad de Tron',
            45 => 'La mano del Terminator',
        ],
    ];

    public static function metasParaFecha(string $fecha): array
    {
        if ($fecha < self::HABILITADO_DESDE) return [];
        if ($fecha < self::ROTACION_DESDE) return self::METAS_ANTERIORES;
        if ($fecha < self::CINE_DESDE) return self::METAS;

        $rotaciones = self::ROTACIONES_CINE;
        ksort($rotaciones);
        $nombres = [];
        foreach ($rotaciones as $desde => $reemplazos) {
            if ($desde > $fecha) break;
            $nombres = array_replace($nombres, $reemplazos);
        }

        return array_map(static function (array $meta) use ($nombres): array {
            $nombre = $nombres[$meta['cantidad']] ?? null;
            return $nombre === null ? $meta : [...$meta, 'nombre' => $nombre, 'material' => $nombre];
        }, self::METAS_CINE);
    }

    public function resumen(int $usuarioId, string $fecha): array
    {
        $total = Cache::remember($this->clave($usuarioId, $fecha), 30, function () use ($usuarioId, $fecha) {
            $inicio = CarbonImmutable::parse($fecha, config('app.timezone'))->startOfDay();
            // user_id ya tiene índice. El histórico se consulta solo al expirar la caché,
            // nunca una vez por ficha ni con un temporizador nuevo en el navegador.
            return DB::table('historial_cambios_orden as h')
                ->join('ordenes as o', 'o.id', '=', 'h.orden_id')
                ->where('h.user_id', $usuarioId)
                ->where('h.created_at', '>=', $inicio->toDateTimeString())
                ->where('h.created_at', '<', $inicio->addDay()->toDateTimeString())
                ->where('o.estado', '!=', 'cancelado')
                ->whereNull('h.orden_detalle_id')
                ->where('h.datos_nuevo->origen', 'servicio_ficha')
                ->where('h.datos_nuevo->accion', 'entregar')
                ->whereIn('h.datos_nuevo->destino_entrega', ['mesa', 'llevar', 'delivery'])
                ->whereNotExists(fn ($query) => self::buscarReversionPosterior($query, 'h'))
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('historial_cambios_orden as previo')
                        ->whereColumn('previo.orden_id', 'h.orden_id')->whereColumn('previo.id', '<', 'h.id')
                        ->whereNull('previo.orden_detalle_id')
                        ->where('previo.datos_nuevo->origen', 'servicio_ficha')
                        ->where('previo.datos_nuevo->accion', 'entregar')
                        ->whereNotExists(fn ($reversion) => self::buscarReversionPosterior($reversion, 'previo'))
                        ->whereColumn('previo.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
                })->count();
        });
        $ayudas = Cache::remember($this->clave($usuarioId, $fecha).':ayudas', 30, function () use ($usuarioId, $fecha) {
            $inicio = CarbonImmutable::parse($fecha, config('app.timezone'))->startOfDay();
            $confirmadas = DB::table('historial_cambios_orden as h')
                ->join('ordenes as o', 'o.id', '=', 'h.orden_id')
                ->where('o.estado', '!=', 'cancelado')
                ->whereNull('h.orden_detalle_id')
                ->where('h.created_at', '>=', $inicio->toDateTimeString())
                ->where('h.created_at', '<', $inicio->addDay()->toDateTimeString())
                ->where('h.datos_nuevo->origen', 'servicio_ayuda')
                ->where('h.datos_nuevo->accion', 'confirmar')
                ->where('h.datos_nuevo->ayudante_id', $usuarioId)
                ->where('h.user_id', '!=', $usuarioId)
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('historial_cambios_orden as automatica')
                        ->whereColumn('automatica.orden_id', 'h.orden_id')
                        ->where('automatica.datos_nuevo->origen', 'servicio_ayuda_automatica')
                        ->whereColumn('automatica.user_id', 'h.datos_nuevo->ayudante_id')
                        ->whereColumn('automatica.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
                })
                ->whereNotExists(function ($query) use ($usuarioId) {
                    $query->selectRaw('1')->from('historial_cambios_orden as cierre')
                        ->whereColumn('cierre.orden_id', 'h.orden_id')
                        ->whereNull('cierre.orden_detalle_id')
                        ->where('cierre.user_id', $usuarioId)
                        ->where('cierre.datos_nuevo->origen', 'servicio_ficha')
                        ->where('cierre.datos_nuevo->accion', 'entregar')
                        ->whereNotExists(fn ($reversion) => self::buscarReversionPosterior($reversion, 'cierre'))
                        ->whereColumn('cierre.datos_nuevo->destino_entrega', 'h.datos_nuevo->destino_entrega');
                })->count();
            $automaticas = app(ServicioAyudasService::class)->creditos()
                ->where('h.user_id', $usuarioId)
                ->where('h.created_at', '>=', $inicio->toDateTimeString())
                ->where('h.created_at', '<', $inicio->addDay()->toDateTimeString())->count();
            return $confirmadas + $automaticas;
        });
        $puntos = (int) $total + $ayudas * 0.5;
        $historial = $fecha !== CarbonImmutable::today(config('app.timezone'))->toDateString();
        $metas = self::metasParaFecha($fecha);
        if ($historial) $metas = array_values(array_filter($metas, fn ($meta) => $puntos >= $meta['cantidad']));

        return [
            'habilitado_desde' => self::HABILITADO_DESDE, 'es_historial' => $historial,
            'usuario_id' => $usuarioId, 'fecha' => $fecha,
            'fichas_cerradas' => (int) $total, 'fichas_ayudadas' => (int) $ayudas,
            'puntos' => $puntos, 'metas' => $metas,
        ];
    }

    public static function buscarReversionPosterior(Builder $query, string $cierre): void
    {
        $query->selectRaw('1')->from('historial_cambios_orden as reversion')
            ->whereColumn('reversion.orden_id', "$cierre.orden_id")
            ->whereColumn('reversion.id', '>', "$cierre.id")
            ->whereNull('reversion.orden_detalle_id')
            ->where('reversion.datos_nuevo->origen', 'servicio_ficha')
            ->where('reversion.datos_nuevo->accion', 'deshacer_entrega')
            ->whereColumn('reversion.datos_nuevo->destino_entrega', "$cierre.datos_nuevo->destino_entrega");
    }

    public function invalidar(int $usuarioId, ?string $fecha = null): void
    {
        Cache::forget($this->clave($usuarioId, $fecha ?? now()->toDateString()));
        Cache::forget($this->clave($usuarioId, $fecha ?? now()->toDateString()).':ayudas');
    }

    private function clave(int $usuarioId, string $fecha): string
    {
        return "servicio:logros:v3:$usuarioId:$fecha";
    }
}
