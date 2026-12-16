<?php

namespace App\Http\Requests\Admin;

use App\Models\Asignacion;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * Crear, editar o trasladar una asignación: a qué empresa (o a toda la línea), sede y sucursal va la persona, con qué
 * cargo y función, qué líneas hace allí y por cuánto tiempo. Solo dentro de lo que ve quien asigna, y nunca a sí mismo
 * (salvo quien lo ve todo).
 *
 * Lo que ya pasó no se reescribe: una asignación que ya empezó no cambia de lugar (se traslada: termina la víspera y
 * empieza otra en el lugar nuevo) y corregir su inicio pide el motivo, que queda en la bitácora. Las líneas que quien
 * edita no gestiona siguen como estaban, y con ellas lo que la asignación comparte (lugar, periodo, cargo y función).
 */
class AsignacionRequest extends FormRequest
{
    /** Lo que se pide al cambiar lo que ya pasó: el motivo queda en la bitácora. */
    private const PIDE_MOTIVO = 'Cuenta por qué cambias lo que ya pasó: queda en el historial de la asignación.';

    public function authorize(): bool
    {
        $yo = $this->user();
        $asignacion = $this->actual();
        if (! $yo?->puede($asignacion ? 'asignaciones.editar' : 'asignaciones.crear')) {
            return false;
        }

        // Al editar, la asignación de hoy también debe estar dentro de lo que ve
        return ! $asignacion || ($yo->cubreA($asignacion->usuario) && $yo->veAsignacion($asignacion->loadMissing('lineas')));
    }

    protected function prepareForValidation(): void
    {
        $actual = $this->actual();
        $this->merge([
            'empresa_id' => $this->input('empresa_id') ?: null,
            'sede_id' => $this->input('sede_id') ?: null,
            'sucursal_id' => $this->input('sucursal_id') ?: null,
            'duracion_cantidad' => $this->input('duracion_cantidad') ?: null,
            'fecha_fin' => $this->input('fecha_fin') ?: null,
            'lineas' => $this->input('lineas') ?? [],
            // Sin escribirlo, el de la persona. Si el formulario no lo envía (uno de antes de existir), queda como estaba
            // o, en una nueva, la función que le corresponde (ver gestionaPorDefecto)
            'cargo' => $this->has('cargo') ? (Str::squish((string) $this->input('cargo')) ?: null) : $actual?->cargo,
            'gestiona' => $this->has('gestiona') ? $this->boolean('gestiona') : ($actual?->gestionaAqui() ?? $this->gestionaPorDefecto()),
            'trasladar' => $actual !== null && $this->boolean('trasladar'),
            'motivo' => Str::squish((string) $this->input('motivo')) ?: null,
        ]);
    }

    /**
     * La función de una asignación nueva cuando el formulario no la envía: gestiona según su rol, salvo que la persona
     * trabaje también donde quien asigna no gestiona o que la haya sumado por su cédula (User::gestionaAlAsignarla).
     * Sin persona válida no importa: la validación la rechaza.
     */
    private function gestionaPorDefecto(): bool
    {
        $persona = User::find($this->integer('usuario_id'));

        return $persona === null || $this->user() === null || $persona->gestionaAlAsignarla($this->user());
    }

    public function rules(): array
    {
        // Al trasladar, el periodo es el que ya tenía: empieza en la fecha del traslado y termina cuando terminaba
        $periodo = fn (array $reglas) => $this->esTraslado() ? ['exclude'] : $reglas;

        return [
            'usuario_id' => [$this->actual() ? 'prohibited' : 'required', 'integer', Rule::exists('users', 'id')],
            'empresa_id' => ['nullable', 'integer', Rule::exists('empresas', 'id')->whereNull('deleted_at')],
            'sede_id' => ['nullable', 'integer', Rule::exists('sedes', 'id')->whereNull('deleted_at')],
            'sucursal_id' => ['nullable', 'integer', Rule::exists('sucursales', 'id')->whereNull('deleted_at')],
            'cargo' => ['nullable', 'string', 'max:120'],
            'gestiona' => ['boolean'],
            'lineas' => ['required', 'array', 'min:1'],
            'lineas.*' => ['integer', 'distinct', Rule::exists('lineas_servicio', 'id')],
            'fecha_inicio' => $periodo(['required', 'date']),
            'duracion' => $periodo(['required', Rule::in(array_keys(Asignacion::DURACIONES))]),
            'duracion_cantidad' => $periodo(['nullable', 'required_if:duracion,dias,semanas,meses', 'integer', 'min:1', 'max:999']),
            'fecha_fin' => $periodo(['nullable', 'required_if:duracion,fechas', 'date', 'after_or_equal:fecha_inicio']),
            'trasladar' => ['boolean'],
            'traslado_desde' => $this->esTraslado() ? ['required', 'date'] : ['exclude'],
            'motivo' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $yo = $this->user();
            $actual = $this->actual();
            $persona = $this->persona();
            [$empresaId, $sedeId, $sucursalId] = $this->lugar();
            $lineas = $this->lineas();

            if (! $actual && ! $persona->activo) {
                $validator->errors()->add('usuario_id', 'Esta persona está inactiva: actívala antes de asignarla.');
            }
            // Nadie se asigna a sí mismo (podría darse más de lo que su rol le deja ver), salvo quien ya lo ve todo
            if ($persona->is($yo) && ! $yo->sinLimites()) {
                $validator->errors()->add('usuario_id', 'No puedes cambiar tus propias asignaciones: pídeselo a otra persona.');
            } elseif (! $yo->cubreA($persona) && ! $this->vinculada()) {
                $validator->errors()->add('usuario_id', 'Esta persona tiene más acceso que tu rol o está fuera de lo que ves: no puedes asignarla.');
            }

            // Empresa, sede y sucursal en cascada; una empresa, sede o sucursal inactiva no recibe asignaciones nuevas
            // (una que ya la tenía la conserva; al trasladar, el lugar es nuevo)
            $conserva = fn (string $campo, ?int $id) => $actual && ! $this->esTraslado() && $id === $actual->{$campo};
            $empresa = $empresaId ? Empresa::with('lineas:id,nombre')->find($empresaId) : null;
            if ($empresa && ! $empresa->activo && ! $conserva('empresa_id', $empresaId)) {
                $validator->errors()->add('empresa_id', 'Esta empresa está inactiva: actívala antes de asignarle personas.');
            }
            if ($sedeId) {
                $sede = Sede::find($sedeId, ['id', 'empresa_id', 'activo']);
                if ($sede->empresa_id !== $empresaId) {
                    $validator->errors()->add('sede_id', 'Esta sede no pertenece a la empresa elegida.');
                } elseif (! $sede->activo && ! $conserva('sede_id', $sedeId)) {
                    $validator->errors()->add('sede_id', 'Esta sede está inactiva: actívala antes de asignarle personas.');
                }
            }
            if ($sucursalId) {
                $sucursal = Sucursal::find($sucursalId, ['id', 'sede_id', 'activo']);
                if ($sucursal->sede_id !== $sedeId) {
                    $validator->errors()->add('sucursal_id', match (true) {
                        $sedeId !== null => 'Esta sucursal no pertenece a la sede elegida.',
                        $sucursal->sede_id !== null => 'Elige primero la sede de esta sucursal.',
                        default => 'Esta sucursal es propia de Justo a Tiempo: solo se asigna sin empresa.',
                    });
                } elseif ($sucursal->sede_id === null && $empresaId) {
                    $validator->errors()->add('sucursal_id', 'Esta sucursal es propia de Justo a Tiempo: solo se asigna sin empresa.');
                } elseif (! $sucursal->activo && ! $conserva('sucursal_id', $sucursalId)) {
                    $validator->errors()->add('sucursal_id', 'Esta sucursal está inactiva: actívala antes de asignarle personas.');
                }
            }

            if ($lineas === []) {
                // Solo envió líneas que no gestiona: esas siguen solas, sin que las quite ni las cambie
                $validator->errors()->add('lineas', 'Elige al menos una de tus líneas de servicio. Para quitarle todas las tuyas, termina la asignación: '.$this->nombresAjenas().' sigue como está.');
            }

            // Cualquier línea activa se puede asignar: si la empresa aún no la recibe, se le agrega al guardar (ver el
            // controlador). Una inactiva solo se conserva en la asignación que ya la tenía.
            $inactivas = LineaServicio::whereIn('id', $lineas)->where('activa', false)
                ->when($actual, fn ($q) => $q->whereNotIn('id', $actual->lineas()->pluck('lineas_servicio.id')))
                ->pluck('nombre');
            if ($inactivas->isNotEmpty()) {
                $validator->errors()->add('lineas', '«'.$inactivas->implode('», «').($inactivas->count() === 1 ? '» está inactiva: actívala en Líneas de servicio antes de asignarla.' : '» están inactivas: actívalas en Líneas de servicio antes de asignarlas.'));
            }

            // Solo dentro de lo que ve quien asigna, en sus propias líneas. Eso mismo garantiza que solo marca "gestiona"
            // quien puede dar ese alcance: el lugar es suyo y la persona tiene, como mucho, los permisos de su rol
            if ($validator->errors()->isEmpty() && ($fuera = $yo->motivoFueraDeAlcance($empresaId, $sedeId, $sucursalId, $lineas))) {
                $validator->errors()->add(...$fuera);
            }

            if ($actual && $validator->errors()->isEmpty()) {
                $this->esTraslado() ? $this->validarTraslado($validator, $actual) : $this->validarEdicion($validator, $actual);
            }

            // Sin dos asignaciones al mismo lugar y la misma línea en fechas que se cruzan
            if ($validator->errors()->isEmpty() && ($repetida = $this->repetida())) {
                $validator->errors()->add('lineas', $repetida);
            }
        }];
    }

    /** Al editar: el lugar de una que ya empezó no cambia, y lo que comparte con líneas ajenas tampoco. */
    private function validarEdicion(Validator $validator, Asignacion $actual): void
    {
        $cambios = $this->cambios();
        $lugar = array_values(array_intersect(['empresa_id', 'sede_id', 'sucursal_id'], $cambios));
        $ajenas = $this->nombresAjenas();

        if ($lugar !== [] && $actual->empezada()) {
            $validator->errors()->add($lugar[0], "Esta asignación ya empezó el {$this->fecha($actual->fecha_inicio)}: para cambiarle el lugar, trasládala. Así su historia en {$actual->lugar()} queda como fue.");

            return;
        }

        if ($ajenas !== '') {
            $compartido = [
                'empresa_id' => 'el lugar', 'sede_id' => 'el lugar', 'sucursal_id' => 'el lugar', 'fecha_inicio' => 'el periodo', 'fecha_fin' => 'el periodo',
                'cargo' => 'el cargo', 'gestiona' => 'la función',
            ];
            foreach ($compartido as $campo => $que) {
                if (in_array($campo, $cambios, true)) {
                    $destino = $campo === 'fecha_fin' ? 'duracion' : $campo;
                    $validator->errors()->add($destino, "En este lugar también hace {$ajenas}, que gestiona otra persona: no puedes cambiarle {$que}. Puedes cambiar tus líneas, trasladarla o terminarla.");

                    return;
                }
            }
        }

        // Corregir lo que ya pasó (su inicio, o terminarla en una fecha pasada) se puede, pero con el motivo
        $nuevoFin = $this->fin();
        $reescribe = $actual->empezada()
            && (in_array('fecha_inicio', $cambios, true) || (in_array('fecha_fin', $cambios, true) && $nuevoFin?->lt(today())));
        if ($reescribe && blank($this->input('motivo'))) {
            $validator->errors()->add('motivo', self::PIDE_MOTIVO);
        }
    }

    /**
     * Al trasladar: una que ya empezó y sigue vigente, a otro lugar, desde un día en que ya corría. Desde un día que ya
     * pasó, los días entre esa fecha y hoy pasan a otro lugar: eso reescribe lo que ya pasó y pide el motivo.
     */
    private function validarTraslado(Validator $validator, Asignacion $actual): void
    {
        $desde = $this->inicio();
        if (! $actual->empezada()) {
            $validator->errors()->add('traslado_desde', 'Esta asignación aún no empieza: cámbiale el lugar con Editar.');
        } elseif ($actual->estado() === 'terminada') {
            $validator->errors()->add('traslado_desde', 'Esta asignación ya terminó: crea una nueva en el otro lugar.');
        } elseif ($desde->lte($actual->fecha_inicio)) {
            $validator->errors()->add('traslado_desde', "Debe ser después del {$this->fecha($actual->fecha_inicio)}, cuando empezó en {$actual->lugar()}.");
        } elseif ($actual->fecha_fin && $desde->gt($actual->fecha_fin)) {
            $validator->errors()->add('traslado_desde', "Debe ser hasta el {$this->fecha($actual->fecha_fin)}, cuando termina la asignación.");
        } elseif ($this->lugar() === $actual->lugarIds()) {
            $validator->errors()->add('empresa_id', "Elige el lugar nuevo: hoy ya está en {$actual->lugar()}.");
        } elseif ($desde->lt(today()) && blank($this->input('motivo'))) {
            $validator->errors()->add('motivo', self::PIDE_MOTIVO);
        }
    }

    /** El mensaje si repite otra asignación (mismo lugar, una línea en común y fechas que se cruzan). */
    public function repetida(): ?string
    {
        $persona = $this->persona();
        $igual = $this->cruces()->first(fn (Asignacion $a) => $a->lugarIds() === $this->lugar());
        if (! $igual) {
            return null;
        }
        $linea = $igual->lineas->firstWhere(fn ($l) => in_array($l->id, $this->lineas(), true))?->nombre;

        return "{$persona->name} ya tiene una asignación en {$igual->lugar()} para «{$linea}» en esas fechas: edítala en vez de crear otra.";
    }

    /**
     * Si ya la cubre otra que abarca este lugar (o que este abarca): no es un error, pero se avisa. El lugar de la otra
     * solo se nombra si quien asigna la ve (p. ej. "toda Ditransa" no, para quien gestiona solo una de sus sedes).
     */
    public function anidada(): ?string
    {
        $otra = $this->cruces()->first(fn (Asignacion $a) => $a->lugarIds() !== $this->lugar());
        if (! $otra) {
            return null;
        }
        $linea = $otra->lineas->firstWhere(fn ($l) => in_array($l->id, $this->lineas(), true))?->nombre;
        $abarca = Asignacion::abarca($otra->lugarIds(), $this->lugar());
        $ve = $this->user()->veAsignacion($otra);

        return $abarca
            ? 'Ojo: '.($ve ? "su asignación en {$otra->lugar()}" : 'otra asignación suya')." ya cubre este lugar para «{$linea}». Si termina la nueva, seguirá apareciendo aquí por la otra."
            : 'Ojo: también tiene '.($ve ? "una asignación en {$otra->lugar()}" : 'otra asignación')." para «{$linea}», dentro de este lugar. Al terminar una, seguirá apareciendo allí por la otra.";
    }

    /**
     * Revisa de nuevo que no repita otra, ya con la persona bloqueada (ver el controlador): dos envíos seguidos no
     * crean dos asignaciones iguales.
     */
    public function validarSinRepetir(): void
    {
        $this->cruzadas = null;
        if ($mensaje = $this->repetida()) {
            throw ValidationException::withMessages(['lineas' => $mensaje]);
        }
    }

    /** @var Collection<int, Asignacion>|null */
    private ?Collection $cruzadas = null;

    /** @return Collection<int, Asignacion> Las de la persona que se cruzan con esta (ver Asignacion::cruces). */
    private function cruces(): Collection
    {
        return $this->cruzadas ??= Asignacion::cruces(
            $this->persona()->id,
            $this->lugar(),
            $this->lineas(),
            $this->inicio(),
            $this->fin(),
            $this->actual() ? [$this->actual()->id] : [],
        );
    }

    public function actual(): ?Asignacion
    {
        $asignacion = $this->route('asignacion');

        return $asignacion instanceof Asignacion ? $asignacion : null;
    }

    private ?User $persona = null;

    public function persona(): User
    {
        return $this->persona ??= $this->actual()?->usuario ?? User::findOrFail($this->integer('usuario_id'));
    }

    /**
     * Si es una asignación nueva para alguien que quien asigna no ve, pero encontró por su cédula en esta sesión (ver
     * AsignacionController::vincular) y puede sumar a su operación. Solo crearla: el lugar y las líneas pasan por las
     * mismas reglas (solo en lo que él ve); editar o terminar lo que la persona tiene en otra parte sigue sin poderse.
     */
    public function vinculada(): bool
    {
        $persona = $this->persona();

        return ! $this->actual()
            && in_array($persona->id, (array) $this->session()->get('asignaciones.vinculables', []), true)
            && $this->user()->puedeVincular($persona);
    }

    /** Si traslada una asignación que ya empezó a otro lugar (termina la víspera y empieza otra allí). */
    public function esTraslado(): bool
    {
        return $this->actual() !== null && $this->boolean('trasladar');
    }

    /** @return array{0: int|null, 1: int|null, 2: int|null} [empresa, sede, sucursal] elegidos */
    public function lugar(): array
    {
        return [$this->integer('empresa_id') ?: null, $this->integer('sede_id') ?: null, $this->integer('sucursal_id') ?: null];
    }

    /** @return list<int> Las líneas elegidas que gestiona quien edita (las ajenas no las cambia). */
    public function lineas(): array
    {
        $elegidas = array_values(array_unique(array_map('intval', (array) $this->input('lineas', []))));

        return array_values(array_diff($elegidas, $this->ajenas()));
    }

    /** @var list<int>|null */
    private ?array $ajenas = null;

    /** @return list<int> Las líneas de la asignación que quien edita no gestiona: siguen como estaban. */
    public function ajenas(): array
    {
        return $this->ajenas ??= $this->actual()?->lineasFueraDe($this->user())->pluck('id')->all() ?? [];
    }

    /** "«Aseo general»" o "«Aseo general» y «Mantenimiento»" (vacío si no hay líneas ajenas). */
    private function nombresAjenas(): string
    {
        $nombres = $this->actual()?->lineas->whereIn('id', $this->ajenas())->map(fn ($l) => "«{$l->nombre}»")->values() ?? collect();

        return $nombres->count() > 1 ? $nombres->slice(0, -1)->implode(', ').' y '.$nombres->last() : (string) $nombres->first();
    }

    public function inicio(): Carbon
    {
        return Carbon::parse($this->input($this->esTraslado() ? 'traslado_desde' : 'fecha_inicio'))->startOfDay();
    }

    /** La fecha de fin según la duración elegida (null: indefinida). Al trasladar, la que ya tenía. */
    public function fin(): ?Carbon
    {
        if ($this->esTraslado()) {
            return $this->actual()->fecha_fin?->copy();
        }

        return Asignacion::calcularFin(
            $this->inicio(),
            (string) $this->input('duracion'),
            $this->integer('duracion_cantidad') ?: null,
            $this->input('fecha_fin') ? Carbon::parse($this->input('fecha_fin'))->startOfDay() : null,
        );
    }

    /** @return array<string, mixed> */
    public function datos(): array
    {
        [$empresaId, $sedeId, $sucursalId] = $this->lugar();
        $fin = $this->fin();
        $duracion = $this->esTraslado() ? ($fin ? 'fechas' : 'indefinida') : (string) $this->input('duracion');

        return [
            'empresa_id' => $empresaId,
            'sede_id' => $sedeId,
            'sucursal_id' => $sucursalId,
            'cargo' => $this->input('cargo'),
            'gestiona' => (bool) $this->input('gestiona'),
            'fecha_inicio' => $this->inicio()->toDateString(),
            'fecha_fin' => $fin?->toDateString(),
            'duracion' => $duracion,
            'duracion_cantidad' => in_array($duracion, ['dias', 'semanas', 'meses'], true) ? $this->integer('duracion_cantidad') : null,
        ];
    }

    /** @return list<string> Lo que cambia respecto de la asignación actual (claves de datos(); el periodo, por sus fechas). */
    public function cambios(): array
    {
        $actual = $this->actual();
        if (! $actual) {
            return [];
        }

        $antes = [
            'empresa_id' => $actual->empresa_id,
            'sede_id' => $actual->sede_id,
            'sucursal_id' => $actual->sucursal_id,
            'cargo' => $actual->cargo,
            'gestiona' => $actual->gestionaAqui(),
            'fecha_inicio' => $actual->fecha_inicio->toDateString(),
            'fecha_fin' => $actual->fecha_fin?->toDateString(),
        ];

        return array_keys(array_filter($antes, fn ($valor, $campo) => $this->datos()[$campo] !== $valor, ARRAY_FILTER_USE_BOTH));
    }

    private function fecha(Carbon $fecha): string
    {
        return $fecha->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }

    public function messages(): array
    {
        return [
            'usuario_id.required' => 'Elige a la persona.',
            'lineas.required' => 'Elige al menos una línea de servicio: lo que hará allí.',
            'lineas.min' => 'Elige al menos una línea de servicio: lo que hará allí.',
            'fecha_inicio.required' => 'Elige desde cuándo.',
            'duracion_cantidad.required_if' => 'Escribe cuántos.',
            'duracion_cantidad.min' => 'Debe ser al menos 1.',
            'duracion_cantidad.max' => 'Como máximo 999.',
            'fecha_fin.required_if' => 'Elige hasta cuándo.',
            'fecha_fin.after_or_equal' => 'La fecha de fin no puede ser antes de la de inicio.',
            'empresa_id.exists' => 'Elige una empresa de la lista.',
            'traslado_desde.required' => 'Elige desde cuándo trabaja en el lugar nuevo.',
            'cargo.max' => 'Escribe el cargo en máximo 120 caracteres.',
            'motivo.max' => 'Cuéntalo en máximo 200 caracteres.',
        ];
    }

    public function attributes(): array
    {
        return [
            'usuario_id' => 'la persona', 'empresa_id' => 'la empresa', 'sede_id' => 'la sede', 'sucursal_id' => 'la sucursal', 'lineas' => 'las líneas',
            'fecha_inicio' => 'la fecha de inicio', 'fecha_fin' => 'la fecha de fin', 'duracion' => 'la duración', 'duracion_cantidad' => 'la cantidad',
            'cargo' => 'el cargo', 'gestiona' => 'la función', 'traslado_desde' => 'la fecha del traslado', 'motivo' => 'el motivo',
        ];
    }
}
