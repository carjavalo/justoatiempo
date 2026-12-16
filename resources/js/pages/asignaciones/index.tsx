import { BotonFila, ConfirmarEliminar, elementoEnfocado, enfocarPrimero, recordarRetorno, type RetornoFoco } from '@/components/admin/acciones';
import { Campo } from '@/components/admin/campo';
import { BarraFiltros, CampoBusqueda, FiltroLista, useFiltros } from '@/components/admin/filtros';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import { OpcionesRadio } from '@/components/admin/opciones-radio';
import {
    claseFocoLista,
    contenedorModulo,
    EncabezadoModulo,
    EstadoVacio,
    Iniciales,
    Paginacion,
    propsLista,
    SinResultados,
} from '@/components/admin/piezas';
import { ArrowRight, CalendarClock, CalendarRange, Info, MapPinned, Pencil, Plus, Trash2, Undo2, UsersRound } from '@/components/iconos';
import InputError from '@/components/input-error';
import { Selector } from '@/components/selector';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useBorrador } from '@/hooks/use-borrador';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { aFecha, fmt } from '@/lib/formato';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { iconoLinea } from '@/lib/iconos-linea';
import { cn } from '@/lib/utils';
import { type Paginado } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type RefObject } from 'react';

type Estado = 'vigente' | 'programada' | 'terminada';

interface Asignacion {
    id: number;
    empresaId: number | null;
    empresa: string | null;
    sedeId: number | null;
    sede: string | null;
    sucursalId: number | null;
    sucursal: string | null;
    /** Su cargo en este lugar; vacío: el de la persona. */
    cargo: string | null;
    /** Si aquí gestiona según su rol; si no, solo trabaja aquí. */
    gestiona: boolean;
    lineas: { id: number; slug: string; nombre: string; icono: string | null }[];
    /** Las líneas que quien mira no gestiona: las ve, pero no las cambia (siguen como están al editar, terminar o trasladar). */
    ajenas: number[];
    fechaInicio: string;
    fechaFin: string | null;
    duracion: string;
    cantidad: number | null;
    duracionTexto: string;
    estado: Estado;
    /** Ya empezó (antes de hoy): su lugar no se edita, se traslada; terminarla la deja hasta ayer. Si no, se quita. */
    empezada: boolean;
    /** Se puede eliminar: aún no empieza o se creó hoy (un error de captura). La que ya corrió se termina. */
    eliminable: boolean;
    /** Si quien mira puede editarla y terminarla. */
    editable: boolean;
}

/** Alcance del rol de la persona: si gestiona según sus asignaciones ('asignacion'), lo ve todo o solo lo suyo. */
type AlcanceRol = 'todo' | 'asignacion' | 'propio';

interface Persona {
    id: number;
    nombre: string;
    cargo: string;
    rol: string;
    alcance: AlcanceRol;
    activo: boolean;
    foto: string | null;
    /** Si quien mira puede asignarla (a quien cubre su rol y nunca a sí mismo, salvo quien lo ve todo). */
    asignable: boolean;
    asignaciones: Asignacion[];
}

interface Opcion {
    id: number;
    nombre: string;
    activo: boolean;
}

interface Props {
    personas: Paginado<Persona>;
    filtros: { q: string; empresa: string; linea: string; estado: string; usuario: string };
    resumen: { vigentes: number; programadas: number; terminanPronto: number; sinAsignacion: number };
    opciones: {
        /**
         * `detalle`: su cargo (o su rol, si no tiene). `gestiona`: la función con que arranca una asignación nueva (no,
         * si también trabaja donde quien asigna no gestiona; un servidor anterior no la enviaba).
         */
        personas: { id: number; nombre: string; detalle: string; rol: string; alcance: AlcanceRol; gestiona?: boolean }[];
        empresas: (Opcion & { lineas: number[] })[];
        sedes: (Opcion & { empresaId: number })[];
        sucursales: (Opcion & { ciudad: string; sedeId: number | null })[];
        /** Una línea inactiva solo se muestra en la asignación que ya la tiene. */
        lineas: { id: number; slug: string; nombre: string; icono: string | null; activa: boolean }[];
        /** Si puede asignar a toda una línea, sin empresa. */
        sinEmpresa: boolean;
        duraciones: { valor: string; texto: string }[];
    };
    empresasFiltro: { id: number; nombre: string }[];
    /**
     * Recién encontrada por su cédula: alguien ya registrado en otra operación, para asignarla a la propia. Su nombre,
     * para confirmar que es ella, y su rol, para explicar su función aquí (nada de dónde trabaja).
     */
    vinculo: Vinculada | null;
}

/** La persona encontrada por su cédula (un servidor anterior solo enviaba id y nombre). */
interface Vinculada {
    id: number;
    nombre: string;
    rol?: string;
    alcance?: AlcanceRol;
}

/** Lo que se hace en el formulario: una asignación nueva, cambiar una o trasladarla a otro lugar. */
type Modo = 'editar' | 'trasladar';
interface Objetivo {
    persona: Persona;
    asignacion: Asignacion;
}

const hoy = () => iso(new Date());

const VACIO = {
    usuario_id: '',
    empresa_id: '',
    sede_id: '',
    sucursal_id: '',
    cargo: '',
    gestiona: true,
    lineas: [] as number[],
    fecha_inicio: hoy(),
    duracion: 'indefinida',
    duracion_cantidad: '',
    fecha_fin: '',
    trasladar: false,
    traslado_desde: '',
    motivo: '',
};
const ORDEN_CAMPOS = [
    'usuario_id',
    'empresa_id',
    'sede_id',
    'sucursal_id',
    'traslado_desde',
    'cargo',
    'gestiona',
    'lineas',
    'fecha_inicio',
    'motivo',
    'duracion',
    'duracion_cantidad',
    'fecha_fin',
];
const plural = (n: number, uno: string, varios: string) => `${n} ${n === 1 ? uno : varios}`;
function iso(d: Date) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
/** Un día antes o después de una fecha (YYYY-MM-DD). */
const masDias = (fecha: string, dias: number) => {
    const d = aFecha(fecha);
    d.setDate(d.getDate() + dias);
    return iso(d);
};

/** Fecha de fin según la duración, igual que el servidor (contando el día de inicio). */
function calcularFin(inicio: string, duracion: string, cantidad: number, fin: string): string | null {
    if (!inicio) return null;
    const d = aFecha(inicio);
    const n = Math.max(1, cantidad || 1);
    switch (duracion) {
        case 'dias':
            d.setDate(d.getDate() + n - 1);
            return iso(d);
        case 'semanas':
            d.setDate(d.getDate() + n * 7 - 1);
            return iso(d);
        case 'meses': {
            const dia = d.getDate();
            d.setDate(1);
            d.setMonth(d.getMonth() + n);
            // Sin desbordar: el 31 de enero + 1 mes es el 28 (o 29) de febrero
            d.setDate(Math.min(dia, new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate()));
            d.setDate(d.getDate() - 1);
            return iso(d);
        }
        case 'fechas':
            return fin || null;
        default:
            return null;
    }
}

const diasEntre = (a: string, b: string) => Math.round((aFecha(b).getTime() - aFecha(a).getTime()) / 86_400_000);

/** "Ditransa · TuGo · Cali Sur" (sin empresa: "Toda la línea"). */
const lugarDe = (a: Pick<Asignacion, 'empresa' | 'sede' | 'sucursal'>) =>
    [a.empresa ?? 'Toda la línea', a.sede, a.sucursal].filter(Boolean).join(' · ');

/** "«Aseo general»" o "«Aseo general» y «Mantenimiento»": las líneas que quien mira no gestiona. */
function nombresAjenas(a: Asignacion) {
    const nombres = a.lineas.filter((l) => a.ajenas.includes(l.id)).map((l) => `«${l.nombre}»`);
    return nombres.length > 1 ? `${nombres.slice(0, -1).join(', ')} y ${nombres.at(-1)}` : (nombres[0] ?? '');
}

const ESTADOS: Record<Estado, { texto: string; clase: string; punto: string }> = {
    vigente: { texto: 'Vigente', clase: 'bg-good-soft text-good', punto: 'bg-good' },
    programada: { texto: 'Programada', clase: 'bg-secondary text-secondary-foreground', punto: 'bg-primary' },
    terminada: { texto: 'Terminada', clase: 'bg-muted text-muted-foreground', punto: 'bg-muted-foreground/60' },
};

const FUNCIONES = [
    {
        valor: 'si',
        texto: 'Gestiona según su rol',
        ayuda: 'Lo que su rol le permite (programar, registrar novedades, revisar entregas…) aplica también aquí.',
    },
    { valor: 'no', texto: 'Solo trabaja aquí', ayuda: 'Presta el servicio aquí, pero no gestiona este lugar: no ve ni cambia lo de los demás.' },
] as const;

/** Por qué la función no cambia nada con su rol de hoy (solo cuenta con un rol que gestiona según sus asignaciones). */
function notaFuncion(rol: string, alcance: AlcanceRol | undefined) {
    if (alcance === 'propio') return `Su rol, ${rol}, solo ve lo suyo: hoy esto no cambia lo que ve. Cuenta si pasa a un rol que gestiona.`;
    if (alcance === 'todo') return `Su rol, ${rol}, ve toda la operación: hoy esto no cambia lo que ve.`;
    return null;
}

export default function Asignaciones({ personas, filtros, resumen, opciones, empresasFiltro, vinculo }: Props) {
    const puede = usePuede();
    const { valores, cambiar, limpiar, activos } = useFiltros(route('asignaciones.index'), filtros);
    const [abierto, setAbierto] = useState(false);
    const [editando, setEditando] = useState<(Objetivo & { modo: Modo }) | null>(null);
    const [origen, setOrigen] = useState<HTMLElement | null>(null);
    // Qué se confirma (terminar o eliminar) y sobre cuál. La asignación se conserva al cerrar: el diálogo la sigue
    // nombrando mientras se va
    const [confirmando, setConfirmando] = useState<{ accion: 'terminar' | 'eliminar'; abierta: boolean } & Objetivo>();
    // El botón que abrió la confirmación: al cancelar, el foco vuelve ahí
    const origenAccion = useRef<HTMLElement | null>(null);
    const confirmar = (accion: 'terminar' | 'eliminar', objetivo: Objetivo, boton: HTMLElement | null) => {
        origenAccion.current = boton;
        setConfirmando({ accion, abierta: true, ...objetivo });
    };
    const cerrarConfirmacion = () => setConfirmando((c) => c && { ...c, abierta: false });
    const form = useForm(VACIO);
    const borrador = useBorrador('asignaciones', form);
    // Si se llegó desde la revisión de una carga de Drivin, se regresa a ella
    const cargaOrigen = new URLSearchParams(typeof window === 'undefined' ? '' : window.location.search).get('carga');

    useFocoPrimerError(form.errors, ORDEN_CAMPOS);

    // Alguien ya registrado en otra operación, encontrado por su cédula exacta: no está en la lista de personas, se
    // confirma por su nombre y se le crea una asignación en la operación propia
    const [vinculada, setVinculada] = useState<Vinculada | null>(null);
    const [buscandoCedula, setBuscandoCedula] = useState(false);
    const [cedula, setCedula] = useState('');
    const [errorCedula, setErrorCedula] = useState<string | undefined>();
    const [procesandoCedula, setProcesandoCedula] = useState(false);

    // La función con que arranca su asignación nueva: si también trabaja donde no gestionas, «Solo trabaja aquí»
    const gestionaAlElegir = (usuarioId: string) => opciones.personas.find((p) => String(p.id) === usuarioId)?.gestiona ?? VACIO.gestiona;

    const abrirNueva = (personaId: number | null, boton: HTMLElement | null = null) => {
        setEditando(null);
        setOrigen(boton);
        form.clearErrors();
        const usuarioId = personaId ? String(personaId) : '';
        borrador.abrir(personaId ? `nueva-${personaId}` : null, {
            ...VACIO,
            fecha_inicio: hoy(),
            usuario_id: usuarioId,
            gestiona: gestionaAlElegir(usuarioId),
        });
        setVinculada(null);
        setBuscandoCedula(false);
        setCedula('');
        setErrorCedula(undefined);
        setAbierto(true);
    };

    const buscarCedula = () => {
        if (procesandoCedula) return;
        router.post(
            route('asignaciones.vincular'),
            { cedula },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcesandoCedula(true),
                onSuccess: () => setErrorCedula(undefined),
                onError: (errores) => setErrorCedula(errores.vincular_cedula),
                onFinish: () => setProcesandoCedula(false),
            },
        );
    };

    // Encontrada (desde aquí o desde Usuarios, al registrar una cédula que ya existía): el formulario queda con ella y el
    // foco pasa a la empresa, lo siguiente por elegir. Trabaja también donde no gestionas: aquí arranca en «Solo trabaja
    // aquí» (darle la gestión es una decisión aparte)
    useEffect(() => {
        if (!vinculo || !puede('asignaciones.crear')) return;
        if (!abierto || editando) abrirNueva(null);
        form.setData((d) => ({ ...d, usuario_id: String(vinculo.id), gestiona: false }));
        setVinculada(vinculo);
        window.requestAnimationFrame(() => document.getElementById('empresa_id')?.focus());
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [vinculo]);

    const elegirOtra = () => {
        setVinculada(null);
        form.setData((d) => ({ ...d, usuario_id: '', gestiona: VACIO.gestiona }));
        window.requestAnimationFrame(() => document.getElementById('usuario_id')?.focus());
    };

    /** Lo que ya tiene la asignación, para el formulario (sin las líneas que quien edita no gestiona). */
    const datosDe = (persona: Persona, a: Asignacion) => ({
        ...VACIO,
        usuario_id: String(persona.id),
        empresa_id: a.empresaId ? String(a.empresaId) : '',
        sede_id: a.sedeId ? String(a.sedeId) : '',
        sucursal_id: a.sucursalId ? String(a.sucursalId) : '',
        cargo: a.cargo ?? '',
        gestiona: a.gestiona,
        lineas: a.lineas.filter((l) => !a.ajenas.includes(l.id)).map((l) => l.id),
        fecha_inicio: a.fechaInicio,
        duracion: a.duracion,
        duracion_cantidad: a.cantidad ? String(a.cantidad) : '',
        fecha_fin: a.duracion === 'fechas' ? (a.fechaFin ?? '') : '',
    });

    const abrirEdicion = (persona: Persona, a: Asignacion, boton: HTMLElement | null) => {
        setEditando({ persona, asignacion: a, modo: 'editar' });
        setOrigen(boton);
        form.clearErrors();
        borrador.abrir(a.id, datosDe(persona, a));
        setAbierto(true);
    };

    /**
     * Trasladar: elegir el lugar nuevo y desde cuándo. Arranca en el lugar de hoy, para cambiar solo lo que cambia (la
     * sede, la sucursal). Desde la edición, el panel sigue abierto y el foco va a la empresa, el primer campo nuevo.
     */
    const abrirTraslado = (persona: Persona, a: Asignacion, boton: HTMLElement | null, desdeEdicion = false) => {
        setEditando({ persona, asignacion: a, modo: 'trasladar' });
        if (!desdeEdicion) setOrigen(boton);
        form.clearErrors();
        borrador.abrir(`traslado-${a.id}`, { ...datosDe(persona, a), trasladar: true, traslado_desde: hoy() });
        setAbierto(true);
        if (desdeEdicion) window.requestAnimationFrame(() => document.getElementById('empresa_id')?.focus());
    };

    // Recién creado un usuario, se llega aquí para asignarlo: el formulario se abre con la persona elegida
    const abrioAlLlegar = useRef(false);
    useEffect(() => {
        if (abrioAlLlegar.current) return;
        abrioAlLlegar.current = true;
        const parametros = new URLSearchParams(window.location.search);
        const id = Number(parametros.get('usuario'));
        if (parametros.get('nueva') && id && opciones.personas.some((p) => p.id === id) && puede('asignaciones.crear')) abrirNueva(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const guardar = () => {
        const opcionesEnvio = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                borrador.limpiar();
                setAbierto(false);
            },
        };
        form.transform(({ usuario_id, ...d }) => (editando ? d : { ...d, usuario_id }));
        if (editando) form.put(route('asignaciones.update', editando.asignacion.id), opcionesEnvio);
        else form.post(route('asignaciones.store'), opcionesEnvio);
    };

    const actual = editando?.asignacion ?? null;
    const trasladando = editando?.modo === 'trasladar';
    // Lo que la asignación comparte con líneas que gestiona otra persona (lugar, periodo, cargo y función) no se cambia
    const compartida = editando?.modo === 'editar' && (actual?.ajenas.length ?? 0) > 0;
    // El lugar de una que ya empezó es historia: se traslada en vez de editarlo
    const lugarFijo = editando?.modo === 'editar' && (actual?.empezada || compartida);

    // Cascada empresa → sede → sucursal; las líneas, las que la empresa recibe (sin empresa, todas las suyas)
    const empresaId = form.data.empresa_id ? Number(form.data.empresa_id) : null;
    const sedeId = form.data.sede_id ? Number(form.data.sede_id) : null;
    const empresaElegida = opciones.empresas.find((e) => e.id === empresaId);
    const sedeElegida = opciones.sedes.find((s) => s.id === sedeId);
    const sedesFormulario = empresaId ? opciones.sedes.filter((s) => s.empresaId === empresaId && (s.activo || s.id === sedeId)) : [];
    const sucursalesFormulario =
        empresaId && !sedeId ? [] : opciones.sucursales.filter((u) => u.sedeId === sedeId && (u.activo || String(u.id) === form.data.sucursal_id));
    // Todas las líneas activas se pueden asignar; si la empresa aún no recibe alguna, se le agrega al guardar. Las que
    // gestiona otra persona no se muestran: siguen como están
    const lineasFormulario = opciones.lineas.filter((l) => (l.activa || actual?.lineas.some((x) => x.id === l.id)) && !actual?.ajenas.includes(l.id));
    const empresasFormulario = opciones.empresas.filter((e) => e.activo || e.id === empresaId);

    const cambiarEmpresa = (valor: string) => {
        form.setData((d) => ({ ...d, empresa_id: valor, sede_id: '', sucursal_id: '' }));
    };
    const cambiarSede = (valor: string) => form.setData((d) => ({ ...d, sede_id: valor, sucursal_id: '' }));
    const alternarLinea = (id: number, marcada: boolean) =>
        form.setData('lineas', marcada ? [...form.data.lineas, id] : form.data.lineas.filter((l) => l !== id));

    // Resumen del periodo, en vivo
    const fin = calcularFin(form.data.fecha_inicio, form.data.duracion, Number(form.data.duracion_cantidad), form.data.fecha_fin);
    const resumenPeriodo = !form.data.fecha_inicio
        ? ''
        : form.data.duracion === 'indefinida'
          ? `Desde el ${fmt.fechaMedia(form.data.fecha_inicio)}, sin fecha de fin.`
          : fin && fin >= form.data.fecha_inicio
            ? `Del ${fmt.fechaMedia(form.data.fecha_inicio)} al ${fmt.fechaMedia(fin)} (${plural(diasEntre(form.data.fecha_inicio, fin) + 1, 'día', 'días')}).`
            : '';
    // Al trasladar: la de hoy termina la víspera y la nueva sigue con el fin que tenía
    const desde = form.data.traslado_desde;
    const resumenTraslado =
        actual && desde && desde > actual.fechaInicio
            ? `Su asignación en ${lugarDe(actual)} termina el ${fmt.fechaMedia(masDias(desde, -1))} y queda en su historial. Desde el ${fmt.fechaMedia(desde)} trabaja en el lugar nuevo, ${actual.fechaFin ? `hasta el ${fmt.fechaMedia(actual.fechaFin)}` : 'sin fecha de fin'}.`
            : '';
    // Corregir lo que ya pasó (su inicio, o terminarla en una fecha pasada) pide el motivo: queda en el historial
    const reescribe =
        editando?.modo === 'editar' &&
        actual?.empezada === true &&
        (form.data.fecha_inicio !== actual.fechaInicio || (fin !== actual.fechaFin && fin !== null && fin < hoy()));

    const personaElegida = editando?.persona ?? null;
    const opcionPersona = opciones.personas.find((p) => String(p.id) === form.data.usuario_id);
    const nombrePersona = personaElegida?.nombre ?? opcionPersona?.nombre ?? vinculada?.nombre;
    const cargoPersona = personaElegida?.cargo ?? opcionPersona?.detalle;
    const quien = personaElegida ?? opcionPersona ?? vinculada;
    const nota = notaFuncion(quien?.rol ?? '', quien?.alcance);
    // Como al encontrarla por su cédula: por qué su asignación nueva arranca sin gestionar
    const notaPersona =
        !editando && opcionPersona?.gestiona === false
            ? 'También trabaja donde no gestionas: arranca en «Solo trabaja aquí». Si debe gestionar este lugar, cámbialo en su función.'
            : undefined;

    // El motivo de cambiar lo que ya pasó: al editar (ver reescribe) o al trasladar desde un día que ya pasó
    const campoMotivo = (
        <Campo
            id="motivo"
            etiqueta="Por qué cambias lo que ya pasó"
            requerido
            ayuda="Queda en el historial de la asignación."
            error={form.errors.motivo}
        >
            <Input
                {...propsCampo('motivo', form.errors.motivo, 'motivo-ayuda')}
                required
                maxLength={200}
                autoComplete="off"
                placeholder={trasladando ? 'Por ejemplo: el traslado no se registró a tiempo' : 'Por ejemplo: la fecha de inicio quedó mal escrita'}
                value={form.data.motivo}
                onChange={(e) => form.setData('motivo', e.target.value)}
                className="h-10 rounded-lg"
            />
        </Campo>
    );

    const botonNueva = (
        <Button onClick={() => abrirNueva(filtros.usuario ? Number(filtros.usuario) : null)} className="h-10 rounded-lg px-4 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            Nueva asignación
        </Button>
    );

    // El estado se elige en un solo lugar, con cuántas hay en cada uno (como en las demás listas)
    const segmentos: { valor: string; texto: string; total?: number; aviso?: boolean }[] = [
        { valor: '', texto: 'Vigentes y programadas' },
        { valor: 'vigentes', texto: 'Vigentes', total: resumen.vigentes },
        { valor: 'programadas', texto: 'Programadas', total: resumen.programadas },
        { valor: 'terminan', texto: 'Terminan esta semana', total: resumen.terminanPronto, aviso: resumen.terminanPronto > 0 },
        { valor: 'sin', texto: 'Personas sin asignación', total: resumen.sinAsignacion },
        { valor: 'terminadas', texto: 'Terminadas' },
    ];

    const titulo = trasladando ? 'Trasladar a otro lugar' : editando ? 'Editar asignación' : 'Nueva asignación';
    const descripcion = trasladando
        ? `${editando.persona.nombre} deja ${lugarDe(editando.asignacion)} y pasa a otro lugar. Lo que hizo allí queda en su historial.`
        : editando
          ? `De ${editando.persona.nombre}: dónde presta el servicio, qué hace allí y hasta cuándo.`
          : nombrePersona
            ? `Dónde presta el servicio ${nombrePersona}, qué hace allí y por cuánto tiempo.`
            : 'Dónde presta el servicio la persona, qué hace allí y por cuánto tiempo.';

    return (
        <AppLayout
            volver={
                cargaOrigen && /^\d+$/.test(cargaOrigen)
                    ? { texto: 'Volver a la revisión de la carga', href: route('cargas.show', cargaOrigen) }
                    : undefined
            }
        >
            <Head title="Asignaciones" />

            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Asignaciones"
                    descripcion="Dónde presta el servicio cada persona, con qué cargo, qué líneas hace allí y por cuánto tiempo. Su carnet muestra las vigentes."
                    accion={puede('asignaciones.crear') && botonNueva}
                />

                <div
                    role="group"
                    aria-label="Estado de las asignaciones"
                    className="bg-muted flex w-full gap-1 overflow-x-auto rounded-lg p-1 sm:w-fit"
                >
                    {segmentos.map((s) => {
                        const elegido = valores.estado === s.valor;
                        return (
                            <button
                                key={s.valor || 'todas'}
                                type="button"
                                aria-pressed={elegido}
                                onClick={() => !elegido && cambiar('estado', s.valor)}
                                className={cn(
                                    'focus-visible:ring-ring flex h-9 shrink-0 items-center gap-1.5 rounded-md px-3 text-sm font-semibold whitespace-nowrap transition-[color,background-color,box-shadow] focus-visible:ring-2 focus-visible:outline-hidden',
                                    elegido
                                        ? 'bg-background text-foreground shadow-[0_1px_2px_rgba(16,24,40,0.08)]'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {s.texto}
                                {s.total !== undefined && (
                                    <>
                                        {' '}
                                        <span
                                            className={cn(
                                                'tabular-nums',
                                                s.aviso ? 'text-warning' : elegido ? 'text-foreground' : 'text-muted-foreground',
                                            )}
                                        >
                                            {fmt.numero(s.total)}
                                        </span>
                                    </>
                                )}
                            </button>
                        );
                    })}
                </div>

                <BarraFiltros
                    resumen={personas.total ? plural(personas.total, 'persona', 'personas') : 'Ninguna persona coincide con los filtros.'}
                    soloAnunciar={personas.total === 0}
                    activos={activos && (valores.q !== '' || valores.empresa !== '' || valores.linea !== '' || valores.usuario !== '')}
                    onLimpiar={() => limpiar(['estado'])}
                    idBusqueda="buscar-personas"
                >
                    <CampoBusqueda
                        id="buscar-personas"
                        etiqueta="Buscar personas"
                        placeholder="Buscar por nombre, correo o cédula"
                        valor={valores.q}
                        onCambio={(v) => cambiar('q', v, { inmediato: false })}
                    />
                    <FiltroLista
                        id="filtro-empresa"
                        etiqueta="Empresa"
                        valor={valores.empresa}
                        onCambio={(v) => cambiar('empresa', v)}
                        opciones={[
                            { valor: '', texto: 'Todas las empresas' },
                            ...empresasFiltro.map((e) => ({ valor: String(e.id), texto: e.nombre })),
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
                            ...opciones.lineas.map((l) => ({ valor: String(l.id), texto: l.nombre })),
                        ]}
                    />
                </BarraFiltros>

                {personas.data.length === 0 ? (
                    activos ? (
                        <SinResultados texto="Ninguna persona coincide con los filtros." />
                    ) : (
                        <EstadoVacio
                            icono={CalendarRange}
                            titulo="Aún no hay asignaciones"
                            texto="Asigna a cada persona a la empresa donde presta el servicio, con su sede y su sucursal si aplica, las líneas que hace allí y por cuánto tiempo."
                            accion={puede('asignaciones.crear') && botonNueva}
                        />
                    )
                ) : (
                    // La lista de todas las asignaciones: si la fila con el foco desaparece (se terminó, se trasladó), el
                    // foco pasa a la siguiente (ver components/admin/acciones.tsx)
                    <ul
                        role="list"
                        aria-label="Personas y sus asignaciones"
                        {...propsLista}
                        className={cn('bg-card divide-y overflow-hidden rounded-2xl border shadow-[0_1px_2px_rgba(16,24,40,0.04)]', claseFocoLista)}
                    >
                        {personas.data.map((p) => (
                            <TarjetaPersona
                                key={p.id}
                                persona={p}
                                onAsignar={(boton) => abrirNueva(p.id, boton)}
                                onEditar={(a, boton) => abrirEdicion(p, a, boton)}
                                onTrasladar={(a, boton) => abrirTraslado(p, a, boton)}
                                onTerminar={(a, boton) => confirmar('terminar', { persona: p, asignacion: a }, boton)}
                                onEliminar={(a, boton) => confirmar('eliminar', { persona: p, asignacion: a }, boton)}
                            />
                        ))}
                    </ul>
                )}

                <Paginacion pagina={personas} nombre="personas" />
            </div>

            {confirmando && (
                <>
                    <ConfirmarTerminar
                        abierta={confirmando.abierta && confirmando.accion === 'terminar'}
                        objetivo={confirmando}
                        origen={origenAccion}
                        onCerrar={cerrarConfirmacion}
                    />
                    <ConfirmarEliminar
                        abierto={confirmando.abierta && confirmando.accion === 'eliminar'}
                        nombre={`la asignación de ${confirmando.persona.nombre} en ${lugarDe(confirmando.asignacion)}`}
                        url={route('asignaciones.destroy', confirmando.asignacion.id)}
                        consecuencia="Para una asignación hecha por error: deja de verse y de contar, también en los días que ya pasaron. No se borra: queda en el historial. Si la persona solo dejó de trabajar allí, termínala."
                        onCerrar={cerrarConfirmacion}
                        origen={origenAccion}
                    />
                </>
            )}

            <FormularioLateral
                abierto={abierto}
                onCambio={setAbierto}
                titulo={titulo}
                descripcion={descripcion}
                onEnviar={guardar}
                procesando={form.processing}
                textoEnviar={trasladando ? 'Trasladar' : editando ? 'Guardar cambios' : 'Asignar'}
                recuperado={borrador.recuperado}
                onDescartar={borrador.descartar}
                focoAlCerrar={origen}
            >
                {vinculada && !editando ? (
                    // Encontrada por su cédula: solo su nombre, para confirmar que es ella
                    <div className="grid gap-1.5">
                        <span className="text-sm leading-none font-medium">Persona</span>
                        <div role="status" className="flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2">
                            <span className="flex min-w-0 items-center gap-2 text-sm">
                                <UsersRound className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
                                <span>
                                    <span className="font-semibold">{vinculada.nombre}</span>, encontrada por su cédula
                                </span>
                            </span>
                            <Button type="button" variant="outline" size="sm" onClick={elegirOtra} className="h-9 rounded-lg font-semibold">
                                Elegir otra persona
                            </Button>
                        </div>
                        <p className="text-muted-foreground text-xs">
                            Ya está registrada en otra operación: aquí le das una asignación en la tuya. Lo que hace en las demás no lo ves ni lo
                            cambias. Arranca en «Solo trabaja aquí»: si debe gestionar este lugar, cámbialo en su función.
                        </p>
                        <InputError id="usuario_id-error" message={form.errors.usuario_id} />
                    </div>
                ) : (
                    <Campo id="usuario_id" etiqueta="Persona" requerido ayuda={notaPersona} error={form.errors.usuario_id}>
                        <Selector
                            {...propsCampo('usuario_id', form.errors.usuario_id, notaPersona ? 'usuario_id-ayuda' : undefined)}
                            valor={form.data.usuario_id}
                            onCambio={(v) => form.setData((d) => ({ ...d, usuario_id: v, gestiona: gestionaAlElegir(v) }))}
                            disabled={Boolean(editando)}
                            placeholder="Elige a la persona"
                            opciones={
                                editando
                                    ? [{ valor: form.data.usuario_id, texto: editando.persona.nombre }]
                                    : opciones.personas.map((p) => ({ valor: String(p.id), texto: p.nombre, detalle: p.detalle }))
                            }
                        />
                    </Campo>
                )}

                {/* Quien ya está registrada en otra operación no aparece en la lista: se busca por su cédula exacta */}
                {!editando && !vinculada && puede('asignaciones.crear') && (
                    <div className="grid gap-3">
                        <button
                            type="button"
                            onClick={() => setBuscandoCedula((v) => !v)}
                            aria-expanded={buscandoCedula}
                            aria-controls="buscar-por-cedula"
                            className="text-primary focus-visible:ring-ring inline-flex min-h-6 w-fit items-center rounded-sm text-sm font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
                        >
                            ¿No está en la lista? Búscala por su cédula
                        </button>
                        <div id="buscar-por-cedula" hidden={!buscandoCedula}>
                            <Campo
                                id="vincular_cedula"
                                etiqueta="Cédula"
                                ayuda="Si ya está registrada en otra operación, la asignas a la tuya sin registrarla otra vez. Solo verás su nombre, para confirmar que es ella."
                                error={errorCedula}
                            >
                                <div className="flex gap-2">
                                    <Input
                                        {...propsCampo('vincular_cedula', errorCedula, 'vincular_cedula-ayuda')}
                                        inputMode="numeric"
                                        autoComplete="off"
                                        placeholder="Ej.: 1144123456"
                                        value={cedula}
                                        onChange={(e) => setCedula(e.target.value)}
                                        // Enter busca (no envía la asignación)
                                        onKeyDown={(e) => {
                                            if (e.key === 'Enter') {
                                                e.preventDefault();
                                                buscarCedula();
                                            }
                                        }}
                                        className="h-10 rounded-lg tabular-nums"
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={buscarCedula}
                                        aria-disabled={procesandoCedula || undefined}
                                        className="h-10 shrink-0 rounded-lg px-4 font-semibold"
                                    >
                                        Buscar
                                    </Button>
                                </div>
                            </Campo>
                        </div>
                    </div>
                )}

                {actual && actual.ajenas.length > 0 && (
                    <p className="bg-muted/60 flex items-start gap-2 rounded-lg px-3 py-2 text-sm">
                        <Info className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <span>
                            En {lugarDe(actual)} también hace {nombresAjenas(actual)}, que gestiona otra persona: sigue como está.
                            {compartida && ' Por eso aquí solo cambias tus líneas; el lugar, el periodo, el cargo y la función se quedan como están.'}
                        </span>
                    </p>
                )}

                {lugarFijo && actual ? (
                    <div className="grid gap-1.5">
                        <span className="text-sm leading-none font-medium">Lugar</span>
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2">
                            <span className="flex min-w-0 items-center gap-2 text-sm">
                                <MapPinned className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
                                {lugarDe(actual)}
                            </span>
                            {actual.empezada && actual.estado === 'vigente' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => editando && abrirTraslado(editando.persona, actual, null, true)}
                                    className="h-9 rounded-lg font-semibold"
                                >
                                    <ArrowRight className="size-4" aria-hidden="true" />
                                    Trasladar a otro lugar
                                </Button>
                            )}
                        </div>
                        <p className="text-muted-foreground text-xs">
                            {actual.empezada
                                ? `Ya empezó el ${fmt.fechaMedia(actual.fechaInicio)}: su lugar es parte de su historia. Para cambiarlo, trasládala.`
                                : 'Comparte el lugar con líneas que gestiona otra persona.'}
                        </p>
                        <InputError id="empresa_id-error" message={form.errors.empresa_id ?? form.errors.sede_id ?? form.errors.sucursal_id} />
                    </div>
                ) : (
                    <>
                        <Campo
                            id="empresa_id"
                            etiqueta="Empresa"
                            requerido={!opciones.sinEmpresa}
                            ayuda={
                                trasladando
                                    ? 'El lugar nuevo: cambia solo lo que cambia (la empresa, la sede o la sucursal).'
                                    : opciones.sinEmpresa
                                      ? 'Sin empresa, presta el servicio en toda la línea (todas sus empresas).'
                                      : 'Solo las empresas donde tú trabajas.'
                            }
                            error={form.errors.empresa_id}
                        >
                            <Selector
                                {...propsCampo('empresa_id', form.errors.empresa_id, 'empresa_id-ayuda')}
                                valor={form.data.empresa_id}
                                onCambio={cambiarEmpresa}
                                placeholder={opciones.sinEmpresa ? undefined : 'Elige la empresa'}
                                opciones={[
                                    ...(opciones.sinEmpresa ? [{ valor: '', texto: 'Toda la línea', detalle: 'Sin una empresa en particular' }] : []),
                                    ...empresasFormulario.map((e) => ({
                                        valor: String(e.id),
                                        texto: e.activo ? e.nombre : `${e.nombre} (inactiva)`,
                                    })),
                                ]}
                            />
                        </Campo>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <Campo
                                id="sede_id"
                                etiqueta="Sede"
                                ayuda={
                                    !empresaElegida
                                        ? 'Elige primero la empresa.'
                                        : sedesFormulario.length === 0
                                          ? `${empresaElegida.nombre} aún no tiene sedes activas.`
                                          : 'Opcional.'
                                }
                                error={form.errors.sede_id}
                            >
                                <Selector
                                    {...propsCampo('sede_id', form.errors.sede_id, 'sede_id-ayuda')}
                                    valor={form.data.sede_id}
                                    onCambio={cambiarSede}
                                    disabled={sedesFormulario.length === 0}
                                    opciones={[
                                        { valor: '', texto: 'Toda la empresa' },
                                        ...sedesFormulario.map((s) => ({
                                            valor: String(s.id),
                                            texto: s.activo ? s.nombre : `${s.nombre} (inactiva)`,
                                        })),
                                    ]}
                                />
                            </Campo>
                            <Campo
                                id="sucursal_id"
                                etiqueta="Sucursal"
                                ayuda={
                                    empresaElegida && !sedeElegida
                                        ? 'Elige primero la sede.'
                                        : sucursalesFormulario.length === 0
                                          ? sedeElegida
                                              ? `${sedeElegida.nombre} aún no tiene sucursales activas.`
                                              : 'Elige primero la empresa.'
                                          : sedeElegida
                                            ? 'Opcional.'
                                            : 'Opcional: una sucursal propia de Justo a Tiempo.'
                                }
                                error={form.errors.sucursal_id}
                            >
                                <Selector
                                    {...propsCampo('sucursal_id', form.errors.sucursal_id, 'sucursal_id-ayuda')}
                                    valor={form.data.sucursal_id}
                                    onCambio={(v) => form.setData('sucursal_id', v)}
                                    disabled={sucursalesFormulario.length === 0}
                                    opciones={[
                                        { valor: '', texto: sedeElegida ? 'Toda la sede' : 'Sin sucursal' },
                                        ...sucursalesFormulario.map((u) => ({
                                            valor: String(u.id),
                                            texto: u.activo ? u.nombre : `${u.nombre} (inactiva)`,
                                            detalle: u.ciudad,
                                        })),
                                    ]}
                                />
                            </Campo>
                        </div>
                    </>
                )}

                {trasladando && actual && (
                    <Campo
                        id="traslado_desde"
                        etiqueta="Desde cuándo trabaja en el lugar nuevo"
                        requerido
                        ayuda={`Después del ${fmt.fechaMedia(actual.fechaInicio)}, cuando empezó en ${lugarDe(actual)}.`}
                        error={form.errors.traslado_desde}
                    >
                        <Input
                            {...propsCampo('traslado_desde', form.errors.traslado_desde, 'traslado_desde-ayuda')}
                            type="date"
                            required
                            min={masDias(actual.fechaInicio, 1)}
                            max={actual.fechaFin ?? undefined}
                            value={form.data.traslado_desde}
                            onChange={(e) => form.setData('traslado_desde', e.target.value)}
                            className="h-10 w-48 rounded-lg"
                        />
                    </Campo>
                )}

                {/* Desde un día que ya pasó, esos días pasan a otro lugar: cambia lo que ya pasó */}
                {trasladando && desde !== '' && desde < hoy() && campoMotivo}

                {compartida && actual ? (
                    <div className="grid gap-1.5">
                        <p className="text-sm">
                            <span className="font-medium">Cargo y función: </span>
                            {actual.cargo ?? cargoPersona}, {actual.gestiona ? 'gestiona según su rol' : 'solo trabaja aquí'}.
                        </p>
                        <InputError id="cargo-error" message={form.errors.cargo ?? form.errors.gestiona} />
                    </div>
                ) : (
                    <>
                        <Campo
                            id="cargo"
                            etiqueta="Cargo en este lugar"
                            ayuda={cargoPersona ? `Opcional. Si lo dejas vacío, el suyo: ${cargoPersona}.` : 'Opcional. Si lo dejas vacío, el suyo.'}
                            error={form.errors.cargo}
                        >
                            <Input
                                {...propsCampo('cargo', form.errors.cargo, 'cargo-ayuda')}
                                maxLength={120}
                                autoComplete="off"
                                placeholder={cargoPersona}
                                value={form.data.cargo}
                                onChange={(e) => form.setData('cargo', e.target.value)}
                                className="h-10 rounded-lg"
                            />
                        </Campo>

                        <div className="grid gap-1.5">
                            <OpcionesRadio
                                id="gestiona"
                                etiqueta="Función en este lugar"
                                variante="tarjeta"
                                valor={form.data.gestiona ? 'si' : 'no'}
                                onCambio={(v) => form.setData('gestiona', v === 'si')}
                                opciones={[...FUNCIONES]}
                                error={form.errors.gestiona}
                            />
                            {nota && <p className="text-muted-foreground text-xs">{nota}</p>}
                        </div>
                    </>
                )}

                <fieldset className="grid gap-2" aria-describedby={form.errors.lineas ? 'lineas-error' : 'lineas-ayuda'}>
                    <legend className="mb-1.5 text-sm leading-none font-medium">
                        Líneas de servicio que hará <span aria-hidden="true">*</span>
                    </legend>
                    <p id="lineas-ayuda" className="text-muted-foreground -mt-1 mb-1 text-xs">
                        Puede hacer varias.
                    </p>
                    {lineasFormulario.length === 0 ? (
                        <p className="text-muted-foreground rounded-lg border border-dashed px-3 py-3 text-sm">No tienes líneas para asignar.</p>
                    ) : (
                        <ul role="list" className="grid gap-1.5">
                            {lineasFormulario.map((l, i) => {
                                const Icono = iconoLinea(l);
                                // La primera casilla lleva el id "lineas" para recibir el foco si el campo tiene error
                                const id = i === 0 ? 'lineas' : `linea-${l.id}`;
                                const marcada = form.data.lineas.includes(l.id);
                                const nueva = empresaElegida !== undefined && !empresaElegida.lineas.includes(l.id);
                                return (
                                    <li
                                        key={l.id}
                                        className={cn(
                                            'flex items-center gap-3 rounded-lg border px-3 py-2 transition-colors',
                                            marcada ? 'border-primary/40 bg-secondary/60' : 'hover:bg-muted/50',
                                        )}
                                    >
                                        <Checkbox
                                            id={id}
                                            checked={marcada}
                                            onCheckedChange={(v) => alternarLinea(l.id, v === true)}
                                            aria-invalid={form.errors.lineas ? true : undefined}
                                        />
                                        <Icono className="text-primary size-4" aria-hidden="true" />
                                        <label htmlFor={id} className="flex-1 cursor-pointer text-sm">
                                            {l.activa ? l.nombre : `${l.nombre} (inactiva)`}
                                            {nueva && (
                                                <span className="text-muted-foreground block text-xs">
                                                    {empresaElegida.nombre} aún no la recibe: se le agrega al guardar
                                                </span>
                                            )}
                                        </label>
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    <InputError id="lineas-error" message={form.errors.lineas} />
                </fieldset>

                {/* Periodo: desde cuándo y por cuánto tiempo. Al trasladar, el que ya tenía; si es compartida, no cambia */}
                {trasladando || compartida ? (
                    <div className="grid gap-1.5">
                        <p role="status" className="bg-muted/60 flex items-start gap-2 rounded-lg px-3 py-2 text-sm empty:hidden">
                            {(trasladando ? resumenTraslado : resumenPeriodo) && (
                                <>
                                    <CalendarClock className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                    <span>{trasladando ? resumenTraslado : resumenPeriodo}</span>
                                </>
                            )}
                        </p>
                        {compartida && (
                            <InputError id="duracion-error" message={form.errors.fecha_inicio ?? form.errors.duracion ?? form.errors.fecha_fin} />
                        )}
                    </div>
                ) : (
                    <fieldset className="grid gap-4 rounded-xl border p-4">
                        <legend className="px-1 text-sm font-semibold">Periodo</legend>
                        <Campo
                            id="fecha_inicio"
                            etiqueta="Desde"
                            requerido
                            ayuda={actual?.empezada ? 'Ya empezó: cámbiala solo para corregir un error. El cambio queda en su historial.' : undefined}
                            error={form.errors.fecha_inicio}
                        >
                            <Input
                                {...propsCampo('fecha_inicio', form.errors.fecha_inicio, actual?.empezada ? 'fecha_inicio-ayuda' : undefined)}
                                type="date"
                                required
                                value={form.data.fecha_inicio}
                                onChange={(e) => form.setData('fecha_inicio', e.target.value)}
                                className="h-10 w-48 rounded-lg"
                            />
                        </Campo>

                        <OpcionesRadio
                            id="duracion"
                            etiqueta="Por cuánto tiempo"
                            valor={form.data.duracion}
                            onCambio={(v) => form.setData((f) => ({ ...f, duracion: v, duracion_cantidad: f.duracion_cantidad || '1' }))}
                            opciones={opciones.duraciones}
                            error={form.errors.duracion}
                        />

                        {['dias', 'semanas', 'meses'].includes(form.data.duracion) && (
                            <Campo
                                id="duracion_cantidad"
                                etiqueta={`¿Cuántos ${form.data.duracion === 'dias' ? 'días' : form.data.duracion}?`}
                                requerido
                                error={form.errors.duracion_cantidad}
                            >
                                <Input
                                    {...propsCampo('duracion_cantidad', form.errors.duracion_cantidad)}
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={999}
                                    required
                                    value={form.data.duracion_cantidad}
                                    onChange={(e) => form.setData('duracion_cantidad', e.target.value)}
                                    className="h-10 w-28 rounded-lg tabular-nums"
                                />
                            </Campo>
                        )}
                        {form.data.duracion === 'fechas' && (
                            <Campo id="fecha_fin" etiqueta="Hasta" requerido error={form.errors.fecha_fin}>
                                <Input
                                    {...propsCampo('fecha_fin', form.errors.fecha_fin)}
                                    type="date"
                                    required
                                    min={form.data.fecha_inicio || undefined}
                                    value={form.data.fecha_fin}
                                    onChange={(e) => form.setData('fecha_fin', e.target.value)}
                                    className="h-10 w-48 rounded-lg"
                                />
                            </Campo>
                        )}

                        <p role="status" className="bg-muted/60 flex items-start gap-2 rounded-lg px-3 py-2 text-sm empty:hidden">
                            {resumenPeriodo && (
                                <>
                                    <CalendarClock className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                    <span>{resumenPeriodo}</span>
                                </>
                            )}
                        </p>

                        {reescribe && campoMotivo}
                    </fieldset>
                )}
            </FormularioLateral>
        </AppLayout>
    );
}

type AlActuar = (a: Asignacion, boton: HTMLElement | null) => void;

/** Una persona con sus asignaciones: dónde presta el servicio, con qué cargo, qué hace allí y hasta cuándo. */
function TarjetaPersona({
    persona: p,
    onAsignar,
    onEditar,
    onTrasladar,
    onTerminar,
    onEliminar,
}: {
    persona: Persona;
    onAsignar: (boton: HTMLElement | null) => void;
    onEditar: AlActuar;
    onTrasladar: AlActuar;
    onTerminar: AlActuar;
    onEliminar: AlActuar;
}) {
    const titulo = `persona-${p.id}`;
    return (
        <li>
            <article aria-labelledby={titulo} className={cn(!p.activo && 'opacity-75')}>
                <header className="bg-muted/30 flex flex-wrap items-center justify-between gap-3 px-5 py-3.5">
                    <div className="flex min-w-0 items-center gap-3">
                        {p.foto ? (
                            <img src={p.foto} alt="" loading="lazy" className="bg-muted size-11 shrink-0 rounded-xl object-cover object-[50%_20%]" />
                        ) : (
                            <Iniciales texto={p.nombre} className="size-11" />
                        )}
                        <div className="min-w-0">
                            <h2 id={titulo} className="truncate font-extrabold" title={p.nombre}>
                                {p.nombre}
                            </h2>
                            <p className="text-muted-foreground truncate text-xs">
                                {p.cargo}
                                {p.cargo !== p.rol && ` · ${p.rol}`}
                                {!p.activo && ' · Inactivo'}
                            </p>
                        </div>
                    </div>
                    {p.asignable && (
                        <Button variant="outline" size="sm" onClick={(e) => onAsignar(e.currentTarget)} className="h-9 rounded-lg font-semibold">
                            <Plus className="size-4" aria-hidden="true" />
                            Asignar<span className="sr-only"> a {p.nombre}</span>
                        </Button>
                    )}
                </header>

                {p.asignaciones.length === 0 ? (
                    <p className="text-muted-foreground flex items-center gap-2 border-t px-5 py-4 text-sm">
                        <UsersRound className="size-4" aria-hidden="true" />
                        Hoy no tiene dónde prestar el servicio.
                    </p>
                ) : (
                    <ul role="list" className="divide-y border-t">
                        {p.asignaciones.map((a) => (
                            <FilaAsignacion
                                key={a.id}
                                persona={p}
                                asignacion={a}
                                onEditar={onEditar}
                                onTrasladar={onTrasladar}
                                onTerminar={onTerminar}
                                onEliminar={onEliminar}
                            />
                        ))}
                    </ul>
                )}
            </article>
        </li>
    );
}

function FilaAsignacion({
    persona,
    asignacion: a,
    onEditar,
    onTrasladar,
    onTerminar,
    onEliminar,
}: {
    persona: Persona;
    asignacion: Asignacion;
    onEditar: AlActuar;
    onTrasladar: AlActuar;
    onTerminar: AlActuar;
    onEliminar: AlActuar;
}) {
    const puede = usePuede();
    const estado = ESTADOS[a.estado];
    const lugar = a.empresa ?? 'Toda la línea';
    const detalleLugar = [a.sede, a.sucursal].filter(Boolean).join(' · ');
    const hoyIso = hoy();
    // Cuánto lleva y cuánto le queda (solo con fecha de fin)
    const total = a.fechaFin ? diasEntre(a.fechaInicio, a.fechaFin) + 1 : null;
    const pasados = a.estado === 'vigente' ? diasEntre(a.fechaInicio, hoyIso) + 1 : 0;
    const quedan = a.fechaFin && a.estado === 'vigente' ? diasEntre(hoyIso, a.fechaFin) + 1 : null;
    const empiezaEn = a.estado === 'programada' ? diasEntre(hoyIso, a.fechaInicio) : null;

    // Las acciones a la vista (components/admin/acciones.tsx). Terminar una que aún no empieza (o empieza hoy) la quita:
    // el botón, la confirmación y el servidor lo deciden igual, por `empezada`
    const actual = a.editable && a.estado !== 'terminada';
    const puedeEditar = actual && puede('asignaciones.editar');
    const puedeTrasladar = puedeEditar && a.empezada;
    const puedeTerminar = actual && puede('asignaciones.terminar');
    // Eliminar es para un error de captura; si se puede quitar, Quitar ya hace lo mismo. Con líneas que gestiona otra
    // persona no se elimina: se terminan solo las propias
    const puedeEliminar = a.editable && a.eliminable && a.ajenas.length === 0 && puede('asignaciones.eliminar') && !(puedeTerminar && !a.empezada);
    const de = `la asignación de ${persona.nombre} en ${lugarDe(a)}`;

    return (
        <li data-fila="" className="grid gap-3 px-5 py-4 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1.2fr)_minmax(0,1.1fr)_auto] md:items-center">
            <div className="min-w-0">
                <p className="truncate font-semibold" title={lugar}>
                    {lugar}
                </p>
                <p className="text-muted-foreground flex items-center gap-1 truncate text-xs" title={detalleLugar || undefined}>
                    {detalleLugar ? (
                        <>
                            <MapPinned className="size-3.5 shrink-0" aria-hidden="true" />
                            {detalleLugar}
                        </>
                    ) : a.empresa ? (
                        'Toda la empresa'
                    ) : (
                        'En todas las empresas de la línea'
                    )}
                </p>
                {(a.cargo || !a.gestiona) && (
                    <p className="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                        {a.cargo && <span className="font-medium">Como {a.cargo}</span>}
                        {!a.gestiona && (
                            <span className="border-border text-muted-foreground rounded-full border px-2 py-0.5 font-medium">Solo trabaja aquí</span>
                        )}
                    </p>
                )}
            </div>

            <ul role="list" aria-label="Líneas de servicio" className="flex flex-wrap gap-1.5">
                {a.lineas.map((l) => {
                    const Icono = iconoLinea(l);
                    return (
                        <li
                            key={l.id}
                            className="bg-muted/70 inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium"
                        >
                            <Icono className="text-primary size-3.5 shrink-0" aria-hidden="true" />
                            <span className="truncate" title={l.nombre}>
                                {l.nombre}
                            </span>
                        </li>
                    );
                })}
            </ul>

            <div className="min-w-0 text-xs">
                <div className="flex flex-wrap items-center gap-2">
                    <span className={cn('inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 font-semibold whitespace-nowrap', estado.clase)}>
                        <span className={cn('size-1.5 rounded-full', estado.punto)} aria-hidden="true" />
                        {estado.texto}
                    </span>
                    <span className="text-muted-foreground">{a.duracion === 'fechas' ? 'Entre fechas' : a.duracionTexto}</span>
                </div>
                <p className="mt-1.5 tabular-nums">
                    {a.fechaFin ? `${fmt.fechaMedia(a.fechaInicio)} – ${fmt.fechaMedia(a.fechaFin)}` : `Desde el ${fmt.fechaMedia(a.fechaInicio)}`}
                </p>
                {total !== null && a.estado === 'vigente' && (
                    <div className="mt-1.5 flex items-center gap-2">
                        <span className="bg-muted h-1.5 w-24 overflow-hidden rounded-full" aria-hidden="true">
                            <span
                                className="bg-primary block h-full rounded-full"
                                style={{ width: `${Math.min(100, Math.round((pasados / total) * 100))}%` }}
                            />
                        </span>
                        <span className={cn('font-medium', quedan !== null && quedan <= 7 && 'text-warning')}>
                            {quedan === 1 ? 'Termina hoy' : `Quedan ${plural(quedan ?? 0, 'día', 'días')}`}
                        </span>
                    </div>
                )}
                {empiezaEn !== null && (
                    <p className="text-muted-foreground mt-1">
                        {empiezaEn === 1 ? 'Empieza mañana' : `Empieza en ${plural(empiezaEn, 'día', 'días')}`}
                    </p>
                )}
            </div>

            {/* Con el dedo las acciones llevan su palabra: desde 768 px van en su propio renglón para no apretar las columnas */}
            {(puedeEditar || puedeTerminar || puedeEliminar) && (
                <div className="flex flex-wrap items-center justify-end gap-1 md:[@media(pointer:coarse)]:col-span-full">
                    {puedeEditar && <BotonFila texto="Editar" de={de} icono={Pencil} onClick={(e) => onEditar(a, e.currentTarget)} />}
                    {puedeTrasladar && <BotonFila texto="Trasladar" de={de} icono={ArrowRight} onClick={(e) => onTrasladar(a, e.currentTarget)} />}
                    {puedeTerminar && (
                        <BotonFila
                            texto={a.empezada ? 'Terminar' : 'Quitar'}
                            de={de}
                            icono={Undo2}
                            peligro
                            onClick={(e) => onTerminar(a, e.currentTarget)}
                        />
                    )}
                    {puedeEliminar && <BotonFila texto="Eliminar" de={de} icono={Trash2} peligro onClick={(e) => onEliminar(a, e.currentTarget)} />}
                </div>
            )}
        </li>
    );
}

/**
 * Terminar (o quitar, si aún no empieza) pide confirmación: cambia dónde puede trabajar la persona. Si la asignación
 * tiene líneas que gestiona otra persona, solo salen las propias. Al cancelar, el foco vuelve al botón; si la fila ya
 * no está (terminó, salió de la lista), a la siguiente.
 */
function ConfirmarTerminar({
    abierta,
    objetivo,
    origen,
    onCerrar,
}: {
    abierta: boolean;
    objetivo: Objetivo;
    origen: RefObject<HTMLElement | null>;
    onCerrar: () => void;
}) {
    const [procesando, setProcesando] = useState(false);
    const retorno = useRef<RetornoFoco | null>(null);
    const a = objetivo.asignacion;
    const quitar = !a.empezada;
    const lugar = lugarDe(a);
    const ajenas = nombresAjenas(a);

    const cerrar = () => !procesando && onCerrar();

    const terminar = () => {
        if (procesando) return;
        router.patch(
            route('asignaciones.terminar', a.id),
            {},
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcesando(true),
                onFinish: () => {
                    setProcesando(false);
                    onCerrar();
                },
            },
        );
    };

    return (
        <Dialog open={abierta} onOpenChange={(v) => !v && cerrar()}>
            <DialogContent
                role="alertdialog"
                sinBotonCerrar
                className="max-w-md rounded-2xl"
                onOpenAutoFocus={() => {
                    retorno.current = recordarRetorno(origen.current ?? elementoEnfocado());
                }}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    enfocarPrimero(retorno.current?.origen, retorno.current?.vecina, retorno.current?.lista);
                }}
            >
                <DialogHeader className="text-left">
                    <DialogTitle className="text-lg font-extrabold">
                        {ajenas ? '¿Quitar tus líneas de' : quitar ? '¿Quitar' : '¿Terminar'} la asignación de {objetivo.persona.nombre}?
                    </DialogTitle>
                    <DialogDescription>
                        {ajenas
                            ? `${quitar ? 'Aún no empieza: ' : 'Desde hoy '}deja de hacer tus líneas en ${lugar}. ${ajenas} sigue como está, porque la gestiona otra persona. Su historial se conserva.`
                            : quitar
                              ? `Su asignación en ${lugar} aún no había empezado: se quita.`
                              : `Su asignación en ${lugar} queda terminada hasta ayer: ya no aparecerá en su carnet ni le dará acceso a esa operación. Su historial se conserva.`}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter className="gap-2 sm:gap-0">
                    {/* Mientras se termina no se cancela: la petición ya salió */}
                    <Button
                        variant="outline"
                        onClick={cerrar}
                        aria-disabled={procesando || undefined}
                        className="rounded-lg aria-disabled:opacity-70"
                    >
                        Cancelar
                    </Button>
                    <Button
                        onClick={terminar}
                        aria-disabled={procesando || undefined}
                        className="rounded-lg bg-[#c2352f] text-white hover:bg-[#a92c27] aria-disabled:opacity-70"
                    >
                        {procesando ? 'Un momento…' : quitar || ajenas ? 'Quitar' : 'Terminar'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
