<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Sucursal;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Services\Liquidacion\Tarifario;
use App\Support\Alcance;
use App\Support\Lugares;
use App\Support\OperacionLinea;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Las tarifas: lo que se cobra al cliente y lo que se paga a la persona por turno, hora extra y recargo, en cada lugar
 * y desde una fecha. Cuando un precio cambia se crea otra con su fecha, y lo trabajado antes conserva la suya.
 */
class TarifaController extends Controller
{
    public function index(Request $request): Response
    {
        $turnos = $this->turnosPorTarifa();
        $hoy = today()->toDateString();
        $tarifas = Tarifa::with('empresa:id,nombre,deleted_at', 'sede:id,nombre,deleted_at', 'sucursal:id,nombre,deleted_at')
            ->whereIn('tipo', $this->tipos($request))
            ->orderByDesc('desde')->orderByDesc('id')->get();
        // Entre las de un mismo lugar rige la última que ya empezó
        $vigentes = $tarifas->filter(fn (Tarifa $t) => $t->desde->toDateString() <= $hoy)->unique(fn (Tarifa $t) => $this->claveLugar($t))->pluck('id');

        return Inertia::render('tarifas/index', [
            'tarifas' => $tarifas
                ->map(fn (Tarifa $t) => [
                    'id' => $t->id,
                    'tipo' => $t->tipo,
                    'nombre' => $t->nombre,
                    'lugar' => $t->empresa_id ? OperacionLinea::clave($t->empresa_id, $t->sede_id, $t->sucursal_id) : '',
                    'lugarNombre' => $this->nombreLugar($t),
                    'ciudad' => $t->ciudad,
                    'desde' => $t->desde->toDateString(),
                    'estado' => $t->desde->toDateString() > $hoy ? 'programada' : ($vigentes->contains($t->id) ? 'vigente' : 'anterior'),
                    'turnos' => $turnos[$t->id] ?? 0,
                    ...$t->only([...Tarifa::VALORES, ...Tarifa::PORCENTAJES, ...Tarifa::DE_PAGO, 'minutos_turno', 'recargo_en_extra', 'recargo_madrugada', 'turno_proporcional']),
                    'noche_desde' => substr($t->noche_desde, 0, 5),
                    'noche_hasta' => substr($t->noche_hasta, 0, 5),
                ])
                ->sortBy([['tipo', 'asc'], ['lugarNombre', 'asc'], ['desde', 'desc']])->values(),
            'tipos' => $this->tipos($request),
            'lugares' => Lugares::para(Alcance::todo())->map(fn (array $l) => ['clave' => $l['clave'], 'nombre' => $l['nombre'], 'detalle' => $l['detalle'], 'ciudad' => $l['ciudad']]),
            'ciudades' => Sucursal::whereNotNull('ciudad')->where('ciudad', '!=', '')->distinct()->orderBy('ciudad')->pluck('ciudad'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $tarifa = Tarifa::create([...$this->validar($request), 'creada_por' => $request->user()->id]);

        return back()->with('success', "Tarifa creada: {$tarifa->nombre}, desde el {$tarifa->desde->format('d/m/Y')}.");
    }

    public function update(Request $request, Tarifa $tarifa): RedirectResponse
    {
        abort_unless(in_array($tarifa->tipo, $this->tipos($request), true), 404);
        $datos = $this->validar($request, $tarifa);
        DB::transaction(function () use ($tarifa, $datos) {
            $antes = $tarifa->attributesToArray();
            $tarifa->update($datos);
            // Como queda en la base: "19:00" y "19:00:00" son la misma hora
            $cambios = collect($tarifa->fresh()->attributesToArray())->except('updated_at')
                ->filter(fn ($v, string $k) => $v !== ($antes[$k] ?? null))
                ->map(fn ($v, string $k) => ['antes' => $antes[$k] ?? null, 'despues' => $v]);
            if ($cambios->isNotEmpty()) {
                Bitacora::registrar('editada', $tarifa, ['nombre' => $tarifa->nombre, ...$cambios->except('nombre')->all()]);
            }
        });

        return back()->with('success', "Cambios guardados en la tarifa {$tarifa->nombre}.");
    }

    /** Solo si ningún turno se liquida con ella: si no, esos turnos cambiarían de precio o quedarían sin él. */
    public function destroy(Request $request, Tarifa $tarifa): RedirectResponse
    {
        abort_unless(in_array($tarifa->tipo, $this->tipos($request), true), 404);
        $turnos = $this->turnosPorTarifa()[$tarifa->id] ?? 0;
        if ($turnos > 0) {
            return back()->with('error', "No se puede eliminar la tarifa {$tarifa->nombre}: ".($turnos === 1 ? 'un turno se calcula' : "{$turnos} turnos se calculan").' con ella.');
        }

        return $this->eliminarRegistro($tarifa, "la tarifa {$tarifa->nombre}", null, ['tarifa' => $tarifa->attributesToArray()]);
    }

    /**
     * Las de pago dicen cuánto gana la gente: solo son de quien ve los desprendibles.
     *
     * @return list<string>
     */
    private function tipos(Request $request): array
    {
        return $request->user()->puede('desprendibles.ver') ? [Tarifa::COBRO, Tarifa::PAGO] : [Tarifa::COBRO];
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?Tarifa $tarifa = null): array
    {
        $request->merge([
            'nombre' => trim((string) $request->input('nombre')),
            'lugar' => $request->input('lugar') ?: null,
            'ciudad' => trim((string) $request->input('ciudad')) ?: null,
        ]);
        $suLugar = $tarifa?->empresa_id ? OperacionLinea::clave($tarifa->empresa_id, $tarifa->sede_id, $tarifa->sucursal_id) : null;
        $pesos = ['required', 'numeric', 'min:0', 'max:99999999'];
        $turno = ['required', 'numeric', 'min:1000', 'max:99999999'];

        $datos = $request->validate([
            'tipo' => ['required', Rule::in($this->tipos($request))],
            'nombre' => ['required', 'string', 'max:120'],
            'lugar' => ['nullable', Rule::in([...Lugares::para(Alcance::todo())->pluck('clave'), $suLugar])],
            'ciudad' => ['nullable', 'string', 'max:80'],
            'desde' => ['required', 'date_format:Y-m-d'],
            ...array_fill_keys(Tarifa::VALORES, $pesos),
            'turno' => $turno,
            'turno_dominical' => $turno,
            ...array_fill_keys(Tarifa::PORCENTAJES, ['required', 'numeric', 'min:0', 'max:100']),
            'minutos_turno' => ['required', 'integer', 'min:60', 'max:1439'],
            'noche_desde' => ['required', 'date_format:H:i', 'after:12:00'],
            'noche_hasta' => ['required', 'date_format:H:i', 'before:12:00'],
            'recargo_en_extra' => ['required', 'boolean'],
            'recargo_madrugada' => ['required', 'boolean'],
            'turno_proporcional' => ['required_if:tipo,pago', 'boolean'],
            'auxilio_mes' => ['required_if:tipo,pago', 'numeric', 'min:0', 'max:99999999'],
            'salud_pension' => ['required_if:tipo,pago', 'numeric', 'min:0', 'max:100'],
        ], [
            'nombre.required' => 'Escribe un nombre para reconocerla.',
            'lugar.in' => 'Elige un lugar de la lista.',
            'desde.required' => 'Elige desde qué día rige.',
            'required' => 'Escribe este valor (0 si no aplica).',
            'required_if' => 'Escribe este valor (0 si no aplica).',
            'numeric' => 'Escribe solo el número.',
            'turno.min' => 'Revisa el valor: es menor que $1.000.',
            'turno_dominical.min' => 'Revisa el valor: es menor que $1.000.',
            'min' => 'El valor es muy bajo.',
            'max' => 'El valor es muy alto.',
            'minutos_turno.*' => 'Escribe la duración en horas y minutos, desde 1:00 (p. ej. 7:00).',
            'noche_desde.*' => 'Escribe una hora de la tarde o la noche (p. ej. 19:00).',
            'noche_hasta.*' => 'Escribe una hora de la madrugada o la mañana (p. ej. 6:00).',
        ]);

        $lugar = $datos['lugar'] ? Lugares::columnas($datos['lugar']) : ['empresa_id' => null, 'sede_id' => null, 'sucursal_id' => null];
        $datos = [...collect($datos)->except('lugar')->all(), ...$lugar];
        if ($lugar['sucursal_id']) {
            $datos['ciudad'] = null; // la sucursal ya está en una ciudad
        }
        // Cada tipo tiene lo suyo
        $datos = [...$datos, ...($datos['tipo'] === Tarifa::PAGO
            ? array_fill_keys(Tarifa::PORCENTAJES, 0)
            : ['turno_proporcional' => false, ...array_fill_keys(Tarifa::DE_PAGO, 0)])];

        $repetida = Tarifa::where(collect($datos)->only(['tipo', 'empresa_id', 'sede_id', 'sucursal_id', 'ciudad'])->all())
            ->whereDate('desde', $datos['desde'])
            ->when($tarifa, fn ($q) => $q->whereKeyNot($tarifa->id))
            ->first();
        if ($repetida) {
            throw ValidationException::withMessages(['desde' => "Ya hay una tarifa de este lugar que empieza ese día: {$repetida->nombre}."]);
        }

        return $datos;
    }

    /**
     * Cuántos turnos se liquidan con cada tarifa.
     *
     * @return array<int, int>
     */
    private function turnosPorTarifa(): array
    {
        $grupos = TurnoTrabajado::with('sucursal:id,ciudad,deleted_at')
            ->selectRaw('fecha, empresa_id, sede_id, sucursal_id, count(*) as turnos')
            ->groupBy('fecha', 'empresa_id', 'sede_id', 'sucursal_id')->get();
        $cuenta = [];
        foreach ([Tarifa::COBRO, Tarifa::PAGO] as $tipo) {
            $tarifario = new Tarifario($tipo);
            foreach ($grupos as $grupo) {
                if ($tarifa = $tarifario->de($grupo)) {
                    $cuenta[$tarifa->id] = ($cuenta[$tarifa->id] ?? 0) + (int) $grupo->turnos;
                }
            }
        }

        return $cuenta;
    }

    private function claveLugar(Tarifa $t): string
    {
        return implode('|', [$t->tipo, $t->empresa_id, $t->sede_id, $t->sucursal_id, $t->ciudad]);
    }

    private function nombreLugar(Tarifa $t): string
    {
        $lugar = collect([$t->empresa?->nombre, $t->sede?->nombre, $t->sucursal?->nombre])->filter()->implode(' · ');

        return collect([$lugar ?: 'General: todas las empresas', $t->ciudad ? "solo {$t->ciudad}" : null])->filter()->implode(', ');
    }
}
