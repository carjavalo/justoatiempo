<?php

namespace App\Support;

use App\Models\Asignacion;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lo que una persona alcanza a ver y operar de una línea de servicio: los lugares (empresa, y si se quiere su sede y
 * su sucursal) de las empresas que reciben la línea, dentro de sus asignaciones. Lo usan la programación, la
 * asistencia, las novedades y el informe diario de cada línea, para que todos muestren lo mismo.
 */
final class OperacionLinea
{
    private ?Collection $lugares = null;

    private function __construct(public readonly LineaServicio $linea, public readonly Alcance $alcance, public readonly User $user) {}

    /** Para usar una herramienta de la línea: su rol debe tener el permiso y debe trabajar en ella (o verlas todas). */
    public static function para(User $user, LineaServicio $linea, string $permiso): self
    {
        abort_unless($linea->activa, 404);
        abort_unless($user->puedeEnLinea($permiso, $linea), 403, $user->puede($permiso)
            ? 'No trabajas en esta línea de servicio.'
            : ($user->motivoSinPermiso($permiso) ?? 'Tu rol no tiene permiso para entrar a esta sección.'));

        return new self($linea, $user->alcanceEn($linea), $user);
    }

    /**
     * Los lugares donde se presta la línea y que alcanza a ver: cada empresa activa que la recibe, cada una de sus
     * sedes activas y cada sucursal activa de esas sedes.
     *
     * @return Collection<int, array{clave: string, empresa_id: int, sede_id: int|null, sucursal_id: int|null, nombre: string, empresa: string, detalle: string|null}>
     */
    public function lugares(): Collection
    {
        return $this->lugares ??= Empresa::query()
            ->where('activo', true)
            ->whereHas('lineas', fn ($q) => $q->whereKey($this->linea->id))
            ->with(['sedes' => fn ($q) => $q->where('activo', true)->orderBy('nombre'), 'sedes.sucursales' => fn ($q) => $q->where('activo', true)->orderBy('nombre')])
            ->orderBy('nombre')
            ->get(['id', 'nombre'])
            ->flatMap(function (Empresa $e) {
                $lugares = [self::lugar($e->id, null, null, $e->nombre, $e->nombre, 'Toda la empresa')];
                foreach ($e->sedes as $sede) {
                    $lugares[] = self::lugar($e->id, $sede->id, null, "{$e->nombre} · {$sede->nombre}", $e->nombre, 'Toda la sede');
                    foreach ($sede->sucursales as $sucursal) {
                        $lugares[] = self::lugar($e->id, $sede->id, $sucursal->id, "{$e->nombre} · {$sede->nombre} · {$sucursal->nombre}", $e->nombre, $sucursal->ciudad);
                    }
                }

                return $lugares;
            })
            ->filter(fn (array $l) => $this->alcance->incluye($l['empresa_id'], $l['sede_id'], $l['sucursal_id']))
            ->values();
    }

    /** @return array{clave: string, empresa_id: int, sede_id: int|null, sucursal_id: int|null, nombre: string, empresa: string, detalle: string|null} */
    private static function lugar(int $empresa, ?int $sede, ?int $sucursal, string $nombre, string $nombreEmpresa, ?string $detalle): array
    {
        return [
            'clave' => self::clave($empresa, $sede, $sucursal),
            'empresa_id' => $empresa,
            'sede_id' => $sede,
            'sucursal_id' => $sucursal,
            'nombre' => $nombre,
            'empresa' => $nombreEmpresa,
            'detalle' => $detalle,
        ];
    }

    /** "3-5-0": empresa, sede y sucursal (0 si no la fija), para elegir un lugar en un formulario. */
    public static function clave(int $empresa, ?int $sede, ?int $sucursal): string
    {
        return $empresa.'-'.($sede ?? 0).'-'.($sucursal ?? 0);
    }

    /** El lugar de una clave, si es uno de los que ve. */
    public function lugarDe(?string $clave): ?array
    {
        return $clave === null ? null : $this->lugares()->firstWhere('clave', $clave);
    }

    /** Si un lugar (empresa, sede y sucursal) es de la línea y está en lo que ve. */
    public function incluye(int $empresa, ?int $sede, ?int $sucursal): bool
    {
        return $this->lugares()->contains('clave', self::clave($empresa, $sede, $sucursal));
    }

    /**
     * Limita una consulta con columnas empresa_id, sede_id y sucursal_id (programaciones, novedades) a lo que ve:
     * las empresas que reciben la línea y, si sus asignaciones lo fijan, su sede y su sucursal.
     */
    public function filtrar(Builder $q, string $tabla): Builder
    {
        $empresas = $this->lugares()->pluck('empresa_id')->unique()->values()->all();
        $q->whereIn("{$tabla}.empresa_id", $empresas);
        if ($this->alcance->todo) {
            return $q;
        }

        return $q->where(function (Builder $w) use ($tabla) {
            $w->whereRaw('1 = 0');
            foreach ($this->alcance->lugares as $l) {
                $w->orWhere(fn (Builder $o) => $o->where("{$tabla}.empresa_id", $l['empresa'])
                    ->when($l['sede'], fn ($s, int $id) => $s->where("{$tabla}.sede_id", $id))
                    ->when($l['sucursal'], fn ($s, int $id) => $s->where("{$tabla}.sucursal_id", $id)));
            }
        });
    }

    /**
     * Todas las personas activas de la línea ese día, para programarlas en cualquier lugar (no solo donde está su
     * asignación): las de toda la línea y las asignadas a un lugar que se ve. Cada una con dónde está asignada.
     *
     * @return Collection<int, array{persona: User, asignadaEn: string}>
     */
    public function personasDeLaLinea(Carbon $dia): Collection
    {
        $asignaciones = Asignacion::vigentes($dia)
            ->whereHas('lineas', fn ($q) => $q->whereKey($this->linea->id))
            ->whereIn('user_id', User::where('activo', true)->select('id'))
            ->with('empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre')
            ->orderBy('fecha_inicio')
            ->get()
            ->filter(fn (Asignacion $a) => $this->tocaAsignacion($a));

        $personas = User::whereIn('id', $asignaciones->pluck('user_id')->unique())->orderBy('name')->get(['id', 'name', 'cedula', 'cargo']);

        return $personas->map(fn (User $u) => [
            'persona' => $u,
            'asignadaEn' => $asignaciones->where('user_id', $u->id)->map(fn (Asignacion $a) => $a->lugar())->unique()->implode(' / '),
        ])->values();
    }

    /**
     * Si una asignación de la línea toca lo que ve: es de toda la línea, está en uno de sus lugares, o es de toda la
     * empresa o toda la sede que contiene alguno de ellos (quien está en toda la sede también trabaja en su sucursal;
     * quien está en una sucursal no trabaja en la vecina). La misma regla de Asignacion::scopeCubrenSucursal. Es la
     * regla de la operación diaria: programación y novedades ofrecen a las mismas personas. Solo para operar el día:
     * para editar o terminar asignaciones rige el alcance exacto.
     */
    public function tocaAsignacion(Asignacion $a): bool
    {
        return $a->empresa_id === null || $this->incluye($a->empresa_id, $a->sede_id, $a->sucursal_id)
            || $this->lugares()->contains(fn ($l) => $l['empresa_id'] === $a->empresa_id
                && ($a->sede_id === null || ($l['sede_id'] === $a->sede_id && $a->sucursal_id === null)));
    }

    /**
     * Las claves de los lugares que ve donde cubre una asignación: el suyo y los que contiene (toda la empresa cubre sus
     * sedes y sucursales), y también la empresa o la sede que la contienen.
     *
     * @return list<string>
     */
    public function lugaresDe(Asignacion $a): array
    {
        return $this->lugares()->filter(fn ($l) => $a->empresa_id === null || ($a->empresa_id === $l['empresa_id']
            && ($l['sede_id'] === null || $a->sede_id === null || $a->sede_id === $l['sede_id'])
            && ($l['sucursal_id'] === null || $a->sucursal_id === null || $a->sucursal_id === $l['sucursal_id'])))->pluck('clave')->values()->all();
    }

    /**
     * Las personas activas que pueden trabajar en un lugar ese día: las que tienen una asignación vigente en la
     * línea que cubre el lugar (o toda la línea), y las de una sede o sucursal dentro de él.
     *
     * @return Collection<int, User>
     */
    public function personasEn(int $empresa, ?int $sede, ?int $sucursal, Carbon $dia): Collection
    {
        $asignadas = Asignacion::vigentes($dia)
            ->whereHas('lineas', fn ($q) => $q->whereKey($this->linea->id))
            ->where(fn (Builder $w) => $w->whereNull('asignaciones.empresa_id')->orWhere(fn (Builder $e) => $e
                ->where('asignaciones.empresa_id', $empresa)
                ->when($sede, fn ($q, int $id) => $q->where(fn ($s) => $s->whereNull('asignaciones.sede_id')->orWhere('asignaciones.sede_id', $id)))
                ->when($sucursal, fn ($q, int $id) => $q->where(fn ($s) => $s->whereNull('asignaciones.sucursal_id')->orWhere('asignaciones.sucursal_id', $id)))))
            ->select('user_id');

        return User::whereIn('id', $asignadas)->where('activo', true)
            ->orderBy('name')
            ->get(['id', 'name', 'cedula', 'cargo']);
    }

    /**
     * El cargo de cada persona en un lugar de la línea (User::cargoEn: el de su asignación de la línea que lo cubre, la
     * más precisa, o si no tiene uno propio allí, el suyo), para las listas de la operación. Sus asignaciones vigentes de
     * la línea y su rol se cargan de una vez, con lo que User::vigentes() necesita: sin una consulta por fila.
     *
     * @param  iterable<int|null>  $personas
     * @return Closure(int|null, int|null=, int|null=, int|null=): (string|null) persona, empresa, sede y sucursal
     */
    public static function cargos(LineaServicio $linea, iterable $personas): Closure
    {
        $usuarios = User::withTrashed()
            ->whereIn('id', collect($personas)->filter()->unique()->values())
            ->with(['rolUsuario:id,nombre', ...User::CON_VIGENTES])
            ->get(['id', 'cargo', 'rol', 'rol_id'])
            ->keyBy('id');

        // Con la línea: el cargo que tiene en otra línea en el mismo lugar no es el de aquí
        return fn (?int $persona, ?int $empresa = null, ?int $sede = null, ?int $sucursal = null): ?string => $persona === null
            ? null
            : $usuarios->get($persona)?->cargoEn($empresa, $sede, $sucursal, $linea);
    }

    /** Lo que acompaña el nombre de una persona en las listas: "Conductor · C.C. 1001" (lo que haya de los dos). */
    public static function detalle(?string $cargo, ?string $cedula): string
    {
        return implode(' · ', array_filter([$cargo, $cedula ? "C.C. {$cedula}" : null], fn ($parte) => filled($parte)));
    }

    /**
     * Si en esta línea ve solo lo suyo (su jornada, sus entregas, sus acciones), como un auxiliar: su rol solo ve lo
     * suyo, o ve lo de su asignación y en esta línea solo trabaja (ninguna de sus asignaciones de la línea gestiona; p.
     * ej. coordina aseo en Ditransa y es conductor de logística en otra empresa). Sin esta regla su tablero y su día en
     * esa línea saldrían vacíos (allí no gestiona nada), en vez de su propio desempeño. Si su rol ve todas las líneas,
     * en esa línea ve lo de donde gestiona en las demás (User::alcanceEn): ahí no es un auxiliar, como en Informes y
     * Seguimiento. La usan los tableros de las líneas y su día (DashboardController, LineaController, DiaLogistica y
     * DiaLinea).
     */
    public static function soloLoSuyoEn(User $user, LineaServicio $linea): bool
    {
        if ($user->soloLoSuyo()) {
            return true;
        }
        if ($user->alcance() !== Permisos::ALCANCE_ASIGNACION) {
            return false;
        }
        $deLaLinea = self::asignacionesEn($user, $linea);

        return $deLaLinea->isNotEmpty() && ! $deLaLinea->contains(fn (Asignacion $a) => $a->gestionaAqui())
            && $user->alcanceEn($linea)->vacio();
    }

    /**
     * Lo que ubica el desempeño de quien ve solo lo suyo en la línea (soloLoSuyoEn): las empresas donde trabaja en ella,
     * sin fijar sede ni sucursal (sus entregas en cualquier parte de ellas son suyas). Cuentan también las asignaciones
     * donde solo trabaja, que User::alcanceEn deja fuera a quien ve lo de su asignación.
     */
    public static function alcanceDeLoSuyo(User $user, LineaServicio $linea): Alcance
    {
        if ($user->soloLoSuyo()) {
            return $user->alcanceEn($linea)->soloEmpresas();
        }
        $deLaLinea = self::asignacionesEn($user, $linea);

        return $deLaLinea->contains(fn (Asignacion $a) => $a->empresa_id === null)
            ? Alcance::todo()
            : Alcance::lugares($deLaLinea->map(fn (Asignacion $a) => ['empresa' => $a->empresa_id, 'sede' => null, 'sucursal' => null]));
    }

    /** @return Collection<int, Asignacion> Sus asignaciones vigentes en la línea (gestione o solo trabaje en ellas). */
    private static function asignacionesEn(User $user, LineaServicio $linea): Collection
    {
        return $user->vigentes()->filter(fn (Asignacion $a) => $a->lineas->contains('id', $linea->id))->values();
    }
}
