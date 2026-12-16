<?php

namespace App\Services;

use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Drivin\MapeoColumnas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use RuntimeException;

/**
 * Importa el Excel del personal (como "AUXILIARES ACTIVOS.xlsx": cédula, nombres, apellidos, cargo, operación, ciudad,
 * teléfono, correo, nacimiento, ingreso, RH, EPS y ARL) a Usuarios: cada persona queda con su carnet (y, si se elige, entra con su
 * cédula) y, si la operación corresponde a una empresa, asignada a ella con sus líneas.
 *
 * Quien ya existe (por cédula) no se reemplaza ni se duplica: solo se le completan los datos que le falten, si quien
 * importa puede editarla, y si el archivo la pone en otra empresa, se le agrega esa asignación (una misma persona puede
 * estar en varias). Si trabaja en otra operación que quien importa no ve, solo se le agrega la asignación en la suya
 * (donde solo trabaja: darle la gestión es una decisión aparte), sin mostrar su nombre ni tocar sus datos. Si se había
 * eliminado, vuelve esa misma persona con su historia, sin perder lo que el archivo no trae.
 *
 * El archivo puede traer además la sede, la sucursal y la línea de cada persona; sin ellas queda en toda la empresa,
 * con las líneas de la empresa que gestiona quien importa. Una línea que no existe o que la empresa no recibe la deja
 * sin asignación.
 */
class ImportadorPersonal
{
    private const FILAS_BUSQUEDA_ENCABEZADO = 15;

    /** campo => alias normalizados de su encabezado (exacto, o el encabezado empieza por el alias). */
    private const COLUMNAS = [
        'cedula' => ['cedula', 'numero de cedula', 'no de cedula', 'n de cedula', 'cedula de ciudadania', 'documento', 'numero de documento', 'no documento', 'identificacion', 'cc'],
        'primer_nombre' => ['primer nombre'],
        'segundo_nombre' => ['segundo nombre'],
        'nombre_completo' => ['nombre completo', 'nombres y apellidos', 'nombre y apellidos', 'apellidos y nombres'],
        'nombres' => ['nombres', 'nombre'],
        'primer_apellido' => ['primer apellido'],
        'segundo_apellido' => ['segundo apellido'],
        'apellidos' => ['apellidos'],
        'cargo' => ['cargo'],
        'operacion' => ['operacion', 'empresa', 'cliente'],
        // Dónde dentro de la empresa y qué línea hace (opcionales)
        'sede' => ['sede'],
        'sucursal' => ['sucursal'],
        'linea' => ['linea', 'linea de servicio', 'servicio'],
        'ciudad' => ['ciudad', 'municipio'],
        'telefono' => ['telefono', 'celular', 'movil', 'numero de telefono', 'numero de celular'],
        'email' => ['correo', 'correo electronico', 'email', 'e mail'],
        'fecha_nacimiento' => ['fecha nacimiento', 'fecha de nacimiento'],
        'fecha_ingreso' => ['fecha de ingreso', 'fecha ingreso'],
        // Van en el carnet
        'rh' => ['rh', 'grupo sanguineo', 'grupo sanguineo y rh', 'grupo sanguineo rh', 'tipo de sangre', 'gs rh', 'g s rh', 'gs y rh', 'g s y rh'],
        'eps' => ['eps', 'entidad promotora de salud'],
        'arl_entidad' => ['arl', 'administradora de riesgos laborales'],
    ];

    /** Palabras frecuentes en los cargos que el Excel trae sin tilde. */
    private const TILDES = [
        'logistico' => 'logístico', 'logistica' => 'logística', 'operacion' => 'operación', 'tecnico' => 'técnico',
        'mecanico' => 'mecánico', 'electrico' => 'eléctrico', 'jardin' => 'jardín', 'produccion' => 'producción',
        'vehiculo' => 'vehículo',
    ];

    /** Lo que se escribe cuando no hay dato. */
    private const VACIOS = ['', '-', '.', 'na', 'n a', 'no tiene', 'no aplica', 'ninguno', 'sin correo', 'sin dato'];

    /**
     * @return array{columnas: array<string, int>, filas: list<array{fila: int, datos: array<string, mixed>}>}
     */
    public function leer(string $ruta): array
    {
        try {
            $lector = IOFactory::createReaderForFile($ruta);
        } catch (\Throwable) {
            throw new RuntimeException('No se reconoce el formato del archivo. Usa un Excel (.xlsx o .xls) o un CSV.');
        }
        if ($lector instanceof Csv) {
            // La muestra se corta en un carácter completo: si no, una "Ñ" partida haría creer que no es UTF-8
            $muestra = preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', (string) file_get_contents($ruta, false, null, 0, 4096));
            $lector->setInputEncoding(mb_check_encoding($muestra, 'UTF-8') ? 'UTF-8' : 'Windows-1252');
            $lector->setDelimiter(substr_count($muestra, ';') > substr_count($muestra, ',') ? ';' : ',');
        } else {
            $lector->setReadDataOnly(true);
        }

        try {
            $datos = $lector->load($ruta)->getActiveSheet()->toArray(null, true, false, false);
        } catch (\Throwable) {
            throw new RuntimeException('El archivo está dañado o protegido y no se pudo leer.');
        }

        // La fila de encabezados es la primera que trae la cédula y algún nombre
        foreach (array_slice($datos, 0, self::FILAS_BUSQUEDA_ENCABEZADO, true) as $i => $fila) {
            $columnas = $this->columnas($fila);
            if (isset($columnas['cedula']) && (isset($columnas['primer_nombre']) || isset($columnas['nombres']) || isset($columnas['nombre_completo']))) {
                $filas = [];
                foreach (array_slice($datos, $i + 1, null, true) as $j => $valores) {
                    $registro = array_map(fn (int $c) => $valores[$c] ?? null, $columnas);
                    if (collect($registro)->filter(fn ($v) => ! $this->vacio($v))->isNotEmpty()) {
                        $filas[] = ['fila' => $j + 1, 'datos' => $registro];
                    }
                }

                return ['columnas' => $columnas, 'filas' => $filas];
            }
        }

        throw new RuntimeException('No se encontró la fila de encabezados: el archivo debe tener columnas como CÉDULA, PRIMER NOMBRE (o NOMBRES) y PRIMER APELLIDO.');
    }

    /**
     * Qué pasará con cada fila, sin escribir nada.
     *
     * @param  array{columnas: array<string, int>, filas: list<array{fila: int, datos: array<string, mixed>}>}  $lectura
     * @param  array<string, int|null>  $empresasElegidas  "operación" (normalizada) => empresa (o null: sin asignación)
     * @return array{filas: list<array<string, mixed>>, operaciones: list<array{clave: string, valor: string, empresaId: int|null, sugerida: bool, personas: int}>, resumen: array<string, int>}
     */
    public function analizar(array $lectura, User $quien, array $empresasElegidas = []): array
    {
        $cedulas = collect($lectura['filas'])->map(fn ($f) => $this->cedula($f['datos']['cedula'] ?? null))->filter()->values();
        $existentes = User::whereIn('cedula', $cedulas)
            // Lo que se mira de cada una: su rol, sus asignaciones actuales y (para ver si quien importa la alcanza) sus líneas
            ->with(['rolUsuario', ...User::CON_ACTUALES])
            ->get()->keyBy('cedula');
        // Quien se eliminó y vuelve: la última persona eliminada con esa cédula
        $eliminadas = User::onlyTrashed()->whereIn('cedula', $cedulas)->orderByDesc('deleted_at')->get()->unique('cedula')->keyBy('cedula');
        $asignables = $this->empresasAsignables($quien);
        // Correo (en minúsculas) => cédula de su dueño (null si no tiene)
        $correosTomados = User::whereNotNull('email')->get(['email', 'cedula'])->mapWithKeys(fn (User $u) => [mb_strtolower($u->email) => $u->cedula]);
        $empresas = Empresa::where('activo', true)
            ->with(['lineas:id,nombre,slug', 'sedes' => fn ($q) => $q->where('activo', true)->with(['sucursales' => fn ($s) => $s->where('activo', true)])])
            ->get(['id', 'nombre']);
        $catalogo = LineaServicio::where('activa', true)->get(['id', 'slug', 'nombre']);
        $puedeEditar = $quien->puede('usuarios.editar');

        $operaciones = [];
        $vistas = [];
        $correosArchivo = [];
        $filas = [];
        foreach ($lectura['filas'] as ['fila' => $numero, 'datos' => $d]) {
            $errores = [];
            $avisos = [];

            $cedula = $this->cedula($d['cedula'] ?? null);
            if (! $cedula) {
                $errores[] = 'Sin cédula válida (solo números, entre 5 y 12).';
            } elseif (isset($vistas[$cedula])) {
                $errores[] = "Cédula repetida: ya está en la fila {$vistas[$cedula]}.";
            } else {
                $vistas[$cedula] = $numero;
            }

            [$nombres, $primerApellido, $segundoApellido] = $this->nombre($d);
            if (! $nombres) {
                $errores[] = 'Sin nombre.';
            }
            if (! $primerApellido) {
                $errores[] = 'Sin primer apellido.';
            }

            $email = $this->texto($d['email'] ?? null);
            $email = $email !== null ? mb_strtolower($email) : null;
            if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $avisos[] = "El correo «{$email}» no es válido: se omite.";
                $email = null;
            } elseif ($email !== null && (($correosTomados->has($email) && $correosTomados[$email] !== $cedula)
                || (isset($correosArchivo[$email]) && $correosArchivo[$email] !== $cedula))) {
                $avisos[] = "El correo {$email} ya es de otra persona: se omite.";
                $email = null;
            } elseif ($email !== null) {
                $correosArchivo[$email] = $cedula;
            }

            $nacimiento = $this->fecha($d['fecha_nacimiento'] ?? null, 'nacimiento', $avisos);
            if ($nacimiento && $nacimiento->gt(today()->subYears(14))) {
                $avisos[] = 'La fecha de nacimiento no es válida (menos de 14 años): se omite.';
                $nacimiento = null;
            }
            $ingreso = $this->fecha($d['fecha_ingreso'] ?? null, 'ingreso', $avisos);
            if ($ingreso && $ingreso->gt(today()->addMonth())) {
                $avisos[] = 'La fecha de ingreso está muy adelante: se omite.';
                $ingreso = null;
            }

            $telefono = $this->telefono($d['telefono'] ?? null, $avisos);
            $rh = $this->rh($d['rh'] ?? null, $avisos);

            $operacion = $this->texto($d['operacion'] ?? null);
            $empresaId = null;
            if ($operacion !== null) {
                $clave = MapeoColumnas::normalizar($operacion);
                $operaciones[$clave] ??= ['valor' => $operacion, 'sugerida' => $this->empresaParecida($operacion, $empresas), 'personas' => 0];
                $operaciones[$clave]['personas']++;
                $empresaId = array_key_exists($clave, $empresasElegidas) ? $empresasElegidas[$clave] : $operaciones[$clave]['sugerida'];
            }

            $datos = [
                'cedula' => $cedula,
                'nombres' => $nombres,
                'primer_apellido' => $primerApellido,
                'segundo_apellido' => $segundoApellido,
                'cargo' => $this->cargo($d['cargo'] ?? null),
                'ciudad' => ($c = $this->texto($d['ciudad'] ?? null)) ? $this->titulo($c) : null,
                'telefono' => $telefono,
                'email' => $email,
                'fecha_nacimiento' => $nacimiento?->toDateString(),
                'fecha_ingreso' => $ingreso?->toDateString(),
                'rh' => $rh,
                'eps' => $this->entidad($d['eps'] ?? null),
                'arl_entidad' => $this->entidad($d['arl_entidad'] ?? null),
            ];

            // Dónde queda y con qué líneas: las de la empresa (o la del archivo) que gestiona quien importa en ese lugar
            $empresa = $empresaId ? $empresas->firstWhere('id', $empresaId) : null;
            [$sedeId, $sucursalId] = $empresa ? $this->lugar($empresa, $d, $avisos) : [null, null];
            $candidatas = $empresa && in_array($empresa->id, $asignables, true) ? $this->lineas($empresa, $d['linea'] ?? null, $catalogo, $avisos) : [];
            $lineas = array_values(array_filter($candidatas, fn (int $l) => $quien->motivoFueraDeAlcance($empresa->id, $sedeId, $sucursalId, [$l]) === null));
            if ($candidatas !== [] && $lineas === []) {
                $avisos[] = 'No gestionas ese lugar de '.$empresa->nombre.': queda sin asignación (escribe su sede en el archivo o asígnala después en Asignaciones).';
            }
            $lugar = $empresa ? $this->nombreLugar($empresa, $sedeId, $sucursalId) : null;

            $persona = $cedula ? ($existentes[$cedula] ?? null) : null;
            $vincular = false;
            // Alguien que quien importa no puede editar: ni su nombre se muestra. Si trabaja en otra operación y puede
            // sumarla a la suya (como al buscarla por su cédula en Asignaciones), solo se le agrega esa asignación
            if ($persona && ! $quien->cubreA($persona)) {
                // Como al buscarla por su cédula: solo quien puede crear asignaciones suma a alguien de otra operación
                $puedeSumarla = $errores === [] && $quien->puede('asignaciones.crear') && $quien->puedeVincular($persona);
                $vincular = $puedeSumarla && $lineas !== [];
                if ($puedeSumarla && ! User::mismoApellido($persona->primer_apellido, $primerApellido)) {
                    $errores[] = 'Esta cédula ya está registrada con otro nombre: revisa la cédula.';
                    $vincular = false;
                } elseif ($puedeSumarla && ! $vincular) {
                    // Se podría sumar a su operación, pero el archivo no deja dónde (los avisos dicen por qué)
                    $errores[] = 'Ya está registrada en otra operación, pero no hay una línea o un lugar tuyo donde asignarla: revisa la LÍNEA o la sede del archivo.';
                } elseif (! $vincular) {
                    $errores[] = 'Esta cédula ya está registrada en una persona que no puedes editar.';
                }
                $ajena = true;
            }
            $completa = $persona && ! isset($ajena) ? $this->completar($persona, $datos) : [];
            if ($completa !== [] && ! $puedeEditar) {
                $avisos[] = 'Tu rol no edita usuarios: sus datos no se completan.';
                $completa = [];
            }
            // Ya está en Usuarios y el archivo la pone donde aún no trabaja: una asignación más, sin duplicarla. Si
            // trabaja también donde quien importa no gestiona, allí solo trabaja (ver User::gestionaAlAsignarla)
            $asignar = $persona !== null && $errores === [] && $lineas !== [] && ! $this->yaTrabajaAhi($persona, [$empresaId, $sedeId, $sucursalId], $lineas);
            $gestiona = ! $asignar || $persona->gestionaAlAsignarla($quien);
            if ($asignar) {
                $avisos[] = ($vincular
                    ? "Ya está registrada en otra operación: se le agrega la asignación en {$lugar}. Sus datos no se cambian."
                    : "Ya está registrada: se le agrega la asignación en {$lugar}.")
                    .($gestiona ? '' : ' Allí queda en «Solo trabaja aquí» (no gestiona ese lugar): si debe gestionarlo, cámbialo después en Asignaciones.');
            }
            // Reingreso: la cédula es de alguien eliminado y nadie vigente la tiene. Vuelve esa misma persona (con otro
            // apellido, la cédula probablemente está mal escrita: no se une a la historia de otra persona)
            $eliminada = $persona === null && $cedula && $errores === [] ? ($eliminadas[$cedula] ?? null) : null;
            if ($eliminada && ! User::mismoApellido($eliminada->primer_apellido, $primerApellido)) {
                $errores[] = 'Esta cédula fue de otra persona, con otro apellido, que se eliminó: revisa la cédula.';
                $eliminada = null;
            } elseif ($eliminada) {
                $avisos[] = 'Estuvo registrada y se eliminó: vuelve con su historial, sin crear otra persona. Si queda asignada, es desde hoy, no desde su ingreso del archivo.';
            }
            $accion = match (true) {
                $errores !== [] => 'error',
                $persona === null => 'nueva',
                $completa !== [] || $asignar => 'completa',
                default => 'igual',
            };

            $filas[] = [
                'fila' => $numero,
                'accion' => $accion,
                // De alguien que no ve, solo si se le va a agregar la asignación
                'usuarioId' => isset($ajena) && ! $vincular ? null : $persona?->id,
                'nombre' => isset($ajena) ? 'Persona ya registrada' : ($persona?->name ?? User::nombreCompleto($nombres, $primerApellido, $segundoApellido)),
                ...$datos,
                'operacion' => $operacion,
                'empresaId' => $empresaId,
                'sedeId' => $sedeId,
                'sucursalId' => $sucursalId,
                // Dónde y con qué líneas queda asignada (vacío: sin asignación)
                'lugar' => $lineas !== [] ? $lugar : null,
                'lineas' => $lineas,
                'lineasNombres' => $catalogo->whereIn('id', $lineas)->pluck('nombre')->values()->all(),
                'completa' => array_keys($completa),
                'asignar' => $asignar,
                // La función de la asignación: gestiona según su rol o solo trabaja allí
                'gestiona' => $gestiona,
                'vincular' => $vincular && $asignar,
                'reincorporar' => $eliminada?->id,
                'errores' => $errores,
                'avisos' => $avisos,
            ];
            unset($ajena);
        }

        return [
            'filas' => $filas,
            'operaciones' => collect($operaciones)->map(fn ($o, $clave) => [
                'clave' => (string) $clave,
                'valor' => $o['valor'],
                'empresaId' => array_key_exists($clave, $empresasElegidas) ? $empresasElegidas[$clave] : $o['sugerida'],
                'sugerida' => $o['sugerida'] !== null,
                'personas' => $o['personas'],
            ])->values()->all(),
            'resumen' => collect($filas)->countBy('accion')->all() + ['nueva' => 0, 'completa' => 0, 'igual' => 0, 'error' => 0],
        ];
    }

    /**
     * Las empresas a las que quien importa puede asignar personas: tiene permiso y gestiona alguna de sus líneas en
     * ella (en toda la empresa o en alguna de sus sedes o sucursales: entonces cada fila dice dónde, ver analizar()).
     *
     * @return list<int>
     */
    public function empresasAsignables(User $quien): array
    {
        if (! $quien->puede('asignaciones.crear')) {
            return [];
        }

        // Fuera de lo que ve solo por la sede o la sucursal: la empresa es suya, en parte
        $gestiona = fn (Empresa $e, int $linea) => in_array(($quien->motivoFueraDeAlcance($e->id, null, null, [$linea]) ?? [null])[0], [null, 'sede_id', 'sucursal_id'], true);

        return Empresa::where('activo', true)->with('lineas:id')->get()
            ->filter(fn (Empresa $e) => $e->lineas->contains(fn (LineaServicio $l) => $gestiona($e, $l->id)))
            ->pluck('id')->values()->all();
    }

    /**
     * Registra las personas nuevas (sin acceso, con el rol elegido) y completa los datos de las que ya estaban. Quien
     * importa con permiso de asignar deja a cada persona nueva asignada a su empresa, con sus líneas, desde su ingreso
     * (a quien vuelve, desde hoy: ver inicioAlVolver).
     *
     * @return array{nuevas: int, reincorporadas: int, completadas: int, asignadas: int, sinAsignar: int, otraEmpresa: int}
     */
    /** @param  bool  $acceso  si las personas nuevas entran a la plataforma (con su cédula y un código inicial) */
    public function importar(array $analisis, RolUsuario $rol, User $quien, bool $acceso = true): array
    {
        return DB::transaction(function () use ($analisis, $rol, $quien, $acceso) {
            $resultado = ['nuevas' => 0, 'reincorporadas' => 0, 'completadas' => 0, 'asignadas' => 0, 'sinAsignar' => 0, 'otraEmpresa' => 0];

            foreach ($analisis['filas'] as $f) {
                $datos = collect($f)->only(['cedula', 'nombres', 'primer_apellido', 'segundo_apellido', 'cargo', 'ciudad', 'telefono', 'email', 'fecha_nacimiento', 'fecha_ingreso', 'rh', 'eps', 'arl_entidad'])->all();

                if ($f['accion'] === 'nueva') {
                    $eliminada = ($f['reincorporar'] ?? null) ? User::onlyTrashed()->whereKey($f['reincorporar'])->where('cedula', $f['cedula'])->first() : null;
                    // Lo que el archivo no trae: de cargo, el rol; de ARL, la de la empresa (como al crearla a mano). A
                    // quien vuelve no se le pisa lo que ya tenía
                    $porDefecto = array_filter(
                        ['cargo' => $rol->nombre, 'arl_entidad' => User::ARL_EMPRESA],
                        fn ($valor, string $campo) => blank($datos[$campo] ?? null) && blank($eliminada?->{$campo}),
                        ARRAY_FILTER_USE_BOTH,
                    );
                    $cuenta = [
                        'rol_id' => $rol->id,
                        'activo' => true,
                        'acceso' => $acceso,
                        // Entra con su cédula y un código inicial que le entregan; crea su contraseña al ingresar
                        ...($acceso ? User::contrasenaInicial() : ['password' => null, 'debe_cambiar_contrasena' => false]),
                    ];
                    $persona = $eliminada
                        ? $eliminada->reincorporar([...$porDefecto, ...array_filter($datos, fn ($v) => $v !== null), ...$cuenta], ['importada' => true])
                        : User::create([...$datos, ...$porDefecto, ...$cuenta]);
                    // Cuenta como nueva en este archivo; aparte, cuántas de ellas volvieron
                    $resultado['nuevas']++;
                    if ($eliminada) {
                        $resultado['reincorporadas']++;
                    }

                    // La persona nueva, desde su ingreso; quien vuelve, desde hoy: su ingreso del archivo es el primero y
                    // asignarla desde entonces reescribiría lo que ya pasó (se cruzaría con las asignaciones que terminó)
                    $desde = $eliminada ? $this->inicioAlVolver($persona) : ($f['fecha_ingreso'] ?? today()->toDateString());
                    if ($this->asignar($persona, $f, $quien, $desde)) {
                        $resultado['asignadas']++;
                    } else {
                        $resultado['sinAsignar']++;
                    }
                } elseif ($f['accion'] === 'completa' && ($persona = User::find($f['usuarioId']))
                    && ($quien->cubreA($persona) || (($f['vincular'] ?? false) && $quien->puedeVincular($persona)))) {
                    // A quien solo se suma a la operación de quien importa no se le cambian sus datos
                    if ($f['completa'] !== [] && $quien->puede('usuarios.editar') && $quien->cubreA($persona)) {
                        $persona->update($this->completar($persona, $datos));
                        $resultado['completadas']++;
                    }
                    // La función que mostró la revisión (una revisión de antes no la traía: se calcula igual)
                    $gestiona = (bool) ($f['gestiona'] ?? $persona->gestionaAlAsignarla($quien));
                    if ($f['asignar'] && $this->asignar($persona, $f, $quien, today()->toDateString(), $gestiona)) {
                        $resultado['otraEmpresa']++;
                    }
                }
            }

            return $resultado;
        });
    }

    /**
     * Desde cuándo queda asignada quien vuelve: hoy o, si alguna de sus asignaciones de antes termina más adelante, el
     * día siguiente a ese fin (así la nueva no se cruza con su historia).
     */
    private function inicioAlVolver(User $persona): string
    {
        $ultimoFin = $persona->asignaciones()->max('fecha_fin');
        $despues = $ultimoFin ? Carbon::parse($ultimoFin)->addDay() : null;

        return ($despues && $despues->gt(today()) ? $despues : today())->toDateString();
    }

    /**
     * La asignación de la fila, indefinida desde `$desde`, en su lugar y con sus líneas; antes se confirma que quien
     * importa aún gestiona ese lugar en cada línea. `$gestiona`: si allí gestiona según su rol (una persona nueva) o solo
     * trabaja (quien también trabaja donde quien importa no gestiona). Queda en la bitácora como las que se crean a mano.
     */
    private function asignar(User $persona, array $f, User $quien, string $desde, bool $gestiona = true): bool
    {
        $lineas = array_values(array_filter((array) ($f['lineas'] ?? []),
            fn ($l) => $quien->puede('asignaciones.crear') && $quien->motivoFueraDeAlcance($f['empresaId'], $f['sedeId'] ?? null, $f['sucursalId'] ?? null, [(int) $l]) === null));
        if (! $f['empresaId'] || $lineas === []) {
            return false;
        }

        $asignacion = $persona->asignaciones()->create([
            'empresa_id' => $f['empresaId'],
            'sede_id' => $f['sedeId'] ?? null,
            'sucursal_id' => $f['sucursalId'] ?? null,
            'gestiona' => $gestiona,
            'fecha_inicio' => $desde,
            'duracion' => 'indefinida',
            'creada_por' => $quien->id,
        ]);
        $asignacion->lineas()->sync($lineas);
        Bitacora::registrar('creada', $asignacion, [...$asignacion->paraBitacora(), 'importada' => true, ...(($f['vincular'] ?? false) ? ['por_cedula' => true] : [])]);

        return true;
    }

    /**
     * La sede y la sucursal de la fila dentro de su empresa (por su nombre, sin importar tildes ni mayúsculas). Si el
     * archivo no las trae o no se encuentran, queda en toda la empresa (o en toda la sede), con un aviso.
     *
     * @return array{0: int|null, 1: int|null}
     */
    private function lugar(Empresa $empresa, array $d, array &$avisos): array
    {
        $sedeTexto = $this->texto($d['sede'] ?? null);
        $sucursalTexto = $this->texto($d['sucursal'] ?? null);
        $igual = fn (string $a, string $b) => MapeoColumnas::normalizar($a) === MapeoColumnas::normalizar($b);

        $sede = $sedeTexto !== null ? $empresa->sedes->first(fn (Sede $s) => $igual($s->nombre, $sedeTexto)) : null;
        if ($sedeTexto !== null && ! $sede) {
            $avisos[] = "La sede «{$sedeTexto}» no está en {$empresa->nombre}: queda en toda la empresa.";

            return [null, null];
        }
        if ($sucursalTexto === null) {
            return [$sede?->id, null];
        }

        // La sucursal, en su sede o, si el archivo no trae la sede, en la única de la empresa que se llama así
        $candidatas = ($sede ? collect([$sede]) : $empresa->sedes)
            ->flatMap(fn (Sede $s) => $s->sucursales)
            ->filter(fn (Sucursal $s) => $igual($s->nombre, $sucursalTexto));
        if ($candidatas->count() !== 1) {
            $avisos[] = "La sucursal «{$sucursalTexto}» no está en ".($sede?->nombre ?? $empresa->nombre).': queda en toda '.($sede ? 'la sede.' : 'la empresa.');

            return [$sede?->id, null];
        }

        return [$candidatas->first()->sede_id, $candidatas->first()->id];
    }

    /**
     * Las líneas de la fila: sin línea en el archivo, todas las de la empresa; con una, solo esa. Si el archivo trae una
     * línea que no existe o que la empresa no recibe, ninguna (queda sin asignación, con un aviso): asignarle otras
     * líneas sería adivinar qué hace.
     *
     * @param  Collection<int, LineaServicio>  $catalogo
     * @return list<int>
     */
    private function lineas(Empresa $empresa, mixed $valor, Collection $catalogo, array &$avisos): array
    {
        $deLaEmpresa = $empresa->lineas->pluck('id')->all();
        $texto = $this->texto($valor);
        if ($texto === null) {
            return $deLaEmpresa;
        }

        $buscada = MapeoColumnas::normalizar($texto);
        $linea = $catalogo->first(fn (LineaServicio $l) => MapeoColumnas::normalizar($l->nombre) === $buscada || MapeoColumnas::normalizar(str_replace('-', ' ', $l->slug)) === $buscada);
        if (! $linea) {
            $avisos[] = "No hay una línea de servicio «{$texto}»: queda sin asignación. Revisa la línea en el archivo o asígnala después en Asignaciones.";

            return [];
        }
        if (! in_array($linea->id, $deLaEmpresa, true)) {
            $avisos[] = "{$empresa->nombre} no recibe «{$linea->nombre}»: queda sin asignación. Si la recibe, agrégasela en Empresas o asígnala después en Asignaciones.";

            return [];
        }

        return [$linea->id];
    }

    /** "Ditransa", "Ditransa · TuGo" o "Ditransa · TuGo · Cali Sur", como en Asignaciones. */
    private function nombreLugar(Empresa $empresa, ?int $sedeId, ?int $sucursalId): string
    {
        $sede = $sedeId ? $empresa->sedes->firstWhere('id', $sedeId) : null;
        $sucursal = $sucursalId ? $sede?->sucursales->firstWhere('id', $sucursalId) : null;

        return (new Asignacion)->setRelation('empresa', $empresa)->setRelation('sede', $sede)->setRelation('sucursal', $sucursal)->lugar();
    }

    /**
     * Si ya trabaja (o va a trabajar) ahí en alguna de esas líneas: una asignación actual que abarca ese lugar, o que
     * queda dentro de él, con una línea en común. Entonces no se le agrega otra.
     *
     * @param  array{0: int|null, 1: int|null, 2: int|null}  $lugar
     * @param  list<int>  $lineas
     */
    private function yaTrabajaAhi(User $persona, array $lugar, array $lineas): bool
    {
        return $persona->actuales()->contains(fn (Asignacion $a) => (Asignacion::abarca($a->lugarIds(), $lugar) || Asignacion::abarca($lugar, $a->lugarIds()))
            && $a->lineas->pluck('id')->intersect($lineas)->isNotEmpty());
    }

    /** @return array<string, mixed> Los datos del archivo que la persona aún no tiene. */
    private function completar(User $persona, array $datos): array
    {
        $faltan = [];
        foreach (['cargo', 'ciudad', 'telefono', 'email', 'fecha_nacimiento', 'fecha_ingreso', 'segundo_apellido', 'rh', 'eps', 'arl_entidad'] as $campo) {
            if (blank($persona->{$campo}) && filled($datos[$campo] ?? null)) {
                $faltan[$campo] = $datos[$campo];
            }
        }

        return $faltan;
    }

    /**
     * Qué columna es cada campo: primero los encabezados idénticos a un alias y después los que empiezan por uno
     * ("TELÉFONO CELULAR", "FECHA DE INGRESO A LA EMPRESA").
     *
     * @param  array<int, mixed>  $fila
     * @return array<string, int>
     */
    private function columnas(array $fila): array
    {
        $norm = array_map(fn ($e) => MapeoColumnas::normalizar((string) $e), $fila);
        $columnas = [];
        foreach ([true, false] as $exacta) {
            foreach (self::COLUMNAS as $campo => $alias) {
                if (isset($columnas[$campo])) {
                    continue;
                }
                foreach ($norm as $i => $h) {
                    if ($h === '' || in_array($i, $columnas, true)) {
                        continue;
                    }
                    foreach ($alias as $a) {
                        if ($exacta ? $h === $a : str_starts_with($h, $a.' ')) {
                            $columnas[$campo] = $i;

                            continue 3;
                        }
                    }
                }
            }
        }

        return $columnas;
    }

    /** @return array{0: string|null, 1: string|null, 2: string|null} nombres, primer apellido, segundo apellido */
    private function nombre(array $d): array
    {
        // Una sola columna con el nombre completo: las dos últimas palabras son los apellidos ("Juan Fernando Plaza Benavides")
        if (! isset($d['primer_nombre']) && ! isset($d['nombres']) && ($completo = $this->texto($d['nombre_completo'] ?? null)) !== null) {
            $palabras = preg_split('/\s+/u', trim($completo));
            $apellidos = count($palabras) >= 3 ? array_splice($palabras, -2) : array_splice($palabras, -1);

            return [$palabras ? $this->titulo(implode(' ', $palabras)) : null, $this->titulo($apellidos[0]), isset($apellidos[1]) ? $this->titulo($apellidos[1]) : null];
        }

        $nombres = isset($d['primer_nombre'])
            ? trim(implode(' ', array_filter([$this->texto($d['primer_nombre']), $this->texto($d['segundo_nombre'] ?? null)])))
            : (string) $this->texto($d['nombres'] ?? null);
        $primero = $this->texto($d['primer_apellido'] ?? null);
        $segundo = $this->texto($d['segundo_apellido'] ?? null);
        // Una sola columna de apellidos: "Plaza Benavides"
        if ($primero === null && ($apellidos = $this->texto($d['apellidos'] ?? null)) !== null) {
            [$primero, $segundo] = array_pad(preg_split('/\s+/u', $apellidos, 2), 2, null);
        }

        return [$nombres !== '' ? $this->titulo($nombres) : null, $primero ? $this->titulo($primero) : null, $segundo ? $this->titulo($segundo) : null];
    }

    private function cedula(mixed $valor): ?string
    {
        $limpia = preg_replace('/[\s.,-]/', '', is_float($valor) ? number_format($valor, 0, '', '') : (string) $valor);

        return preg_match('/^\d{5,12}$/', (string) $limpia) ? $limpia : null;
    }

    /** El primer número de la celda ("313 714 7757 / 300 123 4567" → "3137147757"). */
    private function telefono(mixed $valor, array &$avisos): ?string
    {
        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }
        foreach (preg_split('/\s*(?:[\/,;|]|\so\s|\sy\s)\s*/iu', $texto) as $parte) {
            $numero = preg_replace('/[^0-9+]/', '', $parte);
            if (preg_match('/^\+?\d{7,15}$/', $numero)) {
                return $numero;
            }
        }
        $avisos[] = "El teléfono «{$texto}» no es válido: se omite.";

        return null;
    }

    /** "o positivo", "0+", "A POS.", "AB RH-" → "O+", "O+", "A+", "AB-"; lo que no se reconoce se omite con un aviso. */
    private function rh(mixed $valor, array &$avisos): ?string
    {
        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }
        $rh = preg_replace(['/POSITIVO|POS\b/', '/NEGATIVO|NEG\b/', '/RH|[\s.()]/'], ['+', '-', ''], mb_strtoupper(Str::ascii($texto)));
        // El cero que se escribe en lugar de la O
        $rh = preg_replace('/^0/', 'O', (string) $rh);
        if (in_array($rh, User::RH, true)) {
            return $rh;
        }
        $avisos[] = "El RH «{$texto}» no se reconoce: se omite.";

        return null;
    }

    /** El nombre de la EPS o de la ARL como viene ("NUEVA EPS"), sin espacios de más. */
    private function entidad(mixed $valor): ?string
    {
        $texto = $this->texto($valor);

        return $texto === null ? null : mb_substr(preg_replace('/\s+/u', ' ', $texto), 0, 80);
    }

    /** "AUXILIAR LOGISTICO" → "Auxiliar logístico". */
    private function cargo(mixed $valor): ?string
    {
        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }
        $frase = implode(' ', array_map(fn ($p) => self::TILDES[$p] ?? $p, explode(' ', mb_strtolower(preg_replace('/\s+/u', ' ', $texto)))));

        return mb_substr(mb_strtoupper(mb_substr($frase, 0, 1)).mb_substr($frase, 1), 0, 60);
    }

    /** "JUAN  FERNANDO" → "Juan Fernando". */
    private function titulo(string $texto): string
    {
        return mb_convert_case(mb_strtolower(preg_replace('/\s+/u', ' ', trim($texto))), MB_CASE_TITLE);
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $texto = trim(is_float($valor) && floor($valor) === $valor ? number_format($valor, 0, '', '') : (string) $valor);

        return $this->vacio($texto) ? null : $texto;
    }

    private function vacio(mixed $valor): bool
    {
        return $valor === null || in_array(MapeoColumnas::normalizar((string) $valor), self::VACIOS, true);
    }

    /** Una fecha de Excel (número de serie) o escrita (15/05/2026, 5/3/1990, 2026-05-15); si no se entiende, un aviso. */
    private function fecha(mixed $valor, string $cual, array &$avisos): ?Carbon
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        if (is_numeric($valor)) {
            try {
                return Carbon::instance(FechaExcel::excelToDateTimeObject((float) $valor))->startOfDay();
            } catch (\Throwable) {
                $avisos[] = "No se entiende la fecha de {$cual} «{$valor}»: se omite.";

                return null;
            }
        }

        $texto = trim((string) $valor);
        foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y'] as $formato) {
            $fecha = \DateTime::createFromFormat('!'.$formato, $texto);
            $problemas = \DateTime::getLastErrors();
            // Sin desbordes (31/02) ni texto de sobra; acepta días y meses sin cero inicial
            if ($fecha && ($problemas === false || ($problemas['warning_count'] === 0 && $problemas['error_count'] === 0))) {
                return Carbon::instance($fecha);
            }
        }
        $avisos[] = "No se entiende la fecha de {$cual} «{$texto}»: se omite.";

        return null;
    }

    /**
     * La empresa que corresponde al texto de "operación": el mismo nombre, o uno casi igual ("DITRANSA" y
     * "Ditransa"), si solo hay una así.
     *
     * @param  Collection<int, Empresa>  $empresas
     */
    private function empresaParecida(string $operacion, Collection $empresas): ?int
    {
        $buscado = MapeoColumnas::normalizar($operacion);
        $exacta = $empresas->first(fn (Empresa $e) => MapeoColumnas::normalizar($e->nombre) === $buscado);
        if ($exacta) {
            return $exacta->id;
        }

        $parecidas = $empresas->filter(fn (Empresa $e) => strlen($buscado) >= 5 && levenshtein($buscado, MapeoColumnas::normalizar($e->nombre)) <= 2);

        return $parecidas->count() === 1 ? $parecidas->first()->id : null;
    }
}
