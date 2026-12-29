<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\Rol;
use App\Notifications\RestablecerContrasena;
use App\Support\Alcance;
use App\Support\Permisos;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

use function Illuminate\Support\defer;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** Grupos sanguíneos con su factor RH, como van en el carnet. */
    public const RH = ['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'];

    /** La ARL de la empresa: la de quien no tiene otra. */
    public const ARL_EMPRESA = 'SURA';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'nombres',
        'primer_apellido',
        'segundo_apellido',
        'cedula',
        'cargo',
        'rh',
        'eps',
        'arl_entidad',
        'telefono',
        'ciudad',
        'fecha_nacimiento',
        'fecha_ingreso',
        'email',
        'password',
        'rol',
        'rol_id',
        'foto_path',
        'arl_path',
        'arl_subida_en',
        'activo',
        'acceso',
        'debe_cambiar_contrasena',
        'codigo_inicial',
        'ultimo_acceso_en',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Rutas internas de los archivos: la foto y la ARL se entregan solo por sus rutas propias
        'foto_path',
        'arl_path',
        // Código del QR del carnet: va en el carnet, no en las respuestas de la plataforma
        'carnet_codigo',
        // Solo lo ve quien administra usuarios, en la lista (UsuarioController)
        'codigo_inicial',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'rol' => Rol::class,
            'activo' => 'boolean',
            'acceso' => 'boolean',
            'debe_cambiar_contrasena' => 'boolean',
            'codigo_inicial' => 'encrypted',
            'fecha_nacimiento' => 'date',
            'fecha_ingreso' => 'date',
            'ultimo_acceso_en' => 'datetime',
            'arl_subida_en' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // El nombre completo (para mostrar y buscar) sale de las partes, cuando las hay
        // Cada persona nace con el código que lleva el QR de su carnet
        static::creating(function (User $user) {
            $user->carnet_codigo ??= Str::random(12);
        });

        // Con su cédula, las entregas de Drivin que se importaron antes de registrarla quedan a su nombre (y si se
        // corrige, las de la cédula anterior dejan de serlo)
        static::saved(function (User $user) {
            // (wasRecentlyCreated sigue en true en la misma instancia después de crearla: primero va el cambio)
            if ($user->wasChanged('cedula')) {
                Orden::asignarAPersona($user, $user->getOriginal('cedula'));
            } elseif ($user->wasRecentlyCreated && filled($user->cedula)) {
                Orden::asignarAPersona($user);
            }
        });

        static::saving(function (User $user) {
            // El código inicial solo existe mientras la persona no haya creado su contraseña
            if (! $user->acceso || ! $user->debe_cambiar_contrasena) {
                $user->codigo_inicial = null;
            } elseif ($user->isDirty('password')) {
                // Recién dado el código: un "recordarme" guardado en otro equipo ya no abre su cuenta
                $user->setRememberToken(Str::random(60));
            }

            if (filled($user->nombres)) {
                $user->name = self::nombreCompleto($user->nombres, $user->primer_apellido, $user->segundo_apellido);
            }

            // El nivel de acceso (lo que puede hacer en la plataforma) es siempre el de su rol. Sin rol elegido
            // (p. ej. usuarios creados desde código), toma el rol base de su nivel.
            if ($user->rol_id && $user->isDirty('rol_id')) {
                $user->rol = RolUsuario::whereKey($user->rol_id)->value('nivel') ?? $user->rol;
            } elseif (! $user->rol_id || $user->isDirty('rol')) {
                $user->rol ??= Rol::Auxiliar;
                $user->rol_id = RolUsuario::base($user->rol)?->id;
            }
        });
    }

    /** "Ana María", "Gómez", "Ruiz" → "Ana María Gómez Ruiz" (sin espacios de más). */
    public static function nombreCompleto(?string $nombres, ?string $primerApellido, ?string $segundoApellido): string
    {
        $texto = implode(' ', array_filter([$nombres, $primerApellido, $segundoApellido], fn ($parte) => filled($parte)));

        return trim(preg_replace('/\s+/u', ' ', $texto));
    }

    /**
     * Si dos primeros apellidos son el mismo, sin mirar tildes, mayúsculas ni espacios ("Ríos" y "RIOS"). Antes de unir
     * un registro con una persona ya conocida por su cédula (al sumarla a otra operación o al volver tras eliminarla):
     * otro apellido dice que la cédula probablemente está mal escrita.
     */
    public static function mismoApellido(?string $uno, ?string $otro): bool
    {
        $normal = fn (?string $a) => Str::of((string) $a)->ascii()->lower()->squish()->value();

        return filled($uno) && filled($otro) && $normal($uno) === $normal($otro);
    }

    /** Cómo se le saluda en los correos: "Ana María" (o la primera palabra del nombre, si no tiene nombres aparte). */
    public function nombreDePila(): string
    {
        return filled($this->nombres) ? trim($this->nombres) : Str::before(trim($this->name), ' ');
    }

    /** "¿Olvidaste tu contraseña?": el correo propio de la plataforma, en vez del genérico de Laravel. */
    public function sendPasswordResetNotification($token): void
    {
        $this->avisarDespues(new RestablecerContrasena($token));
    }

    /**
     * Envía el correo después de responder: quien lo pide no espera al servidor de correo, y la respuesta tarda
     * lo mismo exista o no la cuenta (así no delata qué correos están registrados). Si el envío falla, queda en
     * el registro de errores.
     */
    public function avisarDespues(Notification $aviso): void
    {
        defer(function () use ($aviso) {
            try {
                $this->notify($aviso);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** Sus entregas en la línea logística (las órdenes de Drivin en las que fue el auxiliar). */
    public function ordenes(): HasMany
    {
        return $this->hasMany(Orden::class, 'auxiliar_id');
    }

    /** Su seguimiento: felicitaciones, retroalimentaciones y llamados de atención. */
    public function acciones(): HasMany
    {
        return $this->hasMany(AccionDesempeno::class);
    }

    /** Si puede entrar a la plataforma: tiene acceso, correo y está activo. Sin acceso sigue teniendo su carnet. */
    public function puedeIngresar(): bool
    {
        return $this->activo && $this->acceso && filled($this->email);
    }

    /** Dónde presta el servicio y qué hace allí: puede estar en varias empresas, cada una con sus líneas y su periodo. */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(Asignacion::class);
    }

    /** Las asignaciones en curso hoy. */
    public function asignacionesVigentes(): HasMany
    {
        return $this->hasMany(Asignacion::class)->vigentes();
    }

    /**
     * Lo que vigentes() necesita cargado: sus asignaciones vigentes con sus líneas y sus lugares. Para cargarlo de una vez
     * en una lista de personas (`User::with(User::CON_VIGENTES)`), sin una consulta por fila.
     */
    public const CON_VIGENTES = [
        'asignacionesVigentes.lineas:id,slug,nombre,icono,modulo,orden,activa',
        'asignacionesVigentes.empresa:id,nombre',
        'asignacionesVigentes.sede:id,nombre',
        'asignacionesVigentes.sucursal:id,nombre',
    ];

    /** Lo que actuales() necesita cargado (como CON_VIGENTES): sus asignaciones actuales con sus líneas. */
    public const CON_ACTUALES = ['asignacionesActuales.lineas:id,slug,nombre,icono,modulo,orden,activa'];

    /** @return Collection<int, Asignacion> Sus asignaciones vigentes, con sus líneas y lugares (se cargan una vez). */
    public function vigentes(): Collection
    {
        return $this->loadMissing(self::CON_VIGENTES)->asignacionesVigentes;
    }

    /** Las asignaciones actuales: las vigentes y las que aún no empiezan. */
    public function asignacionesActuales(): HasMany
    {
        return $this->hasMany(Asignacion::class)->actuales();
    }

    /**
     * @return Collection<int, Asignacion> Sus asignaciones actuales (vigentes y programadas), con sus líneas: dónde
     *                                     trabaja hoy o va a trabajar (se cargan una vez).
     */
    public function actuales(): Collection
    {
        return $this->loadMissing(self::CON_ACTUALES)->asignacionesActuales;
    }

    /** @return list<int> Las líneas en las que trabaja hoy (las de sus asignaciones vigentes). */
    public function lineasIds(): array
    {
        return $this->vigentes()->flatMap(fn (Asignacion $a) => $a->lineas->pluck('id'))->unique()->values()->all();
    }

    /** @return SupportCollection<int, LineaServicio> Las líneas en las que trabaja hoy, en el orden del portafolio. */
    public function lineas(): SupportCollection
    {
        return $this->vigentes()->flatMap(fn (Asignacion $a) => $a->lineas)->unique('id')->sortBy('orden')->values();
    }

    /**
     * Las líneas en las que gestiona algún lugar (todas, si lo ve todo), en el orden del portafolio: las que asigna en
     * Asignaciones y por las que filtra en Usuarios. En una donde solo trabaja no gestiona a nadie.
     *
     * @param  list<string>  $columnas
     * @return SupportCollection<int, LineaServicio>
     */
    public function lineasQueGestiona(array $columnas = ['*']): SupportCollection
    {
        return LineaServicio::ordenadas()
            ->when(! $this->rolPermite(Permisos::TODAS_LAS_LINEAS), fn ($q) => $q->whereIn('id', $this->lineasIds()))
            ->get($columnas)
            ->filter(fn (LineaServicio $l) => $this->sinLimites() || ! $this->alcanceEn($l)->vacio())
            ->values();
    }

    /**
     * Las líneas que ve: todas las activas, si su rol las ve todas (y abre su tablero), o aquellas en las que trabaja
     * y cuyo tablero su rol abre. Las usan el panel, el menú y su inicio.
     *
     * @return SupportCollection<int, LineaServicio>
     */
    public function lineasVisibles(): SupportCollection
    {
        return $this->puede(Permisos::TODAS_LAS_LINEAS) && $this->puede('tablero.ver')
            ? LineaServicio::activas()->ordenadas()->get()
            : $this->lineas()->filter(fn (LineaServicio $l) => $l->activa && $this->puedeVerLinea($l))->values();
    }

    /**
     * Si en la plataforma solo tiene su carnet: no administra nada ni abre el tablero de ninguna línea (como el
     * auxiliar operativo). Su inicio es su carnet.
     */
    public function soloSuCarnet(?SupportCollection $lineas = null): bool
    {
        return ! $this->administraAlgo() && ! $this->puede('tablero.ver') && ($lineas ?? $this->lineasVisibles())->isEmpty();
    }

    /**
     * Contraseña inicial: un código de 8 cifras al azar que el administrador le entrega (no su cédula, que conoce
     * cualquiera que tenga su carnet o una planilla). Entra con él y crea su propia contraseña en su primer ingreso.
     */
    public static function contrasenaInicial(): array
    {
        $codigo = str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT);

        return ['password' => $codigo, 'codigo_inicial' => $codigo, 'debe_cambiar_contrasena' => true];
    }

    /** "48312290" → "4831 2290": en dos grupos, para dictarlo y copiarlo sin perderse. */
    public static function formatoCodigo(string $codigo): string
    {
        return substr($codigo, 0, 4).' '.substr($codigo, 4);
    }

    /**
     * Su cargo en un lugar: el de la asignación vigente que lo cubre (la más precisa: la de la sucursal antes que la
     * de toda la empresa) o, si no tiene uno propio, su cargo general (o su rol). Para las listas de cada operación.
     * Con la línea, solo cuentan sus asignaciones de esa línea: el cargo que tiene en otra en el mismo lugar no es el
     * de aquí.
     */
    public function cargoEn(?int $empresaId, ?int $sedeId = null, ?int $sucursalId = null, ?LineaServicio $linea = null): string
    {
        $cubre = $this->vigentes()
            ->filter(fn (Asignacion $a) => filled($a->cargo) && Asignacion::abarca($a->lugarIds(), [$empresaId, $sedeId, $sucursalId])
                && ($linea === null || $a->lineas->contains('id', $linea->id)))
            ->sortByDesc(fn (Asignacion $a) => count(array_filter($a->lugarIds())))
            ->first();

        return $cubre?->cargo ?? $this->cargoGeneral();
    }

    /** Su cargo general (el de su registro, que va en su carnet) o, si no tiene, su rol. */
    public function cargoGeneral(): string
    {
        return $this->cargo ?: $this->nombreRol();
    }

    /** Su rol dentro de la empresa (auxiliar, conductor, supervisor…), con sus permisos en la plataforma. */
    public function rolUsuario(): BelongsTo
    {
        return $this->belongsTo(RolUsuario::class, 'rol_id');
    }

    /** El nombre de su rol para mostrar ("Conductor"); sin rol asignado, el de su nivel de acceso. */
    public function nombreRol(): string
    {
        return $this->rolUsuario?->nombre ?? $this->rol->label();
    }

    /** Alcance de lo que ve de la operación, según su rol (App\Support\Permisos). */
    public function alcance(): string
    {
        return $this->rolUsuario?->alcance ?? Permisos::ALCANCE_PROPIO;
    }

    /**
     * Lo que ve de la operación (en una línea o en general): todo si su rol ve toda la operación o si tiene una
     * asignación sin empresa (toda la línea); si no, solo los lugares de sus asignaciones vigentes. En una línea
     * donde no tiene asignación, si su rol ve todas las líneas, lo de sus asignaciones en general.
     *
     * Con el alcance "su asignación" solo cuentan los lugares donde gestiona: donde solo trabaja (p. ej. coordina en
     * Ditransa y es auxiliar en otra empresa) presta el servicio, pero no ve ni cambia lo de los demás. Con "solo lo
     * suyo" cuentan todas: ahí el alcance solo ubica su propio desempeño.
     */
    public function alcanceEn(?LineaServicio $linea = null): Alcance
    {
        if ($this->alcance() === Permisos::ALCANCE_TODO) {
            return Alcance::todo();
        }

        $asignaciones = $this->soloLoSuyo() ? $this->vigentes() : $this->vigentes()->filter(fn (Asignacion $a) => $a->gestionaAqui());
        if ($linea !== null) {
            $deLaLinea = $asignaciones->filter(fn (Asignacion $a) => $a->lineas->contains('id', $linea->id));
            $asignaciones = $deLaLinea->isEmpty() && $this->rolPermite(Permisos::TODAS_LAS_LINEAS) ? $asignaciones : $deLaLinea;
        }
        if ($asignaciones->contains(fn (Asignacion $a) => $a->empresa_id === null)) {
            return Alcance::todo();
        }

        return Alcance::lugares($asignaciones->map(fn (Asignacion $a) => ['empresa' => $a->empresa_id, 'sede' => $a->sede_id, 'sucursal' => $a->sucursal_id]));
    }

    /** Si su rol, tal cual, tiene el permiso (sin mirar sus asignaciones). */
    public function rolPermite(string $permiso): bool
    {
        return (bool) $this->rolUsuario?->permite($permiso);
    }

    /**
     * Lo que de verdad puede hacer: los permisos de su rol, menos las herramientas que no le aplican. Quien ve solo
     * algunas empresas no abre las que reúnen a todas, y las de logística son solo de quien trabaja en ella.
     *
     * @return list<string>
     */
    public function permisos(): array
    {
        return array_values(array_filter(
            $this->rolUsuario?->permisos ?? [],
            fn (string $permiso) => $this->motivoSinPermiso($permiso) === null,
        ));
    }

    public function puede(string $permiso): bool
    {
        return in_array($permiso, $this->permisos(), true);
    }

    /** Si puede al menos uno de los permisos. */
    public function puedeAlguno(string ...$permisos): bool
    {
        return array_intersect($permisos, $this->permisos()) !== [];
    }

    private ?LineaServicio $logistica = null;

    /** Por qué no puede usar un permiso (null si sí puede): para que el aviso diga la causa real. */
    public function motivoSinPermiso(string $permiso): ?string
    {
        if (! $this->rolPermite($permiso)) {
            return 'Tu rol no tiene permiso para entrar a esta sección.';
        }

        $modulo = strstr($permiso, '.', true);
        if ($this->soloLoSuyo() && ! in_array($modulo, Permisos::SOLO_LO_SUYO, true)) {
            return 'Tu rol solo ve tu propia información: esta sección no está disponible.';
        }
        $deLogistica = in_array($modulo, Permisos::DE_LOGISTICA, true);
        if ($deLogistica) {
            $this->logistica ??= LineaServicio::logistica();
        }
        if ($deLogistica && ! $this->trabajaEn($this->logistica)) {
            return 'Esta herramienta es de otra línea de servicio.';
        }
        if (in_array($modulo, Permisos::DE_LA_LINEA, true) && ! $this->rolPermite(Permisos::TODAS_LAS_LINEAS) && $this->lineasIds() === []) {
            return 'Esta herramienta es de las líneas de servicio: aún no trabajas en ninguna.';
        }
        if (in_array($modulo, Permisos::MEZCLAN_EMPRESAS, true) && ! $this->alcanceEn($deLogistica ? $this->logistica : null)->todo) {
            return 'Esta sección reúne la operación de todas las empresas: no está disponible para quien solo ve las suyas.';
        }

        return null;
    }

    /** Si trabaja en la línea (por sus asignaciones vigentes) o su rol las ve todas. */
    public function trabajaEn(LineaServicio $linea): bool
    {
        return $this->rolPermite(Permisos::TODAS_LAS_LINEAS) || in_array($linea->id, $this->lineasIds(), true);
    }

    /** Si puede usar una herramienta de la línea (programación, novedades, informe…) en esta línea. */
    public function puedeEnLinea(string $permiso, LineaServicio $linea): bool
    {
        return $this->puede($permiso) && $this->trabajaEn($linea);
    }

    public function puedeVerLinea(LineaServicio $linea): bool
    {
        return $this->puede('tablero.ver') && ($this->puede(Permisos::TODAS_LAS_LINEAS) || in_array($linea->id, $this->lineasIds(), true));
    }

    /** Si su rol abre algún módulo de la administración (usuarios, roles, empresas…). */
    public function administraAlgo(): bool
    {
        // Administración, liquidación y datos maestros (la flota, los parámetros)
        foreach (Permisos::CATALOGO as $grupo) {
            if (! in_array($grupo['clave'], ['administracion', 'liquidacion', 'maestros'], true)) {
                continue;
            }
            foreach (array_keys($grupo['modulos']) as $modulo) {
                if ($this->puede("{$modulo}.ver")) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Si en el tablero solo ve su propio desempeño. */
    public function soloLoSuyo(): bool
    {
        return $this->alcance() === Permisos::ALCANCE_PROPIO;
    }

    /** Si su rol lo ve todo: toda la operación y todas las líneas (nada de sus asignaciones lo limita). */
    public function sinLimites(): bool
    {
        return $this->alcance() === Permisos::ALCANCE_TODO && $this->rolPermite(Permisos::TODAS_LAS_LINEAS);
    }

    /**
     * Página de inicio: el panel si administra algo, ve todas las líneas o trabaja en varias; si trabaja en una sola
     * (y su rol abre su tablero), esa línea.
     */
    public function inicio(?SupportCollection $lineas = null): array
    {
        $lineas ??= $this->lineasVisibles();
        if ($this->soloSuCarnet($lineas)) {
            return ['titulo' => 'Mi carnet', 'volver' => 'Volver a mi carnet', 'url' => route('mi-carnet', [], false)];
        }
        if (! $this->administraAlgo() && ! $this->puede(Permisos::TODAS_LAS_LINEAS) && $lineas->count() === 1) {
            $linea = $lineas->first();

            return ['titulo' => $linea->nombre, 'volver' => "Volver a {$linea->nombre}", 'url' => route('lineas.show', $linea, false)];
        }

        return ['titulo' => 'Inicio', 'volver' => 'Volver al inicio', 'url' => route('panel', [], false)];
    }

    /**
     * Si puede tocar a esta persona (editarla, desactivarla, asignarla): solo a quien tiene, como mucho, sus mismos
     * permisos y está dentro de lo que ve. Así nadie toma la cuenta de alguien con más acceso que el suyo.
     */
    public function cubreA(User $otro): bool
    {
        return $this->is($otro) || ($this->alcanza($otro) && $this->rolUsuario !== null && $otro->rolUsuario !== null && $this->rolUsuario->cubre($otro->rolUsuario));
    }

    /**
     * Si esta persona entra en lo que ve de los usuarios: alguien con una asignación actual (vigente o programada) en
     * sus lugares y sus líneas; o, si hoy no tiene ninguna, quien nunca tuvo una (aún no tiene dónde trabajar) o
     * terminó la última en lo que ve. Quien terminó en otra empresa, o solo va a empezar en otra, no se ve: es de allá.
     */
    public function alcanza(User $otro): bool
    {
        if ($this->is($otro) || $this->sinLimites()) {
            return true;
        }
        if ($this->soloLoSuyo()) {
            return false;
        }

        $actuales = $otro->actuales();
        if ($actuales->isNotEmpty()) {
            return $actuales->contains(fn (Asignacion $a) => $this->veAsignacion($a));
        }

        // Todas terminaron: cuenta dónde terminó la última (las que terminaron ese mismo día, p. ej. al eliminarla)
        $terminadas = $otro->asignaciones()->with('lineas:id')->get();
        if ($terminadas->isEmpty()) {
            // Sin asignación aún se ve (hay que poder asignarlo), si su rol no tiene más acceso que el propio
            return (bool) ($this->rolUsuario && $otro->rolUsuario && $this->rolUsuario->cubre($otro->rolUsuario));
        }
        $ultimoDia = $terminadas->max('fecha_fin');

        return $terminadas->filter(fn (Asignacion $a) => $a->fecha_fin?->equalTo($ultimoDia))
            ->contains(fn (Asignacion $a) => $this->veAsignacion($a));
    }

    /**
     * Si trabaja también donde quien actúa no gestiona: tiene una asignación actual (vigente o programada) en un lugar
     * que no ve, o con líneas que gestiona otra persona. Entonces quien actúa no la desactiva ni la elimina para todos
     * (solo termina lo suyo) ni le cambia lo que vale en todas partes: su rol, su acceso, su correo, su cédula ni su
     * contraseña (ver UsuarioController y UsuarioRequest).
     */
    public function trabajaDondeNoGestiona(User $quien): bool
    {
        if ($quien->is($this) || $quien->sinLimites()) {
            return false;
        }

        return $this->actuales()->contains(fn (Asignacion $a) => ! $quien->veAsignacion($a) || $a->lineasFueraDe($quien)->isNotEmpty());
    }

    /**
     * Si puede sumar a su operación a una persona ya registrada que no ve (la encontró por su cédula exacta): está
     * activa, no es él mismo y su rol no tiene más acceso que el propio. Solo le crea una asignación en sus lugares
     * (AsignacionRequest lo revisa); lo que esa persona hace en otras operaciones sigue sin verlo ni cambiarlo.
     */
    public function puedeVincular(User $otro): bool
    {
        return ! $this->is($otro) && ! $this->soloLoSuyo() && $otro->activo
            && $this->rolUsuario !== null && $otro->rolUsuario !== null && $this->rolUsuario->cubre($otro->rolUsuario);
    }

    /**
     * Si una asignación nueva que le da quien asigna arranca gestionando según su rol. Sí, salvo que trabaje también
     * donde quien asigna no gestiona o que no la vea (la sumó por su cédula): entonces no sabe qué hace en las demás
     * operaciones, arranca en «Solo trabaja aquí» y darle la gestión es una decisión explícita.
     */
    public function gestionaAlAsignarla(User $quien): bool
    {
        return $quien->cubreA($this) && ! $this->trabajaDondeNoGestiona($quien);
    }

    /**
     * Reingreso: vuelve esta persona eliminada, con su historia (entregas, programación, seguimiento), en vez de crear
     * otra con la misma cédula. Toma los datos dados (lo que no se da queda como estaba); lo que mientras tanto tomó
     * otra persona vigente (su correo, el código de su carnet) no vuelve con ella. Sus asignaciones de antes siguen
     * terminadas: lo siguiente es asignarla de nuevo.
     *
     * @param  array<string, mixed>  $datos
     * @param  array<string, mixed>  $detalle  lo que se agrega a la bitácora (p. ej. que vino de una importación)
     */
    public function reincorporar(array $datos, array $detalle = []): self
    {
        return DB::transaction(function () use ($datos, $detalle) {
            $eliminadaEl = $this->deleted_at;
            $this->fill([...$datos, 'activo' => true]);
            if ($this->email && self::where('email', $this->email)->exists()) {
                $this->email = null;
            }
            if (self::where('carnet_codigo', $this->carnet_codigo)->exists()) {
                $this->carnet_codigo = Str::random(12);
            }
            // Un "recordarme" guardado antes de eliminarla no abre su cuenta
            $this->setRememberToken(Str::random(60));
            // En un solo guardado: lo que se revisó arriba no alcanza a chocar con otra persona
            $this->restore();

            Bitacora::registrar('reincorporada', $this, ['nombre' => $this->name, 'eliminada_el' => $eliminadaEl?->toDateString(), ...$detalle]);
            // Las entregas de Drivin que llegaron con su cédula mientras no estaba quedan a su nombre
            Orden::asignarAPersona($this);

            return $this;
        });
    }

    /** Si ve esta asignación: alguna de sus líneas es de las suyas y su lugar cabe en lo que ve en esa línea. */
    public function veAsignacion(Asignacion $a): bool
    {
        return $a->lineas->contains(fn (LineaServicio $l) => $this->motivoFueraDeAlcance($a->empresa_id, $a->sede_id, $a->sucursal_id, [$l->id]) === null);
    }

    /**
     * Por qué no puede asignar a alguien a este lugar y estas líneas (null si puede): en cada línea, solo dentro de lo
     * que ve en ella (sus empresas, sedes y sucursales) y, si su rol no ve todas las líneas, solo en las suyas. Así
     * nadie se quita sus límites asignándose a sí mismo ni a otra persona sin ellos.
     *
     * @param  list<int>  $lineas
     * @return array{0: string, 1: string}|null [campo, mensaje]
     */
    public function motivoFueraDeAlcance(?int $empresaId, ?int $sedeId, ?int $sucursalId, array $lineas): ?array
    {
        if ($this->soloLoSuyo()) {
            return ['empresa_id', 'Tu rol solo ve tu propia información.'];
        }
        if ($this->sinLimites()) {
            return null;
        }

        $catalogo = once(fn () => LineaServicio::all()->keyBy('id'));
        foreach ($lineas as $id) {
            $linea = $catalogo->get($id);
            if (! $linea) {
                continue;
            }
            if (! $this->rolPermite(Permisos::TODAS_LAS_LINEAS) && ! in_array($linea->id, $this->lineasIds(), true)) {
                return ['lineas', "No trabajas en «{$linea->nombre}»: solo puedes asignar tus líneas de servicio."];
            }
            $alcance = $this->alcanceEn($linea);
            if ($alcance->todo || $alcance->incluye($empresaId, $sedeId, $sucursalId)) {
                continue;
            }
            $campo = match (true) {
                $empresaId === null || ! in_array($empresaId, $alcance->empresas(), true) => 'empresa_id',
                $sedeId === null || ! $alcance->incluye($empresaId, $sedeId) => 'sede_id',
                default => 'sucursal_id',
            };

            return [$campo, "En «{$linea->nombre}» solo puedes asignar personas a los lugares donde tú trabajas."];
        }

        return null;
    }

    /**
     * Personas activas sin asignación actual (ni vigente ni programada). No cuenta a quien ve toda la operación
     * (administración, gerencia): no presta el servicio en un lugar.
     */
    public function scopeSinAsignacion(Builder $consulta): Builder
    {
        return $consulta->where('users.activo', true)
            ->whereDoesntHave('asignaciones', fn (Builder $a) => $a->actuales())
            ->whereDoesntHave('rolUsuario', fn (Builder $r) => $r->where('alcance', Permisos::ALCANCE_TODO));
    }

    /** Solo los usuarios que entran en lo que ve (ver alcanza). */
    public function scopeAlcanceDe(Builder $consulta, User $quien): Builder
    {
        if ($quien->sinLimites()) {
            return $consulta;
        }
        if ($quien->soloLoSuyo()) {
            return $consulta->whereKey($quien->id);
        }

        // Roles con, como mucho, el acceso del propio: los de quienes aún no tienen asignación y se pueden ver
        $rolesCubiertos = RolUsuario::all()->filter(fn (RolUsuario $r) => (bool) $quien->rolUsuario?->cubre($r))->pluck('id');

        return $consulta->where(fn (Builder $w) => $w
            ->where('users.id', $quien->id)
            // Con alguna asignación actual (vigente o programada) en lo que ve (ver Asignacion::scopeQueVe)
            ->orWhereHas('asignaciones', fn (Builder $a) => $a->actuales()->queVe($quien))
            // Sin ninguna actual: quien nunca tuvo una, si su rol no tiene más acceso que el propio, o quien terminó la
            // última en lo que ve (la de la fecha de fin más reciente)
            ->orWhere(fn (Builder $s) => $s
                ->whereDoesntHave('asignaciones', fn (Builder $a) => $a->actuales())
                ->where(fn (Builder $o) => $o
                    ->where(fn (Builder $n) => $n->whereDoesntHave('asignaciones')->whereIn('users.rol_id', $rolesCubiertos))
                    ->orWhereHas('asignaciones', fn (Builder $a) => $a->queVe($quien)->whereRaw(
                        'asignaciones.fecha_fin = (select max(ultima.fecha_fin) from asignaciones as ultima where ultima.user_id = asignaciones.user_id and ultima.deleted_at is null)',
                    )))));
    }

    /** Nivel de agrupación (administrador, coordinador o auxiliar); no da acceso: eso lo dan los permisos. */
    public function esAdmin(): bool
    {
        return $this->rol === Rol::Admin;
    }
}
