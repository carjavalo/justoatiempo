import { AccionesFila } from '@/components/admin/acciones';
import { Campo } from '@/components/admin/campo';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import { OpcionesRadio } from '@/components/admin/opciones-radio';
import { claseFocoLista, contenedorModulo, EncabezadoModulo, EstadoBadge, propsLista } from '@/components/admin/piezas';
import { BotonEnviar } from '@/components/boton-enviar';
import { Plus } from '@/components/iconos';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useBorrador } from '@/hooks/use-borrador';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fmt } from '@/lib/formato';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { cn } from '@/lib/utils';
import { Head, useForm } from '@inertiajs/react';
import { type FormEvent, type ReactNode, useState } from 'react';

type Severidad = 'ninguna' | 'leve' | 'grave';

interface CampoNumero {
    clave: 'umbral_felicitacion' | 'umbral_llamado_atencion' | 'meta_efectividad_global';
    etiqueta: string;
    ayuda: string;
    min: number;
    max: number;
}

interface Motivo {
    id: number;
    nombre: string;
    imputable: boolean;
    activo: boolean;
    /** Órdenes que lo tienen. */
    usos: number;
}

interface Novedad {
    id: number;
    nombre: string;
    severidad: Severidad;
    activo: boolean;
    /** La sugiere la auditoría por sí sola: su nombre no se cambia. */
    sistema: boolean;
}

interface Props {
    valores: Record<CampoNumero['clave'], number> & { hora_corte_informe: string };
    campos: CampoNumero[];
    motivos: Motivo[];
    novedades: Novedad[];
}

const SEVERIDADES: { valor: Severidad; texto: string; ayuda: string; marca: string }[] = [
    { valor: 'ninguna', texto: 'Sin falta', ayuda: 'Una entrega bien hecha o una nota informativa.', marca: 'bg-good' },
    { valor: 'leve', texto: 'Leve', ayuda: 'Falta una foto, pero la entrega se puede respaldar.', marca: 'bg-warning' },
    { valor: 'grave', texto: 'Grave', ayuda: 'Sin la evidencia la entrega no se puede respaldar.', marca: 'bg-critical' },
];
/** Los motivos según de quién depende el rechazo (los mismos ejemplos del formulario). */
const RESPONSABLES = [
    { imputable: false, texto: 'Dependen del cliente u otro', ayuda: 'Cliente ausente, dirección errada, reprogramación…' },
    { imputable: true, texto: 'Dependen de la operación', ayuda: 'Producto averiado, no alcanzó el tiempo en ruta…' },
];

const numero = new Intl.NumberFormat('es-CO', { maximumFractionDigits: 2 });

/**
 * Parámetros de la operación: los umbrales con los que el informe diario sugiere felicitar, retroalimentar o llamar
 * la atención, la meta de las sedes nuevas, la hora del informe y los catálogos de motivos de rechazo y de
 * tipos de novedad.
 */
export default function Parametros({ valores, campos, motivos, novedades }: Props) {
    const puede = usePuede();
    const editable = puede('parametros.editar');

    return (
        <AppLayout>
            <Head title="Parámetros" />

            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Parámetros"
                    descripcion="Las reglas con las que trabaja la operación logística: cuándo el informe sugiere felicitar o llamar la atención, y los catálogos que reconoce al cargar Drivin y al auditar evidencias."
                />

                <Umbrales valores={valores} campos={campos} editable={editable} />
                <Catalogos motivos={motivos} novedades={novedades} editable={editable} />
            </div>
        </AppLayout>
    );
}

function Seccion({
    id,
    titulo,
    descripcion,
    accion,
    children,
}: {
    id: string;
    titulo: string;
    descripcion: string;
    accion?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section aria-labelledby={id} className="flex flex-col gap-4">
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="min-w-0">
                    <h2 id={id} className="text-lg font-extrabold tracking-tight">
                        {titulo}
                    </h2>
                    <p className="text-muted-foreground max-w-xl text-sm text-pretty">{descripcion}</p>
                </div>
                {accion}
            </div>
            {children}
        </section>
    );
}

/**
 * Un catálogo en una sola lista, con un encabezado por grupo (solo los que tienen algo). Cada fila lleva `data-fila`:
 * si desaparece (al eliminarla), el foco pasa a la vecina o, si no queda ninguna, a la lista.
 */
function ListaAgrupada({ titulo, grupos }: { titulo: string; grupos: { clave: string; titulo: ReactNode; ayuda: string; filas: ReactNode[] }[] }) {
    const conFilas = grupos.filter((g) => g.filas.length > 0);
    return (
        <div
            role="group"
            aria-label={titulo}
            {...propsLista}
            className={cn('bg-card overflow-hidden rounded-2xl border shadow-[0_1px_2px_rgba(16,24,40,0.04)]', claseFocoLista)}
        >
            {conFilas.map((g, i) => (
                <section key={g.clave} aria-labelledby={`grupo-${g.clave}`} className={cn(i > 0 && 'border-t')}>
                    <div className="bg-muted/50 flex flex-wrap items-baseline gap-x-2 gap-y-0.5 border-b px-4 py-2.5 sm:px-5">
                        <h3 id={`grupo-${g.clave}`} className="flex items-center gap-2 text-sm font-semibold">
                            {g.titulo}
                        </h3>
                        <p className="text-muted-foreground text-xs">{g.ayuda}</p>
                    </div>
                    <ul role="list" className="divide-y">
                        {g.filas}
                    </ul>
                </section>
            ))}
        </div>
    );
}

function Umbrales({ valores, campos, editable }: { valores: Props['valores']; campos: CampoNumero[]; editable: boolean }) {
    const inicial = {
        umbral_felicitacion: numero.format(valores.umbral_felicitacion),
        umbral_llamado_atencion: numero.format(valores.umbral_llamado_atencion),
        meta_efectividad_global: numero.format(valores.meta_efectividad_global),
        hora_corte_informe: valores.hora_corte_informe,
    };
    const form = useForm(inicial);
    useFocoPrimerError(form.errors, Object.keys(inicial));

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing) return;
        // "95,5" → 95.5
        form.transform((d) => ({
            ...d,
            umbral_felicitacion: d.umbral_felicitacion.replace(',', '.'),
            umbral_llamado_atencion: d.umbral_llamado_atencion.replace(',', '.'),
            meta_efectividad_global: d.meta_efectividad_global.replace(',', '.'),
        }));
        form.put(route('parametros.valores'), { preserveScroll: true });
    };

    const felicitar = Number(form.data.umbral_felicitacion.replace(',', '.'));
    const llamar = Number(form.data.umbral_llamado_atencion.replace(',', '.'));
    const coherente = Number.isFinite(felicitar) && Number.isFinite(llamar) && llamar < felicitar;

    return (
        <Seccion
            id="titulo-umbrales"
            titulo="Informe diario y seguimiento"
            descripcion="Con la efectividad de cada persona en el día, el informe sugiere la acción a registrar. Quien la registra siempre puede elegir otra."
        >
            <form onSubmit={enviar} noValidate className="bg-card grid gap-6 rounded-2xl border p-5 shadow-[0_1px_2px_rgba(16,24,40,0.04)] md:p-6">
                <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-4">
                    {campos.map((c) => (
                        <Campo key={c.clave} id={c.clave} etiqueta={c.etiqueta} requerido ayuda={c.ayuda} error={form.errors[c.clave]}>
                            <div className="relative w-36">
                                <Input
                                    {...propsCampo(c.clave, form.errors[c.clave], `${c.clave}-ayuda`)}
                                    required
                                    inputMode="decimal"
                                    autoComplete="off"
                                    readOnly={!editable}
                                    value={form.data[c.clave]}
                                    onChange={(e) => form.setData(c.clave, e.target.value)}
                                    className="h-10 rounded-lg pr-9 tabular-nums"
                                />
                                <span
                                    className="text-muted-foreground pointer-events-none absolute top-1/2 right-3 -translate-y-1/2 text-sm"
                                    aria-hidden="true"
                                >
                                    %
                                </span>
                            </div>
                        </Campo>
                    ))}
                    <Campo
                        id="hora_corte_informe"
                        etiqueta="Hora del informe"
                        requerido
                        ayuda="La que lleva el título del Excel descargado (p. ej. 10:00 a. m.)."
                        error={form.errors.hora_corte_informe}
                    >
                        <Input
                            {...propsCampo('hora_corte_informe', form.errors.hora_corte_informe, 'hora_corte_informe-ayuda')}
                            type="time"
                            required
                            readOnly={!editable}
                            value={form.data.hora_corte_informe}
                            onChange={(e) => form.setData('hora_corte_informe', e.target.value)}
                            className="h-10 w-36 rounded-lg tabular-nums"
                        />
                    </Campo>
                </div>

                {/* Lo que sugerirá el informe con los valores escritos */}
                <div className="grid gap-2 border-t pt-5 text-sm sm:grid-cols-3" aria-live="polite">
                    {coherente ? (
                        <>
                            <Regla clase="bg-good" titulo="Felicitación">
                                Desde {numero.format(felicitar)} % y sin novedades.
                            </Regla>
                            <Regla clase="bg-warning" titulo="Retroalimentación">
                                Entre {numero.format(llamar)} % y {numero.format(felicitar)} %, o con novedades.
                            </Regla>
                            <Regla clase="bg-critical" titulo="Llamado de atención">
                                Por debajo de {numero.format(llamar)} %.
                            </Regla>
                        </>
                    ) : (
                        <p className="text-muted-foreground sm:col-span-3">
                            El umbral del llamado de atención debe ser menor que el de la felicitación.
                        </p>
                    )}
                </div>

                {editable && (
                    <div className="flex flex-wrap items-center justify-end gap-3">
                        {form.isDirty && <span className="text-muted-foreground text-sm">Hay cambios sin guardar.</span>}
                        <BotonEnviar procesando={form.processing} textoProcesando="Guardando…" className="h-10 rounded-lg px-5 font-semibold">
                            Guardar parámetros
                        </BotonEnviar>
                    </div>
                )}
            </form>
        </Seccion>
    );
}

function Regla({ clase, titulo, children }: { clase: string; titulo: string; children: ReactNode }) {
    return (
        <p className="flex items-start gap-2">
            <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', clase)} aria-hidden="true" />
            <span>
                <strong className="font-semibold">{titulo}:</strong> <span className="text-muted-foreground">{children}</span>
            </span>
        </p>
    );
}

type Editor = { tipo: 'motivo'; registro: Motivo | null } | { tipo: 'novedad'; registro: Novedad | null };

function Catalogos({ motivos, novedades, editable }: { motivos: Motivo[]; novedades: Novedad[]; editable: boolean }) {
    const [editor, setEditor] = useState<Editor | null>(null);
    const [abierto, setAbierto] = useState(false);
    const [origen, setOrigen] = useState<HTMLElement | null>(null);
    const formMotivo = useForm<{ nombre: string; imputable: boolean }>({ nombre: '', imputable: false });
    const formNovedad = useForm<{ nombre: string; severidad: Severidad | '' }>({ nombre: '', severidad: '' });
    const borradorMotivo = useBorrador('motivos', formMotivo);
    const borradorNovedad = useBorrador('tipos-novedad', formNovedad);
    const borrador = editor?.tipo === 'novedad' ? borradorNovedad : borradorMotivo;

    useFocoPrimerError(editor?.tipo === 'novedad' ? formNovedad.errors : formMotivo.errors, ['nombre', 'imputable', 'severidad']);

    const abrirMotivo = (motivo: Motivo | null, boton: HTMLElement | null = null) => {
        setEditor({ tipo: 'motivo', registro: motivo });
        setOrigen(boton);
        formMotivo.clearErrors();
        borradorMotivo.abrir(motivo?.id ?? null, motivo ? { nombre: motivo.nombre, imputable: motivo.imputable } : { nombre: '', imputable: false });
        setAbierto(true);
    };

    const abrirNovedad = (novedad: Novedad | null, boton: HTMLElement | null = null) => {
        setEditor({ tipo: 'novedad', registro: novedad });
        setOrigen(boton);
        formNovedad.clearErrors();
        borradorNovedad.abrir(
            novedad?.id ?? null,
            novedad ? { nombre: novedad.nombre, severidad: novedad.severidad } : { nombre: '', severidad: '' },
        );
        setAbierto(true);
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
        if (editor?.tipo === 'motivo') {
            if (editor.registro) formMotivo.put(route('parametros.motivos.update', editor.registro.id), opciones);
            else formMotivo.post(route('parametros.motivos.store'), opciones);
        } else if (editor?.tipo === 'novedad') {
            if (editor.registro) formNovedad.put(route('parametros.novedades.update', editor.registro.id), opciones);
            else formNovedad.post(route('parametros.novedades.store'), opciones);
        }
    };

    const botonNuevo = (texto: string, abrir: () => void) =>
        editable && (
            <Button variant="outline" onClick={abrir} className="h-10 rounded-lg px-4 font-semibold">
                <Plus className="size-4" aria-hidden="true" />
                {texto}
            </Button>
        );

    const novedadDelSistema = editor?.tipo === 'novedad' && editor.registro?.sistema;

    return (
        <>
            <Seccion
                id="titulo-motivos"
                titulo="Motivos de rechazo"
                descripcion="Los motivos de devolución como llegan en la preliquidación de Drivin. Al cargarla, cada orden rechazada se clasifica con el suyo; uno inactivo ya no se reconoce (la orden guarda solo el texto)."
                accion={botonNuevo('Nuevo motivo', () => abrirMotivo(null))}
            >
                {/* Agrupados por de quién depende: el responsable no se repite en cada fila */}
                <ListaAgrupada
                    titulo="Motivos de rechazo"
                    grupos={RESPONSABLES.map((r) => ({
                        clave: r.imputable ? 'operacion' : 'cliente',
                        titulo: r.texto,
                        ayuda: r.ayuda,
                        filas: motivos
                            .filter((m) => m.imputable === r.imputable)
                            .map((m) => (
                                // Si no caben al lado del nombre (con el dedo llevan su palabra), las acciones bajan a su propia línea
                                <li
                                    key={m.id}
                                    data-fila=""
                                    className={cn(
                                        'flex flex-wrap items-center justify-between gap-x-3 gap-y-2 px-4 py-2.5 sm:px-5',
                                        !m.activo && 'text-muted-foreground',
                                    )}
                                >
                                    <div className="min-w-0 flex-1 basis-48">
                                        <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <span className={cn('font-semibold break-words', m.activo && 'text-foreground')}>{m.nombre}</span>
                                            {!m.activo && <EstadoBadge activo={false} />}
                                        </p>
                                        {/* Cuántas órdenes lo tienen: al desactivarlo o eliminarlo, esas lo conservan */}
                                        {m.usos > 0 && (
                                            <p className="text-muted-foreground text-xs tabular-nums">
                                                {fmt.numero(m.usos)} {m.usos === 1 ? 'orden' : 'órdenes'}
                                            </p>
                                        )}
                                    </div>
                                    <AccionesFila
                                        className="ml-auto"
                                        nombre={`el motivo ${m.nombre}`}
                                        activo={m.activo}
                                        urlEstado={editable ? route('parametros.motivos.estado', m.id) : undefined}
                                        onEditar={editable ? (boton) => abrirMotivo(m, boton) : undefined}
                                        urlEliminar={editable ? route('parametros.motivos.destroy', m.id) : undefined}
                                        consecuenciaEliminar={`Las próximas cargas de Drivin ya no lo reconocen; ${
                                            m.usos === 0
                                                ? 'ninguna orden lo tiene'
                                                : m.usos === 1
                                                  ? 'la orden que ya lo tiene lo conserva'
                                                  : `las ${fmt.numero(m.usos)} órdenes que ya lo tienen lo conservan`
                                        }. No se borra: queda en el historial.`}
                                        consecuencia="Las próximas cargas de Drivin ya no lo reconocen: esas órdenes guardan solo el texto del motivo. Las órdenes ya cargadas lo conservan."
                                    />
                                </li>
                            )),
                    }))}
                />
            </Seccion>

            <Seccion
                id="titulo-novedades"
                titulo="Tipos de novedad"
                descripcion="Lo que se anota al auditar las evidencias de una entrega. Los que sugiere la auditoría por sí sola conservan su nombre; su gravedad sí se puede ajustar."
                accion={botonNuevo('Nuevo tipo', () => abrirNovedad(null))}
            >
                {/* Agrupados por gravedad, de la más seria a la que no es falta: la gravedad se explica una vez */}
                <ListaAgrupada
                    titulo="Tipos de novedad"
                    grupos={[...SEVERIDADES].reverse().map((s) => ({
                        clave: s.valor,
                        titulo: (
                            <>
                                <span className={cn('size-2 shrink-0 rounded-full', s.marca)} aria-hidden="true" />
                                {s.texto}
                            </>
                        ),
                        ayuda: s.ayuda,
                        filas: novedades
                            .filter((n) => n.severidad === s.valor)
                            .map((n) => (
                                <li
                                    key={n.id}
                                    data-fila=""
                                    className={cn(
                                        'flex flex-wrap items-center justify-between gap-x-3 gap-y-2 px-4 py-2.5 sm:px-5',
                                        !n.activo && 'text-muted-foreground',
                                    )}
                                >
                                    <p className="flex min-w-0 flex-1 basis-48 flex-wrap items-center gap-x-2 gap-y-1">
                                        <span className={cn('font-semibold break-words', n.activo && 'text-foreground')}>{n.nombre}</span>
                                        {!n.activo && <EstadoBadge activo={false} />}
                                    </p>
                                    {/* Los que sugiere la auditoría no se eliminan: queda el hueco de Eliminar, alineado con los demás */}
                                    <AccionesFila
                                        className="ml-auto"
                                        nombre={`el tipo ${n.nombre}`}
                                        activo={n.activo}
                                        urlEstado={editable ? route('parametros.novedades.estado', n.id) : undefined}
                                        onEditar={editable ? (boton) => abrirNovedad(n, boton) : undefined}
                                        urlEliminar={editable && !n.sistema ? route('parametros.novedades.destroy', n.id) : undefined}
                                        consecuenciaEliminar="Ya no se ofrece al auditar; las auditorías que ya lo tienen lo conservan. No se borra: queda en el historial."
                                        consecuencia="Ya no se ofrece al auditar las evidencias. Las órdenes que ya lo tienen lo conservan."
                                    />
                                </li>
                            )),
                    }))}
                />
            </Seccion>

            <FormularioLateral
                abierto={abierto}
                onCambio={setAbierto}
                titulo={
                    editor?.tipo === 'novedad'
                        ? editor.registro
                            ? 'Editar tipo de novedad'
                            : 'Nuevo tipo de novedad'
                        : editor?.registro
                          ? 'Editar motivo de rechazo'
                          : 'Nuevo motivo de rechazo'
                }
                descripcion={
                    editor?.tipo === 'novedad'
                        ? 'Se ofrece al auditar las evidencias de cada entrega.'
                        : 'Escríbelo como llega en la columna de motivo de Drivin: así las cargas lo reconocen.'
                }
                onEnviar={guardar}
                procesando={editor?.tipo === 'novedad' ? formNovedad.processing : formMotivo.processing}
                textoEnviar={editor?.registro ? 'Guardar cambios' : 'Agregar'}
                recuperado={borrador.recuperado}
                onDescartar={borrador.descartar}
                focoAlCerrar={origen}
            >
                {editor?.tipo === 'novedad' ? (
                    <>
                        <Campo
                            id="nombre"
                            etiqueta="Nombre"
                            requerido
                            ayuda={novedadDelSistema ? 'Lo sugiere la auditoría por sí sola: su nombre no se cambia.' : undefined}
                            error={formNovedad.errors.nombre}
                        >
                            <Input
                                {...propsCampo('nombre', formNovedad.errors.nombre, novedadDelSistema ? 'nombre-ayuda' : undefined)}
                                required
                                maxLength={150}
                                autoComplete="off"
                                readOnly={Boolean(novedadDelSistema)}
                                value={formNovedad.data.nombre}
                                onChange={(e) => formNovedad.setData('nombre', e.target.value)}
                                className="read-only:bg-muted/50 h-10 rounded-lg"
                            />
                        </Campo>
                        <OpcionesSeveridad
                            valor={formNovedad.data.severidad}
                            onCambio={(v) => formNovedad.setData('severidad', v)}
                            error={formNovedad.errors.severidad}
                        />
                    </>
                ) : (
                    <>
                        <Campo id="nombre" etiqueta="Motivo" requerido error={formMotivo.errors.nombre}>
                            <Input
                                {...propsCampo('nombre', formMotivo.errors.nombre)}
                                required
                                maxLength={150}
                                autoComplete="off"
                                placeholder="Por ejemplo, Cliente ausente en domicilio"
                                value={formMotivo.data.nombre}
                                onChange={(e) => formMotivo.setData('nombre', e.target.value)}
                                className="h-10 rounded-lg"
                            />
                        </Campo>
                        <OpcionesResponsable
                            valor={formMotivo.data.imputable}
                            onCambio={(v) => formMotivo.setData('imputable', v)}
                            error={formMotivo.errors.imputable}
                        />
                    </>
                )}
            </FormularioLateral>
        </>
    );
}
function OpcionesSeveridad({ valor, onCambio, error }: { valor: Severidad | ''; onCambio: (v: Severidad) => void; error?: string }) {
    const marcas: Record<Severidad, string> = { ninguna: 'bg-good', leve: 'bg-warning', grave: 'bg-critical' };
    return (
        <OpcionesRadio
            variante="tarjeta"
            requerido
            id="severidad"
            etiqueta="Gravedad"
            valor={valor}
            onCambio={onCambio}
            error={error}
            opciones={SEVERIDADES.map((s) => ({ valor: s.valor, texto: s.texto, ayuda: s.ayuda, marca: marcas[s.valor] }))}
        />
    );
}

function OpcionesResponsable({ valor, onCambio, error }: { valor: boolean; onCambio: (v: boolean) => void; error?: string }) {
    return (
        <OpcionesRadio
            variante="tarjeta"
            requerido
            id="imputable"
            etiqueta="¿De quién depende?"
            valor={valor ? 'si' : 'no'}
            onCambio={(v) => onCambio(v === 'si')}
            error={error}
            opciones={[
                { valor: 'no', texto: 'Del cliente u otro', ayuda: 'Cliente ausente, dirección errada, reprogramación…' },
                { valor: 'si', texto: 'De la operación', ayuda: 'Producto averiado, no alcanzó el tiempo en ruta…' },
            ]}
        />
    );
}
