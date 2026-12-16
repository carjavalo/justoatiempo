<?php

namespace App\Support;

use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\LineaServicio;
use App\Models\Programacion;
use App\Models\ProgramacionAsignacion;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lo que queda en orden cuando se elimina un lugar (empresa, sede, sucursal), una línea o una persona: nadie sigue
 * asignado ni programado ahí, y nada se borra.
 *
 * - Las asignaciones vigentes terminan ayer: siguen en el historial de cada persona, que queda sin esa asignación.
 * - Las que aún no empiezan se quitan (quedan marcadas como eliminadas).
 * - La programación de días por venir se quita; la de hoy y la pasada se conservan como se hizo.
 *
 * Cada método devuelve qué se hizo (los ids), para dejarlo en la bitácora.
 */
class Retiro
{
    /** @param  Closure(Builder): void  $donde  las asignaciones y la programación de ese lugar */
    public static function lugar(Closure $donde): array
    {
        return [
            ...self::asignaciones(Asignacion::query()->actuales()->where($donde)->get()),
            'programacion_quitada' => self::programacionFutura(Programacion::query()->where($donde)),
        ];
    }

    /**
     * Una línea: quien solo la tenía a ella en una asignación queda sin esa asignación; quien la tenía junto a otras
     * conserva la asignación con las demás (la línea eliminada deja de verse en ella).
     */
    public static function linea(LineaServicio $linea): array
    {
        $soloEsta = Asignacion::query()->actuales()
            ->whereHas('lineas', fn ($q) => $q->whereKey($linea->id))
            ->with('lineas:id')
            ->get()
            ->filter(fn (Asignacion $a) => $a->lineas->pluck('id')->all() === [$linea->id]);

        return [
            ...self::asignaciones($soloEsta),
            'programacion_quitada' => self::programacionFutura(Programacion::query()->where('linea_servicio_id', $linea->id)),
        ];
    }

    /** Una persona: sus asignaciones terminan y sale de la programación de los días por venir. */
    public static function persona(int $usuario): array
    {
        $filas = ProgramacionAsignacion::query()
            ->where('user_id', $usuario)
            ->whereHas('programacion', fn ($q) => $q->whereDate('fecha', '>', today()))
            ->get();
        $filas->each->delete();

        return [
            ...self::asignaciones(Asignacion::query()->actuales()->where('user_id', $usuario)->get()),
            'programacion_quitada' => $filas->pluck('id')->all(),
        ];
    }

    /**
     * Lo que quien actúa retira de una persona que también trabaja donde él no gestiona (otra empresa, otra sede o
     * líneas de otra persona): terminan solo las asignaciones que ve y, de las que comparten lugar con líneas ajenas,
     * solo salen las suyas. Sale además de la programación de los días por venir en lo que él ve. En lo demás todo
     * sigue igual: no se desactiva ni se elimina.
     */
    public static function deLaOperacion(User $persona, User $quien): array
    {
        $hechas = ['terminada' => [], 'quitada' => [], 'solo_sus_lineas' => []];
        $lugares = [];
        $visibles = $persona->asignaciones()->actuales()->with(['lineas', 'empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre'])->get()
            ->filter(fn (Asignacion $a) => $quien->veAsignacion($a));

        foreach ($visibles as $a) {
            $lugares[] = $a->lugar();
            $hechas[self::terminarLoSuyo($a, $quien)['accion']][] = $a->id;
        }

        $filas = ProgramacionAsignacion::query()
            ->where('user_id', $persona->id)
            ->whereHas('programacion', fn ($q) => $q->whereDate('fecha', '>', today()))
            ->with('programacion')
            ->get()
            ->filter(fn (ProgramacionAsignacion $f) => $quien->motivoFueraDeAlcance(
                $f->programacion->empresa_id, $f->programacion->sede_id, $f->programacion->sucursal_id, [$f->programacion->linea_servicio_id],
            ) === null);
        $filas->each->delete();

        return [
            'asignaciones_terminadas' => $hechas['terminada'],
            'asignaciones_quitadas' => $hechas['quitada'],
            // Con líneas que gestiona otra persona: esas siguen en el mismo lugar
            'asignaciones_partidas' => $hechas['solo_sus_lineas'],
            'programacion_quitada' => $filas->pluck('id')->values()->all(),
            'lugares' => array_values(array_unique($lugares)),
        ];
    }

    /**
     * Termina lo que quien actúa gestiona de una asignación (al terminarla a mano o al retirar a la persona de su
     * operación), con su rastro en la bitácora:
     * - si toda es suya: la que ya corría termina ayer; la que aún no empezaba (o empezó hoy) se quita: nunca aplicó;
     * - si tiene líneas que gestiona otra persona, solo salen las suyas: la que aún no empezaba sigue con las demás y la
     *   que ya corría termina ayer y sigue desde hoy, en el mismo lugar, solo con las demás (ver partir).
     *
     * @return array{accion: 'terminada'|'quitada'|'solo_sus_lineas', ajenas: Collection<int, LineaServicio>}
     */
    public static function terminarLoSuyo(Asignacion $asignacion, User $quien): array
    {
        $ajenas = $asignacion->lineasFueraDe($quien);
        $antes = $asignacion->paraBitacora();
        $empezada = $asignacion->empezada();

        if ($ajenas->isNotEmpty() && ! $empezada) {
            $asignacion->lineas()->sync($ajenas->pluck('id')->all());
            Bitacora::registrar('editada', $asignacion, ['persona' => $antes['persona'], 'lineas' => ['antes' => $antes['lineas'], 'despues' => $ajenas->pluck('nombre')->all()]]);
        } elseif ($ajenas->isNotEmpty()) {
            $sigue = self::partir($asignacion, today(), $ajenas->pluck('id')->all());
            Bitacora::registrar('terminada', $asignacion, [...$antes, 'hasta' => $asignacion->fecha_fin->toDateString(), 'siguen_en_el_lugar' => $sigue?->id]);
        } elseif (! $empezada) {
            Bitacora::registrar('quitada', $asignacion, $antes);
            $asignacion->delete();
        } else {
            self::terminarAntesDe($asignacion, today());
            Bitacora::registrar('terminada', $asignacion, [...$antes, 'hasta' => $asignacion->fecha_fin->toDateString()]);
        }

        return ['accion' => match (true) {
            $ajenas->isNotEmpty() => 'solo_sus_lineas',
            ! $empezada => 'quitada',
            default => 'terminada',
        }, 'ajenas' => $ajenas];
    }

    /**
     * Parte una asignación que ya corre: termina la víspera de `$desde` y sigue desde `$desde`, en el mismo lugar y con
     * su cargo, su función y su fin, solo con las líneas que siguen (las que gestiona otra persona). La historia queda
     * como fue: las líneas de antes siguen en la asignación terminada.
     *
     * @param  list<int>  $lineasQueSiguen
     */
    public static function partir(Asignacion $asignacion, Carbon $desde, array $lineasQueSiguen): ?Asignacion
    {
        $fin = $asignacion->fecha_fin?->copy();
        self::terminarAntesDe($asignacion, $desde);
        if ($lineasQueSiguen === []) {
            return null;
        }

        $sigue = Asignacion::create([
            'user_id' => $asignacion->user_id, 'empresa_id' => $asignacion->empresa_id, 'sede_id' => $asignacion->sede_id, 'sucursal_id' => $asignacion->sucursal_id,
            'cargo' => $asignacion->cargo, 'gestiona' => $asignacion->gestionaAqui(),
            'fecha_inicio' => $desde->toDateString(), 'fecha_fin' => $fin?->toDateString(), 'duracion' => $fin ? 'fechas' : 'indefinida',
            'creada_por' => auth()->id(),
        ]);
        $sigue->lineas()->sync($lineasQueSiguen);
        Bitacora::registrar('creada', $sigue, [...$sigue->paraBitacora(), 'sigue_de' => $asignacion->id]);

        return $sigue;
    }

    /** @param  Collection<int, Asignacion>  $asignaciones */
    private static function asignaciones(Collection $asignaciones): array
    {
        $terminadas = [];
        $quitadas = [];
        foreach ($asignaciones as $a) {
            // Igual que al terminarla a mano: si aún no había empezado, se quita; si ya corría, termina ayer
            if (! $a->empezada()) {
                $a->delete();
                $quitadas[] = $a->id;
            } else {
                self::terminarAntesDe($a, today());
                $terminadas[] = $a->id;
            }
        }

        return ['asignaciones_terminadas' => $terminadas, 'asignaciones_quitadas' => $quitadas];
    }

    /** La asignación queda hasta la víspera de `$desde` (como una entre dos fechas). */
    private static function terminarAntesDe(Asignacion $asignacion, Carbon $desde): void
    {
        $asignacion->update(['fecha_fin' => $desde->copy()->subDay()->toDateString(), 'duracion' => 'fechas', 'duracion_cantidad' => null]);
    }

    private static function programacionFutura(Builder $consulta): array
    {
        $futuras = $consulta->whereDate('fecha', '>', today())->get();
        $futuras->each->delete();

        return $futuras->pluck('id')->all();
    }
}
