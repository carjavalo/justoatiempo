<?php

namespace App\Models;

use App\Support\Permisos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Dónde presta el servicio una persona y qué hace allí: una empresa (sin empresa, toda la línea), su sede y su
 * sucursal (opcionales), las líneas de servicio que hace y el periodo. Una persona puede tener varias a la vez, con
 * una función distinta en cada una: su cargo en ese lugar (vacío: el de la persona) y si allí gestiona según su rol
 * o solo trabaja (p. ej. coordina en Ditransa y es auxiliar en otra empresa: en la otra no gestiona a nadie).
 */
class Asignacion extends Model
{
    use SoftDeletes;

    protected $table = 'asignaciones';

    /** Cómo se elige el periodo. */
    public const DURACIONES = [
        'indefinida' => 'Indefinida',
        'dias' => 'Por días',
        'semanas' => 'Por semanas',
        'meses' => 'Por meses',
        'fechas' => 'Entre dos fechas',
    ];

    protected $fillable = ['user_id', 'empresa_id', 'sede_id', 'sucursal_id', 'cargo', 'gestiona', 'fecha_inicio', 'fecha_fin', 'duracion', 'duracion_cantidad', 'creada_por'];

    protected function casts(): array
    {
        return ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'duracion_cantidad' => 'integer', 'gestiona' => 'boolean'];
    }

    /**
     * Si en este lugar gestiona según su rol (lo que su rol le deja hacer aplica aquí) o solo trabaja. Una asignación
     * leída sin esa columna, o creada antes de existir, gestiona: es lo que hacían todas hasta entonces.
     */
    public function gestionaAqui(): bool
    {
        return $this->getAttribute('gestiona') ?? true;
    }

    /** El cargo con el que trabaja aquí: el de la asignación o, si no tiene, el de la persona (o su rol). */
    public function cargoEfectivo(?User $persona = null): string
    {
        $persona ??= $this->usuario;

        return filled($this->cargo) ? $this->cargo : $persona->cargoGeneral();
    }

    /** [empresa, sede, sucursal] de la asignación. */
    public function lugarIds(): array
    {
        return [$this->empresa_id, $this->sede_id, $this->sucursal_id];
    }

    /**
     * Si un lugar abarca a otro: toda la línea abarca todo; una empresa entera, sus sedes y sucursales; una sede, sus
     * sucursales. Cada lugar es [empresa, sede, sucursal] (null: entero).
     *
     * @param  array{0: int|null, 1: int|null, 2: int|null}  $mayor
     * @param  array{0: int|null, 1: int|null, 2: int|null}  $menor
     */
    public static function abarca(array $mayor, array $menor): bool
    {
        foreach ([0, 1, 2] as $i) {
            if ($mayor[$i] !== null && $mayor[$i] !== $menor[$i]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Las otras asignaciones de la persona que comparten alguna de estas líneas en fechas que se cruzan, en el mismo
     * lugar o en uno que abarca a este o que este abarca (Ditransa entera y Ditransa · TuGo se cruzan; TuGo y
     * Falabella no). En el mismo lugar es una repetición; anidadas, una redundancia que se avisa.
     *
     * @param  array{0: int|null, 1: int|null, 2: int|null}  $lugar
     * @param  list<int>  $lineas
     * @param  list<int>  $excepto  las que no cuentan (la que se edita o se traslada)
     * @return EloquentCollection<int, Asignacion>
     */
    public static function cruces(int $usuario, array $lugar, array $lineas, Carbon $inicio, ?Carbon $fin, array $excepto = []): EloquentCollection
    {
        return self::query()
            ->with(['lineas:id,nombre', 'empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre'])
            ->where('user_id', $usuario)
            ->whereKeyNot($excepto)
            ->whereHas('lineas', fn ($q) => $q->whereIn('lineas_servicio.id', $lineas))
            ->whereDate('fecha_inicio', '<=', ($fin ?? Carbon::create(9999))->toDateString())
            ->where(fn ($q) => $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $inicio->toDateString()))
            ->orderBy('fecha_inicio')
            ->get()
            ->filter(fn (self $a) => self::abarca($a->lugarIds(), $lugar) || self::abarca($lugar, $a->lugarIds()))
            ->values();
    }

    /**
     * Las líneas de la asignación que quien actúa no gestiona en su lugar (p. ej. aseo, para quien coordina solo
     * logística). Esas no las toca: al editar, terminar o trasladar, siguen como estaban.
     *
     * @return SupportCollection<int, LineaServicio>
     */
    public function lineasFueraDe(User $quien): SupportCollection
    {
        if ($quien->sinLimites()) {
            return collect();
        }

        return $this->loadMissing('lineas')->lineas
            ->filter(fn (LineaServicio $l) => $quien->motivoFueraDeAlcance($this->empresa_id, $this->sede_id, $this->sucursal_id, [$l->id]) !== null)
            ->values();
    }

    /** Si ya empezó (antes de hoy): su lugar y su inicio son historia, y cambiarlos la reescribiría. */
    public function empezada(): bool
    {
        return $this->fecha_inicio->lt(today());
    }

    /**
     * Si se puede eliminar: una que aún no empieza o una creada hoy (un error de captura). Una que ya corrió se
     * termina, para que su historia siga contando (la programación y los análisis de Drivin de esos días).
     */
    public function eliminable(): bool
    {
        return ! $this->empezada() || (bool) $this->created_at?->isToday();
    }

    /** Lo que se guarda en la bitácora: dónde, qué y cuándo, legible sin consultar otras tablas. */
    public function paraBitacora(): array
    {
        return [
            'persona' => $this->usuario?->name,
            'lugar' => $this->lugar(),
            'lineas' => $this->lineas()->pluck('nombre')->all(),
            'cargo' => $this->cargo,
            'gestiona' => $this->gestionaAqui(),
            'desde' => $this->fecha_inicio?->toDateString(),
            'hasta' => $this->fecha_fin?->toDateString(),
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class)->withTrashed();
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class)->withTrashed();
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class)->withTrashed();
    }

    public function lineas(): BelongsToMany
    {
        return $this->belongsToMany(LineaServicio::class, 'asignacion_linea')->orderBy('orden');
    }

    public function creadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por')->withTrashed();
    }

    /** Las que están en curso hoy: ya empezaron y no han terminado. */
    public function scopeVigentes(Builder $q, ?Carbon $dia = null): Builder
    {
        $fecha = ($dia ?? today())->toDateString();

        return $q->whereDate('asignaciones.fecha_inicio', '<=', $fecha)
            ->where(fn (Builder $w) => $w->whereNull('asignaciones.fecha_fin')->orWhereDate('asignaciones.fecha_fin', '>=', $fecha));
    }

    /**
     * Las que caben en lo que ve alguien (lo que revisa User::veAsignacion, en la consulta): en cada una de sus líneas,
     * las de los lugares que ve en ella y, si su rol ve todas las líneas, también las demás, en los lugares que ve.
     */
    public function scopeQueVe(Builder $q, User $quien): Builder
    {
        if ($quien->sinLimites()) {
            return $q;
        }
        if ($quien->soloLoSuyo()) {
            return $q->whereRaw('1 = 0');
        }

        $porLinea = LineaServicio::whereIn('id', $quien->lineasIds())->get()->mapWithKeys(fn (LineaServicio $l) => [$l->id => $quien->alcanceEn($l)]);
        $todasLasLineas = $quien->rolPermite(Permisos::TODAS_LAS_LINEAS);
        $general = $quien->alcanceEn();

        return $q->where(function (Builder $o) use ($porLinea, $todasLasLineas, $general) {
            $o->whereRaw('1 = 0');
            // En cada una de sus líneas, los lugares que ve en ella
            foreach ($porLinea as $lineaId => $alcance) {
                $o->orWhere(fn (Builder $l) => $alcance->filtrarAsignaciones($l->whereHas('lineas', fn ($q) => $q->whereKey($lineaId))));
            }
            // Con todas las líneas, también las demás, con sus lugares en general
            if ($todasLasLineas) {
                $o->orWhere(fn (Builder $l) => $general->filtrarAsignaciones($l->whereDoesntHave('lineas', fn ($q) => $q->whereIn('lineas_servicio.id', $porLinea->keys()))));
            }
        });
    }

    /** Las que cubren una sede: asignadas a ella o a toda su empresa. */
    public function scopeCubrenSede(Builder $q, int $sede, ?int $empresa): Builder
    {
        return $q->where(function (Builder $w) use ($sede, $empresa) {
            $w->where('asignaciones.sede_id', $sede);
            if ($empresa !== null) {
                $w->orWhere(fn (Builder $e) => $e->where('asignaciones.empresa_id', $empresa)->whereNull('asignaciones.sede_id'));
            }
        });
    }

    /** Las que cubren una sucursal: asignadas a ella, a toda su sede o a toda su empresa (una propia, solo a ella). */
    public function scopeCubrenSucursal(Builder $q, int $sucursal, ?int $sede, ?int $empresa): Builder
    {
        return $q->where(function (Builder $w) use ($sucursal, $sede, $empresa) {
            $w->where('asignaciones.sucursal_id', $sucursal);
            if ($sede !== null) {
                $w->orWhere(fn (Builder $s) => $s->where('asignaciones.sede_id', $sede)->whereNull('asignaciones.sucursal_id'));
            }
            if ($sede !== null && $empresa !== null) {
                $w->orWhere(fn (Builder $e) => $e->where('asignaciones.empresa_id', $empresa)->whereNull('asignaciones.sede_id'));
            }
        });
    }

    /** Las actuales: las que no han terminado (vigentes y programadas). */
    public function scopeActuales(Builder $q): Builder
    {
        return $q->where(fn (Builder $w) => $w->whereNull('asignaciones.fecha_fin')->orWhereDate('asignaciones.fecha_fin', '>=', today()->toDateString()));
    }

    /** Las vigentes que terminan en los próximos 7 días. */
    public function scopeTerminanPronto(Builder $q): Builder
    {
        return $q->vigentes()->whereNotNull('asignaciones.fecha_fin')->whereDate('asignaciones.fecha_fin', '<=', today()->addDays(7)->toDateString());
    }

    public function scopeProgramadas(Builder $q): Builder
    {
        return $q->whereDate('asignaciones.fecha_inicio', '>', today()->toDateString());
    }

    public function scopeTerminadas(Builder $q): Builder
    {
        return $q->whereNotNull('asignaciones.fecha_fin')->whereDate('asignaciones.fecha_fin', '<', today()->toDateString());
    }

    /** vigente, programada o terminada (según la fecha de hoy). */
    public function estado(): string
    {
        return match (true) {
            $this->fecha_inicio->isFuture() => 'programada',
            $this->fecha_fin !== null && $this->fecha_fin->lt(today()) => 'terminada',
            default => 'vigente',
        };
    }

    /**
     * Fecha de fin según cómo se eligió el periodo: indefinida (sin fin), por días, semanas o meses (contando el
     * día de inicio) o entre dos fechas (la elegida).
     */
    public static function calcularFin(Carbon $inicio, string $duracion, ?int $cantidad, ?Carbon $finElegido): ?Carbon
    {
        return match ($duracion) {
            'dias' => $inicio->copy()->addDays(max(1, (int) $cantidad) - 1),
            'semanas' => $inicio->copy()->addWeeks(max(1, (int) $cantidad))->subDay(),
            'meses' => $inicio->copy()->addMonthsNoOverflow(max(1, (int) $cantidad))->subDay(),
            'fechas' => $finElegido,
            default => null,
        };
    }

    /** "Indefinida", "Por 15 días", "Por 3 meses" o "Hasta el 30 de nov. de 2026". */
    public function textoDuracion(): string
    {
        $n = $this->duracion_cantidad ?? 1;

        return match ($this->duracion) {
            'dias' => 'Por '.$n.' '.($n === 1 ? 'día' : 'días'),
            'semanas' => 'Por '.$n.' '.($n === 1 ? 'semana' : 'semanas'),
            'meses' => 'Por '.$n.' '.($n === 1 ? 'mes' : 'meses'),
            'fechas' => 'Entre dos fechas',
            default => 'Indefinida',
        };
    }

    /** "Ditransa · TuGo · Cali Sur" (sin empresa: "Toda la línea"). */
    public function lugar(): string
    {
        $partes = array_filter([$this->empresa?->nombre ?? 'Toda la línea', $this->sede?->nombre, $this->sucursal?->nombre]);

        return implode(' · ', $partes);
    }
}
