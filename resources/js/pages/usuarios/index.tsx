import { AccionesFila, ANCHO_ACCIONES_CON_MAS, BotonFila, ConfirmarEliminar, HuecoFila, MasAcciones } from '@/components/admin/acciones';
import { Campo } from '@/components/admin/campo';
import { CampoDocumento } from '@/components/admin/campo-documento';
import { CampoImagen } from '@/components/admin/campo-imagen';
import { BarraFiltros, CampoBusqueda, FiltroLista, useFiltros } from '@/components/admin/filtros';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import {
    claseTd,
    claseTh,
    contenedorModulo,
    DatosBloque,
    EncabezadoModulo,
    EstadoBadge,
    EstadoVacio,
    FilaBloque,
    FilaTabla,
    Iniciales,
    ListaBloques,
    Paginacion,
    SinResultados,
    Tabla,
} from '@/components/admin/piezas';
import {
    CalendarRange,
    ChevronDown,
    FileSpreadsheet,
    IdCard,
    Info,
    LockKeyhole,
    LogOut,
    Pencil,
    Plus,
    Sparkles,
    UsersRound,
    X,
    type TipoIcono,
} from '@/components/iconos';
import InputError from '@/components/input-error';
import { PasswordInput } from '@/components/password-input';
import { Selector } from '@/components/selector';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useBorrador } from '@/hooks/use-borrador';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fechaHoraCompleta, haceCuanto } from '@/lib/formato';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { cn } from '@/lib/utils';
import { type Paginado } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';

interface FilaUsuario {
    id: number;
    nombre: string;
    nombres: string | null;
    primerApellido: string | null;
    segundoApellido: string | null;
    cedula: string | null;
    cargo: string | null;
    /** Van en el carnet. */
    rh: string | null;
    eps: string | null;
    arlEntidad: string | null;
    email: string | null;
    /** Si entra a la plataforma (con su correo o su cédula); sin acceso, sigue teniendo su carnet. */
    acceso: boolean;
    tieneContrasena: boolean;
    /** Aún no crea su contraseña: entra con su código inicial. */
    contrasenaInicial: boolean;
    /** Ese código ("4831 2290"), solo para quien puede editar a la persona y entregárselo. */
    codigoInicial: string | null;
    telefono: string | null;
    ciudad: string | null;
    fechaNacimiento: string | null;
    fechaIngreso: string | null;
    rolId: number | null;
    /** Rol dentro de la empresa (auxiliar, conductor…). */
    rolNombre: string;
    /** Si quien mira puede editarla o desactivarla: solo a quien tiene, como mucho, sus mismos permisos. */
    editable: boolean;
    /**
     * Trabaja también donde quien mira no gestiona (otra empresa, otra sede o líneas de otra persona): no se desactiva
     * ni se elimina para todos (solo terminan sus asignaciones en lo que quien mira gestiona) y su cédula, su rol, su
     * acceso, su correo y su contraseña los cambia quien gestiona todas sus operaciones. No se dice dónde más trabaja.
     */
    otrasOperaciones: boolean;
    /** Su rol ve todas las líneas. */
    todasLasLineas: boolean;
    /**
     * Dónde presta el servicio hoy (sus asignaciones vigentes que quien mira ve): el lugar, las líneas que hace allí y,
     * si allí tiene otro cargo que el suyo, cuál.
     */
    asignaciones: { lugar: string; lineas: string[]; cargo: string | null }[];
    /** Dirección de la foto (solo para la administración), si tiene. */
    foto: string | null;
    /** Dirección del certificado de ARL (solo para la administración), si tiene. */
    arl: string | null;
    arlEsPdf: boolean;
    activo: boolean;
    ultimoAcceso: string | null;
    esUsted: boolean;
}

interface Props {
    usuarios: Paginado<FilaUsuario>;
    total: number;
    filtros: { q: string; rol: string; estado: string; acceso: string; empresa: string; sede: string; sucursal: string; linea: string };
    contexto: { empresa: string | null; sede: string | null; sucursal: string | null };
    /** Roles de la empresa con lo que permite cada uno. asignable: el rol de quien edita lo cubre (nadie da más acceso del que tiene). */
    roles: { id: number; nombre: string; resumen: string; alcance: string; asignable: boolean; activo: boolean }[];
    lineas: { id: number; slug: string; nombre: string }[];
}

const VACIO = {
    nombres: '',
    primer_apellido: '',
    segundo_apellido: '',
    cedula: '',
    cargo: '',
    rh: '',
    eps: '',
    // La ARL de la empresa; se cambia si la persona está en otra
    arl_entidad: 'SURA',
    telefono: '',
    ciudad: '',
    fecha_nacimiento: '',
    fecha_ingreso: '',
    acceso: true,
    email: '',
    rol_id: '',
    foto: null as File | null,
    quitar_foto: false,
    arl: null as File | null,
    quitar_arl: false,
    password: '',
    restablecer: false,
};
const ORDEN_CAMPOS = [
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
    'rol_id',
    'foto',
    'arl',
    'acceso',
    'email',
    'password',
];

/**
 * Código inicial de quien aún no crea su contraseña, oculto hasta que se pide verlo (la lista puede estar a la vista de
 * otros). Sin código (quien no puede editar a la persona), solo el estado.
 */
function CodigoInicial({ nombre, codigo }: { nombre: string; codigo: string | null }) {
    const [visible, setVisible] = useState(false);
    if (!codigo) return <span className="text-muted-foreground">Aún no crea su contraseña</span>;

    return (
        <span className="grid gap-0.5">
            <span className="text-muted-foreground">Código inicial</span>
            <span className="flex items-center gap-2">
                <span aria-live="polite" className="text-foreground font-mono text-[0.8rem] font-semibold tabular-nums">
                    {visible ? codigo : '•••• ••••'}
                </span>
                {/* Nombre fijo + aria-pressed (como el botón para mostrar contraseñas) */}
                <button
                    type="button"
                    onClick={() => setVisible(!visible)}
                    aria-pressed={visible}
                    aria-label={`Ver el código inicial de ${nombre}`}
                    className="text-primary focus-visible:ring-ring inline-flex min-h-6 items-center rounded-sm font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
                >
                    Ver
                </button>
            </span>
        </span>
    );
}

/**
 * Las acciones de quien también trabaja donde no gestionas. No se desactiva ni se elimina para todos, así que en vez de
 * Desactivar y Eliminar hay una sola, «Retirar de tu operación»: terminan sus asignaciones en lo que gestionas (el
 * servidor lo hace al eliminarla o al desactivarla, ver UsuarioController::retirarDeLaOperacion; `metodo` dice cuál de
 * las dos permite tu rol). Mismo orden y huecos que AccionesFila, para que la columna de botones quede alineada; al
 * cancelar, el foco vuelve al botón.
 */
function AccionesRetiro({
    nombre,
    url,
    metodo,
    consecuencia,
    onEditar,
    enlaces,
    lugar = 'columna',
}: {
    nombre: string;
    /** La del DELETE de la persona o, si tu rol solo cambia su estado, la del PATCH del estado. */
    url: string;
    metodo: 'delete' | 'patch';
    consecuencia: string;
    onEditar?: (origen: HTMLElement | null) => void;
    enlaces: { texto: string; href: string; icono: TipoIcono }[];
    lugar?: 'columna' | 'pie';
}) {
    const [retirando, setRetirando] = useState(false);
    const botonRetirar = useRef<HTMLButtonElement | HTMLAnchorElement>(null);
    const enColumna = lugar === 'columna';
    const hueco = enColumna ? <HuecoFila /> : null;

    return (
        <div className={cn('flex flex-wrap items-center', enColumna ? 'justify-end gap-1' : 'gap-2 border-t pt-3')}>
            {onEditar ? <BotonFila texto="Editar" de={nombre} icono={Pencil} onClick={(e) => onEditar(e.currentTarget)} /> : hueco}
            {/* En el lugar de Desactivar: aquí no aplica */}
            {hueco}
            <BotonFila
                ref={botonRetirar}
                texto="Retirar de tu operación"
                de={`a ${nombre}`}
                icono={LogOut}
                peligro
                onClick={() => setRetirando(true)}
            />
            <MasAcciones de={nombre}>
                {enlaces.map(({ texto, href, icono: Icono }) => (
                    <DropdownMenuItem key={href} asChild className="gap-2">
                        <Link href={href}>
                            <Icono className="size-4" aria-hidden="true" />
                            {texto}
                        </Link>
                    </DropdownMenuItem>
                ))}
            </MasAcciones>

            <ConfirmarEliminar
                abierto={retirando}
                nombre={nombre}
                titulo={`¿Retirar a ${nombre} de tu operación?`}
                verbo={{ accion: 'Retirar', procesando: 'Retirando…' }}
                url={url}
                metodo={metodo}
                datosEnvio={metodo === 'patch' ? { activo: false } : undefined}
                consecuencia={consecuencia}
                onCerrar={() => setRetirando(false)}
                origen={botonRetirar}
            />
        </div>
    );
}

/** Contraseña aleatoria legible (sin 0/O ni 1/l/I) con mayúsculas, minúsculas, números y un símbolo. */
function generarContrasena(): string {
    const grupos = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '#$%&*+?'];
    const todos = grupos.join('');
    const azar = (n: number) => crypto.getRandomValues(new Uint32Array(1))[0] % n;
    const letras = [...grupos.map((g) => g[azar(g.length)]), ...Array.from({ length: 10 }, () => todos[azar(todos.length)])];
    for (let i = letras.length - 1; i > 0; i--) {
        const j = azar(i + 1);
        [letras[i], letras[j]] = [letras[j], letras[i]];
    }
    return letras.join('');
}

export default function Usuarios({ usuarios, total, filtros, contexto, roles, lineas }: Props) {
    const puede = usePuede();
    const { valores, cambiar, limpiar, activos } = useFiltros(route('usuarios.index'), filtros);
    const [abierto, setAbierto] = useState(false);
    const [editando, setEditando] = useState<FilaUsuario | null>(null);
    const [origen, setOrigen] = useState<HTMLElement | null>(null);
    const [verContrasena, setVerContrasena] = useState(false);
    const [generada, setGenerada] = useState(false);
    const [verFiltros, setVerFiltros] = useState(false);
    // Asignar a la propia operación a quien ya está registrado en otra (su cédula ya existe)
    const [vinculando, setVinculando] = useState(false);
    const [errorVinculo, setErrorVinculo] = useState<string | undefined>();
    const form = useForm(VACIO);
    const borrador = useBorrador('usuarios', form, ['password', 'restablecer', 'foto', 'quitar_foto', 'arl', 'quitar_arl']);
    // El servidor avisa así que la cédula es de alguien de otra operación que se puede asignar a la propia
    const cedulaRegistrada = Boolean((form.errors as Record<string, string | undefined>).cedula_registrada);
    // Trabaja también donde quien edita no gestiona: lo que vale en todas partes no se cambia aquí
    const soloSuOperacion = Boolean(editando?.otrasOperaciones);

    useFocoPrimerError(form.errors, ORDEN_CAMPOS);

    const abrir = (usuario: FilaUsuario | null, boton: HTMLElement | null = null) => {
        setEditando(usuario);
        setOrigen(boton);
        setVerContrasena(false);
        setGenerada(false);
        form.clearErrors();
        borrador.abrir(
            usuario?.id ?? null,
            usuario
                ? {
                      nombres: usuario.nombres ?? '',
                      primer_apellido: usuario.primerApellido ?? '',
                      segundo_apellido: usuario.segundoApellido ?? '',
                      cedula: usuario.cedula ?? '',
                      cargo: usuario.cargo ?? '',
                      rh: usuario.rh ?? '',
                      eps: usuario.eps ?? '',
                      arl_entidad: usuario.arlEntidad ?? '',
                      telefono: usuario.telefono ?? '',
                      ciudad: usuario.ciudad ?? '',
                      fecha_nacimiento: usuario.fechaNacimiento ?? '',
                      fecha_ingreso: usuario.fechaIngreso ?? '',
                      acceso: usuario.acceso,
                      email: usuario.email ?? '',
                      rol_id: usuario.rolId ? String(usuario.rolId) : '',
                      foto: null,
                      quitar_foto: false,
                      arl: null,
                      quitar_arl: false,
                      password: '',
                      restablecer: false,
                  }
                : VACIO,
        );
        // Un borrador de antes no cambia lo que aquí no se edita
        if (usuario?.otrasOperaciones) {
            form.setData((d) => ({
                ...d,
                cedula: usuario.cedula ?? '',
                email: usuario.email ?? '',
                acceso: usuario.acceso,
                rol_id: usuario.rolId ? String(usuario.rolId) : '',
                password: '',
                restablecer: false,
            }));
        }
        setErrorVinculo(undefined);
        setAbierto(true);
    };

    // Lleva a Asignaciones con la persona ya registrada, para asignarla a la propia operación sin registrarla otra vez
    const vincular = () => {
        if (vinculando) return;
        router.post(
            route('asignaciones.vincular'),
            { cedula: form.data.cedula },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setVinculando(true),
                onSuccess: () => borrador.limpiar(),
                onError: (errores) => setErrorVinculo(errores.vincular_cedula),
                onFinish: () => setVinculando(false),
            },
        );
    };

    const guardar = () => {
        const opciones = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                borrador.limpiar();
                setAbierto(false);
            },
        };
        // Con una imagen al editar, el envío va como formulario con archivos, que PHP solo lee en POST: se marca como edición
        const conArchivoAlEditar = Boolean(editando && (form.data.foto || form.data.arl));
        form.transform((d) => (conArchivoAlEditar ? { ...d, _method: 'put' } : d));
        if (!editando) form.post(route('usuarios.store'), opciones);
        else if (conArchivoAlEditar) form.post(route('usuarios.update', editando.id), opciones);
        else form.put(route('usuarios.update', editando.id), opciones);
    };

    // El rol dice qué puede hacer en la plataforma
    const rolElegido = roles.find((r) => String(r.id) === form.data.rol_id);
    // Se ofrecen los roles activos que el propio rol cubre y, al editar, el que ya tiene
    const rolesFormulario = roles.filter((r) => (r.activo && r.asignable) || r.id === editando?.rolId);

    const generar = () => {
        form.setData('password', generarContrasena());
        setVerContrasena(true);
        setGenerada(true);
    };

    const botonNuevo = (texto: string) => (
        <Button onClick={() => abrir(null)} className="h-10 rounded-lg px-4 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            {texto}
        </Button>
    );

    // Con acceso y sin contraseña aún (nueva, o a quien antes no tenía acceso): la que se escriba o, en blanco, su cédula
    const pideContrasena = form.data.acceso && !(editando?.tieneContrasena && editando.acceso);
    // Al crearla, la cédula es obligatoria (con ella no se registra dos veces a la misma persona); al editar a alguien
    // registrado sin ella, solo si no tiene acceso. Con acceso entra con su correo o su cédula: el correo solo falta al
    // editar a alguien sin cédula
    const cedulaObligatoria = !editando || !form.data.acceso;
    const conCedula = form.data.cedula.trim() !== '';
    const correoObligatorio = Boolean(editando) && form.data.acceso && !conCedula;

    const acciones = puede('usuarios.crear') && (
        <div className="flex flex-wrap gap-2">
            <Button asChild variant="outline" className="h-10 rounded-lg px-4 font-semibold">
                <Link href={route('usuarios.importar')}>
                    <FileSpreadsheet className="size-4" aria-hidden="true" />
                    Importar desde Excel
                </Link>
            </Button>
            {botonNuevo('Nuevo usuario')}
        </div>
    );

    // Lo de cada persona: lo mismo en la tabla (desde 1024 px) y en los bloques (debajo). El estado solo se marca si está
    // inactiva: con todos activos, una columna de "Activo" no dice nada
    const persona = (u: FilaUsuario) => (
        <div className="flex items-center gap-3">
            {u.foto ? (
                // Decorativa: el nombre va al lado
                <img src={u.foto} alt="" loading="lazy" className="bg-muted size-9 shrink-0 rounded-xl object-cover object-[50%_20%]" />
            ) : (
                <Iniciales texto={u.nombre} className={u.esUsted ? 'bg-brand-coral text-brand-coral-foreground' : undefined} />
            )}
            <div className="min-w-0">
                <p className="text-foreground flex flex-wrap items-center gap-x-2 gap-y-0.5 font-semibold">
                    <span className="truncate" title={u.nombre}>
                        {u.nombre}
                    </span>
                    {u.esUsted && <span className="bg-secondary text-secondary-foreground rounded-full px-2 py-0.5 text-xs font-semibold">Tú</span>}
                    {!u.activo && <EstadoBadge activo={false} />}
                </p>
                <p className="text-muted-foreground truncate text-xs" title={u.email ?? undefined}>
                    {u.acceso ? (u.email ?? `C.C. ${u.cedula}`) : u.cedula ? `C.C. ${u.cedula} · solo carnet` : 'Solo carnet'}
                </p>
            </div>
        </div>
    );
    const rol = (u: FilaUsuario) => (
        <>
            <p className="truncate" title={u.rolNombre}>
                {u.rolNombre}
            </p>
            {u.cargo && u.cargo !== u.rolNombre && (
                <p className="text-muted-foreground truncate text-xs" title={u.cargo}>
                    {u.cargo}
                </p>
            )}
        </>
    );
    // Dónde presta el servicio y, debajo, sus líneas (en una sola columna: así caben las acciones a la vista)
    const donde = (u: FilaUsuario) => {
        const lineasSuyas = [...new Set(u.asignaciones.flatMap((a) => a.lineas))];
        // "Ditransa · TuGo — Supervisora" si allí tiene otro cargo que el suyo
        const conCargo = (a: FilaUsuario['asignaciones'][number]) => (a.cargo ? `${a.lugar} — ${a.cargo}` : a.lugar);
        return (
            <>
                {u.asignaciones.length === 0 ? (
                    <p className="text-muted-foreground text-xs">Sin asignación</p>
                ) : (
                    <p className="text-foreground truncate" title={u.asignaciones.map(conCargo).join(' / ')}>
                        {conCargo(u.asignaciones[0])}
                        {u.asignaciones.length > 1 && (
                            <span className="text-muted-foreground text-xs">
                                {' '}
                                y {u.asignaciones.length - 1 === 1 ? 'otra' : `${u.asignaciones.length - 1} más`}
                            </span>
                        )}
                    </p>
                )}
                {lineasSuyas.length > 0 ? (
                    <p className="text-muted-foreground line-clamp-2 text-xs leading-relaxed" title={lineasSuyas.join(', ')}>
                        {lineasSuyas.join(', ')}
                    </p>
                ) : (
                    u.todasLasLineas && <p className="text-muted-foreground text-xs">Todas las líneas (su rol las ve todas)</p>
                )}
            </>
        );
    };
    // Cómo entra: con su código inicial (aún sin contraseña), cuándo entró por última vez, nunca, o sin acceso
    const acceso = (u: FilaUsuario) =>
        !u.acceso ? (
            <span className="text-muted-foreground inline-flex items-center gap-1.5">
                <LockKeyhole className="size-3.5" aria-hidden="true" />
                Sin acceso
            </span>
        ) : u.contrasenaInicial ? (
            <CodigoInicial nombre={u.nombre} codigo={u.codigoInicial} />
        ) : u.ultimoAcceso ? (
            <span>
                Entró{' '}
                <time dateTime={u.ultimoAcceso} title={fechaHoraCompleta.format(new Date(u.ultimoAcceso))}>
                    {haceCuanto(u.ultimoAcceso)}
                </time>
            </span>
        ) : (
            <span className="text-muted-foreground">Nunca ha ingresado</span>
        );
    const enlacesDe = (u: FilaUsuario) => [
        { texto: 'Ver carnet', href: route('usuarios.carnet', u.id), icono: IdCard },
        ...(puede('asignaciones.ver') ? [{ texto: 'Asignaciones', href: route('asignaciones.index', { usuario: u.id }), icono: CalendarRange }] : []),
    ];
    const onEditarDe = (u: FilaUsuario) => (u.editable && puede('usuarios.editar') ? (boton: HTMLElement | null) => abrir(u, boton) : undefined);
    const accionesDe = (u: FilaUsuario, lugar?: 'pie') =>
        // Quien también trabaja donde no gestionas: en vez de desactivar o eliminar, una sola acción que dice lo que pasa.
        // El servidor la retira igual al eliminarla o al desactivarla: va por la que tu rol permite
        u.otrasOperaciones && !u.esUsted && u.editable && (puede('usuarios.eliminar') || puede('usuarios.estado')) ? (
            <AccionesRetiro
                nombre={u.nombre}
                url={puede('usuarios.eliminar') ? route('usuarios.destroy', u.id) : route('usuarios.estado', u.id)}
                metodo={puede('usuarios.eliminar') ? 'delete' : 'patch'}
                consecuencia={
                    'Terminan sus asignaciones en lo que gestionas (quedan en su historial) y sale de tu programación de los días por venir. Como también trabaja donde no gestionas, en lo demás sigue igual, con su acceso y su carnet.'
                }
                onEditar={onEditarDe(u)}
                enlaces={enlacesDe(u)}
                lugar={lugar}
            />
        ) : (
            <AccionesFila
                lugar={lugar}
                nombre={u.nombre}
                activo={u.activo}
                // Nadie se desactiva a sí mismo, ni toca a quien tiene más permisos que él. Quien también trabaja donde no
                // gestionas tiene arriba su propia acción: aquí no se activa, no se desactiva ni se elimina
                urlEstado={!u.esUsted && u.editable && puede('usuarios.estado') && !u.otrasOperaciones ? route('usuarios.estado', u.id) : undefined}
                onEditar={onEditarDe(u)}
                urlEliminar={
                    !u.esUsted && u.editable && puede('usuarios.eliminar') && !u.otrasOperaciones ? route('usuarios.destroy', u.id) : undefined
                }
                consecuenciaEliminar="Deja de verse y no puede entrar. Sus asignaciones terminan (siguen en su historial) y sale de la programación de los días por venir. Lo que hizo conserva su nombre."
                consecuencia={
                    u.acceso
                        ? 'Perderá el acceso de inmediato, incluso si tiene la sesión abierta, y su carnet dejará de estar vigente. Podrás activarla de nuevo cuando quieras.'
                        : 'Su carnet dejará de estar vigente: quien escanee el QR lo verá como no vigente. Podrás activarla de nuevo cuando quieras.'
                }
                enlaces={enlacesDe(u)}
            />
        );
    // En el teléfono, los filtros que no son la búsqueda van plegados (se cuentan los que están puestos)
    const filtrosPuestos = [valores.rol, valores.linea, valores.estado, valores.acceso].filter(Boolean).length;

    type CampoChip = 'empresa' | 'sede' | 'sucursal';
    const chips: { campo: CampoChip; texto: string }[] = [
        contexto.empresa && { campo: 'empresa' as const, texto: `Empresa: ${contexto.empresa}` },
        contexto.sede && { campo: 'sede' as const, texto: `Sede: ${contexto.sede}` },
        contexto.sucursal && { campo: 'sucursal' as const, texto: `Sucursal: ${contexto.sucursal}` },
    ].filter((c): c is { campo: CampoChip; texto: string } => Boolean(c));
    const soloUnChip = chips.length === 1 && !valores.q && !valores.rol && !valores.estado && !valores.acceso && !valores.linea;

    return (
        <AppLayout>
            <Head title="Usuarios" />

            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Usuarios"
                    descripcion="Todo el personal, con su rol, su carnet y su ARL. Entrar a la plataforma es opcional: hay quien solo tiene su carnet."
                    accion={total > 0 && acciones}
                />

                {total === 0 ? (
                    <EstadoVacio
                        icono={UsersRound}
                        titulo="Aún no hay usuarios"
                        texto="Registra a cada persona con su rol y su carnet, o importa el Excel del personal. Después la asignas a las empresas donde presta el servicio."
                        accion={acciones}
                    />
                ) : (
                    <>
                        <BarraFiltros
                            resumen={
                                usuarios.total
                                    ? `${usuarios.total} ${usuarios.total === 1 ? 'usuario' : 'usuarios'}`
                                    : 'Ningún usuario coincide con los filtros.'
                            }
                            soloAnunciar={usuarios.total === 0}
                            activos={activos && !soloUnChip}
                            onLimpiar={limpiar}
                            idBusqueda="buscar-usuarios"
                        >
                            <CampoBusqueda
                                id="buscar-usuarios"
                                etiqueta="Buscar usuarios"
                                placeholder="Buscar por nombre, cédula o correo"
                                valor={valores.q}
                                onCambio={(v) => cambiar('q', v, { inmediato: false })}
                            />
                            <button
                                type="button"
                                onClick={() => setVerFiltros((v) => !v)}
                                aria-expanded={verFiltros}
                                aria-controls="filtros-usuarios"
                                className="border-input bg-card focus-visible:border-ring focus-visible:ring-ring/25 flex h-10 items-center justify-between rounded-lg border px-3 text-sm font-medium focus-visible:ring-[3px] focus-visible:outline-hidden sm:hidden"
                            >
                                {filtrosPuestos ? `Filtros (${filtrosPuestos})` : 'Más filtros'}
                                <ChevronDown className={cn('size-4 transition-transform', verFiltros && 'rotate-180')} aria-hidden="true" />
                            </button>
                            <div id="filtros-usuarios" className={cn('flex flex-col gap-2.5 sm:contents', !verFiltros && 'hidden')}>
                                <FiltroLista
                                    id="filtro-rol"
                                    etiqueta="Rol"
                                    valor={valores.rol}
                                    onCambio={(v) => cambiar('rol', v)}
                                    opciones={[
                                        { valor: '', texto: 'Todos los roles' },
                                        ...roles.map((r) => ({ valor: String(r.id), texto: r.nombre })),
                                    ]}
                                />
                                <FiltroLista
                                    id="filtro-linea"
                                    etiqueta="Línea de servicio"
                                    valor={valores.linea}
                                    onCambio={(v) => cambiar('linea', v)}
                                    className="sm:w-60"
                                    opciones={[
                                        { valor: '', texto: 'Todas las líneas' },
                                        ...lineas.map((l) => ({ valor: String(l.id), texto: l.nombre })),
                                    ]}
                                />
                                <FiltroLista
                                    id="filtro-estado"
                                    etiqueta="Estado"
                                    valor={valores.estado}
                                    onCambio={(v) => cambiar('estado', v)}
                                    opciones={[
                                        { valor: '', texto: 'Activos e inactivos' },
                                        { valor: 'activos', texto: 'Solo activos' },
                                        { valor: 'inactivos', texto: 'Solo inactivos' },
                                    ]}
                                />
                                <FiltroLista
                                    id="filtro-acceso"
                                    etiqueta="Acceso a la plataforma"
                                    valor={valores.acceso}
                                    onCambio={(v) => cambiar('acceso', v)}
                                    opciones={[
                                        { valor: '', texto: 'Con y sin acceso' },
                                        { valor: 'con', texto: 'Entran a la plataforma' },
                                        { valor: 'sin', texto: 'Solo carnet (sin acceso)' },
                                        { valor: 'codigo', texto: 'Con código inicial por entregar' },
                                    ]}
                                />
                            </div>
                            {chips.map((c) => (
                                <span
                                    key={c.campo}
                                    className="bg-secondary text-secondary-foreground inline-flex h-10 items-center gap-1 rounded-lg pr-1 pl-3 text-sm font-medium"
                                >
                                    {c.texto}
                                    <button
                                        type="button"
                                        onClick={() => {
                                            // El chip desaparece: el foco pasa a la búsqueda
                                            document.getElementById('buscar-usuarios')?.focus();
                                            cambiar(c.campo, '');
                                        }}
                                        className="hover:bg-background/70 focus-visible:ring-ring flex size-8 items-center justify-center rounded-md focus-visible:ring-2 focus-visible:outline-hidden"
                                    >
                                        <X className="size-4" aria-hidden="true" />
                                        <span className="sr-only">Quitar filtro {c.texto}</span>
                                    </button>
                                </span>
                            ))}
                        </BarraFiltros>

                        {usuarios.data.length === 0 ? (
                            <SinResultados texto="Ningún usuario coincide con los filtros." />
                        ) : (
                            <>
                                {/* Desde 1024 px, la tabla; debajo, un bloque por persona (nada se desplaza de lado) */}
                                <div className="hidden lg:block">
                                    {/* Las acciones a la vista (con el ⋯ de Ver carnet y Asignaciones). Con mouse, la suma de los porcentajes
                                        deja su ancho fijo dentro del mínimo (80% ≤ 1 − 188 ÷ 940); con el dedo la columna crece y Tabla
                                        suma ese extra al mínimo (por eso aquí va solo el de mouse) */}
                                    <Tabla
                                        titulo="Usuarios de la plataforma"
                                        minimo="min-w-[940px]"
                                        columnas={['27%', '17%', '23%', '13%', ANCHO_ACCIONES_CON_MAS]}
                                    >
                                        <thead className="text-muted-foreground border-b">
                                            <tr>
                                                <th scope="col" className={claseTh}>
                                                    Usuario
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Rol
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Dónde presta el servicio
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Acceso
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    <span className="sr-only">Acciones</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {usuarios.data.map((u) => (
                                                <FilaTabla key={u.id} activo={u.activo}>
                                                    <th scope="row" className={cn(claseTd, 'font-normal')}>
                                                        {persona(u)}
                                                    </th>
                                                    <td className={claseTd}>{rol(u)}</td>
                                                    <td className={claseTd}>{donde(u)}</td>
                                                    <td className={cn(claseTd, 'text-xs')}>{acceso(u)}</td>
                                                    <td className={claseTd}>{accionesDe(u)}</td>
                                                </FilaTabla>
                                            ))}
                                        </tbody>
                                    </Tabla>
                                </div>
                                <ListaBloques titulo="Usuarios de la plataforma">
                                    {usuarios.data.map((u) => (
                                        <FilaBloque key={u.id} activo={u.activo}>
                                            {persona(u)}
                                            <DatosBloque
                                                datos={[
                                                    ['Rol', rol(u)],
                                                    ['Dónde', donde(u)],
                                                    ['Acceso', <span className="text-xs">{acceso(u)}</span>],
                                                ]}
                                            />
                                            {accionesDe(u, 'pie')}
                                        </FilaBloque>
                                    ))}
                                </ListaBloques>
                            </>
                        )}

                        <Paginacion pagina={usuarios} nombre="usuarios" />
                    </>
                )}
            </div>

            <FormularioLateral
                abierto={abierto}
                onCambio={setAbierto}
                titulo={editando ? 'Editar usuario' : 'Nuevo usuario'}
                descripcion={
                    editando
                        ? `Actualiza los datos de ${editando.nombre}.`
                        : 'Sus datos, su rol y su carnet. Si debe entrar a la plataforma, dale acceso con su correo y una contraseña.'
                }
                onEnviar={guardar}
                procesando={form.processing}
                textoEnviar={editando ? 'Guardar cambios' : 'Crear usuario'}
                recuperado={borrador.recuperado}
                onDescartar={borrador.descartar}
                focoAlCerrar={origen}
            >
                {soloSuOperacion && (
                    <p className="bg-secondary/60 text-secondary-foreground flex items-start gap-3 rounded-xl px-4 py-3 text-sm">
                        <Info className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>
                            {editando?.nombre} también trabaja donde no gestionas. Aquí corriges sus datos, su foto y su ARL; su cédula, su rol, su
                            acceso, su correo y su contraseña los cambia quien gestiona todas sus operaciones.
                        </span>
                    </p>
                )}

                <Campo id="nombres" etiqueta="Nombres" requerido error={form.errors.nombres}>
                    <Input
                        {...propsCampo('nombres', form.errors.nombres)}
                        required
                        autoComplete="off"
                        placeholder="Ej.: Ana María"
                        value={form.data.nombres}
                        onChange={(e) => form.setData('nombres', e.target.value)}
                        className="h-10 rounded-lg"
                    />
                </Campo>

                <div className="grid gap-4 sm:grid-cols-2">
                    <Campo id="primer_apellido" etiqueta="Primer apellido" requerido error={form.errors.primer_apellido}>
                        <Input
                            {...propsCampo('primer_apellido', form.errors.primer_apellido)}
                            required
                            autoComplete="off"
                            value={form.data.primer_apellido}
                            onChange={(e) => form.setData('primer_apellido', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                    <Campo id="segundo_apellido" etiqueta="Segundo apellido" error={form.errors.segundo_apellido}>
                        <Input
                            {...propsCampo('segundo_apellido', form.errors.segundo_apellido)}
                            autoComplete="off"
                            value={form.data.segundo_apellido}
                            onChange={(e) => form.setData('segundo_apellido', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                </div>

                {/* Van en el carnet */}
                <div className="grid gap-4 sm:grid-cols-2">
                    <Campo
                        id="cedula"
                        etiqueta="Cédula"
                        requerido={cedulaObligatoria}
                        ayuda="Solo los números. Con ella se reconocen sus entregas de Drivin."
                        error={form.errors.cedula}
                    >
                        <Input
                            {...propsCampo('cedula', form.errors.cedula, 'cedula-ayuda')}
                            required={cedulaObligatoria}
                            inputMode="numeric"
                            autoComplete="off"
                            placeholder="Ej.: 1144123456"
                            value={form.data.cedula}
                            readOnly={soloSuOperacion}
                            onChange={(e) => form.setData('cedula', e.target.value)}
                            className="read-only:bg-muted/50 h-10 rounded-lg tabular-nums"
                        />
                    </Campo>
                    <Campo id="cargo" etiqueta="Cargo" requerido ayuda="Como aparece en el carnet." error={form.errors.cargo}>
                        <Input
                            {...propsCampo('cargo', form.errors.cargo, 'cargo-ayuda')}
                            required
                            autoComplete="off"
                            placeholder="Ej.: Auxiliar logístico"
                            maxLength={60}
                            value={form.data.cargo}
                            onChange={(e) => form.setData('cargo', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                </div>

                {/* Su cédula ya está registrada en otra operación (lo dice el error de la cédula): en vez de registrarla
                    otra vez, se asigna a la propia. Solo se sabe su nombre al confirmarla en Asignaciones */}
                {cedulaRegistrada && (
                    <div className="grid gap-1.5">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={vincular}
                            aria-disabled={vinculando || undefined}
                            aria-describedby={errorVinculo ? 'cedula-error vincular-error' : 'cedula-error'}
                            className="h-10 w-fit rounded-lg px-4 font-semibold"
                        >
                            <CalendarRange className="size-4" aria-hidden="true" />
                            Asignarla a tu operación
                        </Button>
                        <InputError id="vincular-error" message={errorVinculo} />
                    </div>
                )}

                {/* También van en el carnet, donde antes iba el correo */}
                <div className="grid gap-4 sm:grid-cols-[7.5rem_minmax(0,1fr)_minmax(0,1fr)]">
                    <Campo id="rh" etiqueta="RH" error={form.errors.rh}>
                        <Selector
                            {...propsCampo('rh', form.errors.rh)}
                            valor={form.data.rh}
                            onCambio={(v) => form.setData('rh', v)}
                            placeholder="Elige"
                            opciones={['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'].map((g) => ({ valor: g, texto: g }))}
                        />
                    </Campo>
                    <Campo id="eps" etiqueta="EPS" error={form.errors.eps}>
                        <Input
                            {...propsCampo('eps', form.errors.eps)}
                            autoComplete="off"
                            placeholder="Ej.: Nueva EPS"
                            maxLength={80}
                            value={form.data.eps}
                            onChange={(e) => form.setData('eps', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                    <Campo id="arl_entidad" etiqueta="ARL" error={form.errors.arl_entidad}>
                        <Input
                            {...propsCampo('arl_entidad', form.errors.arl_entidad)}
                            autoComplete="off"
                            placeholder="Ej.: SURA"
                            maxLength={80}
                            value={form.data.arl_entidad}
                            onChange={(e) => form.setData('arl_entidad', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <Campo id="telefono" etiqueta="Teléfono" error={form.errors.telefono}>
                        <Input
                            {...propsCampo('telefono', form.errors.telefono)}
                            type="tel"
                            inputMode="tel"
                            autoComplete="off"
                            value={form.data.telefono}
                            onChange={(e) => form.setData('telefono', e.target.value)}
                            className="h-10 rounded-lg tabular-nums"
                        />
                    </Campo>
                    <Campo id="ciudad" etiqueta="Ciudad" error={form.errors.ciudad}>
                        <Input
                            {...propsCampo('ciudad', form.errors.ciudad)}
                            autoComplete="off"
                            placeholder="Ej.: Cali"
                            maxLength={80}
                            value={form.data.ciudad}
                            onChange={(e) => form.setData('ciudad', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                    <Campo id="fecha_nacimiento" etiqueta="Fecha de nacimiento" error={form.errors.fecha_nacimiento}>
                        <Input
                            {...propsCampo('fecha_nacimiento', form.errors.fecha_nacimiento)}
                            type="date"
                            value={form.data.fecha_nacimiento}
                            onChange={(e) => form.setData('fecha_nacimiento', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                    <Campo id="fecha_ingreso" etiqueta="Fecha de ingreso" error={form.errors.fecha_ingreso}>
                        <Input
                            {...propsCampo('fecha_ingreso', form.errors.fecha_ingreso)}
                            type="date"
                            value={form.data.fecha_ingreso}
                            onChange={(e) => form.setData('fecha_ingreso', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                </div>

                <Campo
                    id="rol_id"
                    etiqueta="Rol"
                    requerido
                    ayuda={
                        rolElegido
                            ? `${rolElegido.resumen} · ${rolElegido.alcance}. Sus permisos se cambian en la sección Roles.`
                            : 'Su rol dentro de la empresa. Los roles y sus permisos se crean en la sección Roles.'
                    }
                    error={form.errors.rol_id}
                >
                    <Selector
                        {...propsCampo('rol_id', form.errors.rol_id, 'rol_id-ayuda')}
                        disabled={soloSuOperacion}
                        valor={form.data.rol_id}
                        onCambio={(v) => form.setData('rol_id', v)}
                        placeholder="Elige el rol"
                        opciones={rolesFormulario.map((r) => ({
                            valor: String(r.id),
                            texto: r.activo ? r.nombre : `${r.nombre} (inactivo)`,
                            // Lo que permite, en corto
                            detalle: r.resumen,
                        }))}
                    />
                </Campo>

                {/* Dónde presta el servicio va aparte, en Asignaciones */}
                <p className="bg-secondary/60 text-secondary-foreground flex items-start gap-3 rounded-xl px-4 py-3 text-sm">
                    <CalendarRange className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <span>
                        {editando
                            ? 'Sus empresas, sedes, sucursales y líneas de servicio se cambian en Asignaciones.'
                            : 'Después de crearla, la asignas a las empresas donde presta el servicio, con sus líneas y su periodo.'}
                    </span>
                </p>

                <CampoImagen
                    id="foto"
                    etiqueta="Foto para el carnet"
                    ayuda="De frente y con fondo blanco o sin fondo (PNG transparente). Con ella la plataforma arma el carnet."
                    error={form.errors.foto}
                    archivo={form.data.foto}
                    actual={editando?.foto ?? null}
                    quitar={form.data.quitar_foto}
                    descripcion={`Foto de ${editando?.nombre ?? ([form.data.nombres, form.data.primer_apellido].filter(Boolean).join(' ') || 'la persona')}`}
                    onArchivo={(archivo) => form.setData('foto', archivo)}
                    onQuitar={(quitar) => form.setData('quitar_foto', quitar)}
                />

                <CampoDocumento
                    id="arl"
                    etiqueta="Certificado de ARL"
                    ayuda="PDF o imagen. Se muestra a quien escanee el QR del carnet."
                    error={form.errors.arl}
                    archivo={form.data.arl}
                    actual={editando?.arl ?? null}
                    actualEsPdf={editando?.arlEsPdf ?? false}
                    quitar={form.data.quitar_arl}
                    nombre="la ARL"
                    onArchivo={(archivo) => form.setData('arl', archivo)}
                    onQuitar={(quitar) => form.setData('quitar_arl', quitar)}
                />

                {/* Entrar a la plataforma es opcional: sin acceso tiene su carnet, pero no correo ni contraseña para ingresar */}
                <fieldset className="grid gap-4 rounded-xl border p-4">
                    <legend className="px-1 text-sm font-semibold">Acceso a la plataforma</legend>
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="acceso"
                            disabled={soloSuOperacion}
                            checked={form.data.acceso}
                            onCheckedChange={(v) => form.setData('acceso', v === true)}
                            aria-describedby={form.errors.acceso ? 'acceso-ayuda acceso-error' : 'acceso-ayuda'}
                            aria-invalid={form.errors.acceso ? true : undefined}
                            className="mt-0.5"
                        />
                        <div className="grid gap-1">
                            <label htmlFor="acceso" className="cursor-pointer text-sm leading-none font-medium">
                                Puede entrar a la plataforma
                            </label>
                            <p id="acceso-ayuda" className="text-muted-foreground text-xs">
                                {form.data.acceso
                                    ? 'Ingresa con su correo o su cédula y su contraseña, y ve lo que su rol le permite.'
                                    : 'Solo tiene su carnet: no ingresa ni puede pedir una contraseña.'}
                            </p>
                            <InputError id="acceso-error" message={form.errors.acceso} />
                        </div>
                    </div>

                    <Campo
                        id="email"
                        etiqueta={correoObligatorio ? 'Correo electrónico' : 'Correo electrónico (opcional)'}
                        requerido={correoObligatorio}
                        ayuda={form.data.acceso && !correoObligatorio ? 'Sin correo, ingresa con su cédula.' : undefined}
                        error={form.errors.email}
                    >
                        <Input
                            {...propsCampo('email', form.errors.email, form.data.acceso && !correoObligatorio ? 'email-ayuda' : undefined)}
                            type="email"
                            required={correoObligatorio}
                            autoComplete="off"
                            spellCheck={false}
                            readOnly={soloSuOperacion}
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            className="read-only:bg-muted/50 h-10 rounded-lg"
                        />
                    </Campo>

                    {form.data.acceso && !soloSuOperacion && (
                        <Campo
                            id="password"
                            etiqueta={pideContrasena ? 'Contraseña' : 'Nueva contraseña'}
                            ayuda={
                                pideContrasena
                                    ? 'En blanco, recibe un código inicial (lo ves en la lista) para entrar y crear su contraseña. O escribe una y compártela por un medio seguro.'
                                    : 'Déjala en blanco para conservar la actual.'
                            }
                            error={form.errors.password}
                        >
                            <PasswordInput
                                {...propsCampo('password', form.errors.password, 'password-ayuda')}
                                autoComplete="new-password"
                                placeholder="Mínimo 8 caracteres"
                                value={form.data.password}
                                onChange={(e) => {
                                    form.setData('password', e.target.value);
                                    setGenerada(false);
                                }}
                                visible={verContrasena}
                                onVisibleChange={setVerContrasena}
                                // Monoespaciada solo para lo escrito: distingue l, I y 1 al dictarla; el texto guía queda normal
                                className={cn('h-10 rounded-lg', form.data.password && 'font-mono')}
                            />
                            <div className="flex items-center justify-between gap-3">
                                <button
                                    type="button"
                                    onClick={generar}
                                    className="text-primary focus-visible:ring-ring inline-flex w-fit items-center gap-1.5 rounded-md text-xs font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
                                >
                                    <Sparkles weight="bold" className="size-3.5" aria-hidden="true" />
                                    Generar una segura
                                </button>
                                <span role="status" className="text-good text-xs font-medium">
                                    {generada ? 'Contraseña generada: cópiala antes de guardar.' : ''}
                                </span>
                            </div>
                        </Campo>
                    )}

                    {/* Si olvidó la contraseña y no tiene correo para restablecerla: un código inicial nuevo */}
                    {form.data.acceso && !pideContrasena && !form.data.password && !soloSuOperacion && (
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="restablecer"
                                checked={form.data.restablecer}
                                onCheckedChange={(v) => form.setData('restablecer', v === true)}
                                aria-describedby="restablecer-ayuda"
                                className="mt-0.5"
                            />
                            <div className="grid gap-1">
                                <label htmlFor="restablecer" className="cursor-pointer text-sm leading-none font-medium">
                                    Darle un código inicial nuevo
                                </label>
                                <p id="restablecer-ayuda" className="text-muted-foreground text-xs">
                                    Su contraseña deja de servir; con el código entra y crea una nueva. Útil si la olvidó y no tiene correo.
                                </p>
                            </div>
                        </div>
                    )}
                </fieldset>
            </FormularioLateral>
        </AppLayout>
    );
}
