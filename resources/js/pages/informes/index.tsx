import { BotonFila, ConfirmarEliminar } from '@/components/admin/acciones';
import { Campo } from '@/components/admin/campo';
import { claseFocoLista, claseTd, claseTh, propsLista } from '@/components/admin/piezas';
import { AvisoBorrador } from '@/components/aviso-borrador';
import { BotonEnviar } from '@/components/boton-enviar';
import { Cifra, Cifras } from '@/components/cargas/piezas';
import { EscalaSemaforo, EstadoBadge as EstadoNivel, Panel } from '@/components/dashboard/piezas';
import { DialogoFormulario } from '@/components/dialogo-formulario';
import { CheckCircle2, ClipboardCheck, Download, EnRevision, Lock, MessageCircle, Pencil, Plus, Trash2, Undo2 } from '@/components/iconos';
import InputError from '@/components/input-error';
import { DialogoDescarga } from '@/components/linea/dialogo-descarga';
import { LINEA_LOGISTICA, MarcoLinea } from '@/components/linea/marco-linea';
import { NavegadorFecha } from '@/components/linea/navegador-fecha';
import { Selector } from '@/components/selector';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { useBorradorAlAbrir } from '@/hooks/use-borrador';
import { usePuede } from '@/hooks/use-puede';
import { fmt, semaforo } from '@/lib/formato';
import { propsCampo } from '@/lib/formularios';
import { cn } from '@/lib/utils';
import { router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useRef, useState } from 'react';

interface Accion {
    id: number;
    tipo: string;
    tipoLabel: string;
    descripcion: string | null;
    registradaPor: string | null;
}

interface Fila {
    id: number;
    auxiliar: string;
    auxiliarId: number | null;
    cedula: string | null;
    ruta: string | null;
    placa: string | null;
    asignadas: number;
    realizadas: number;
    pendientes: number;
    cumplimiento: number;
    /** En cuántas órdenes (paradas) iban las entregas, que se cuentan por producto. */
    ordenes: number;
    novedades: string;
    observacion: string | null;
    averias: number;
    devoluciones: number;
    faltantes: number;
    sinEvidencia: number;
    /** Evidencias completas (sí), con faltas (no) o sin información todavía (null). */
    pod: boolean | null;
    acciones: Accion[];
    /** Lo que sugieren los umbrales de Parámetros. */
    sugerencia: string | null;
}

interface Informe {
    id: number;
    empresa: string | null;
    sede: string | null;
    sucursal: string | null;
    ciudad: string | null;
    color: string | null;
    meta: number;
    estado: 'borrador' | 'seguimiento' | 'cerrado';
    estadoLabel: string;
    cerradoPor: string | null;
    cerradoEn: string | null;
    observaciones: string | null;
    sinAuditar: number;
    lineas: Fila[];
}

interface Resumen {
    registros: number;
    asignadas: number;
    realizadas: number;
    pendientes: number;
    cumplimiento: number | null;
    conNovedad: number;
    averias: number;
    devoluciones: number;
    faltantes: number;
    sinEvidencia: number;
    abiertos: number;
}

interface Props {
    fecha: string | null;
    /** El hoy del servidor y la jornada más reciente con informe (a la que vuelve el selector de fecha). */
    hoy: string;
    ultima: string | null;
    anterior: string | null;
    siguiente: string | null;
    sede: number | null;
    sedes: { id: number; nombre: string; empresa: string | null }[];
    informes: Informe[];
    resumen: Resumen;
    porCiudad: {
        ciudad: string;
        registros: number;
        asignadas: number;
        realizadas: number;
        pendientes: number;
        conNovedad: number;
        cumplimiento: number | null;
    }[];
    tiposAccion: { valor: string; texto: string }[];
    umbrales: { felicitacion: number; llamado: number };
}

const plural = (n: number, uno: string, varios: string) => `${fmt.numero(n)} ${n === 1 ? uno : varios}`;

export default function Informes({
    fecha,
    hoy,
    ultima,
    anterior,
    siguiente,
    sede,
    sedes,
    informes,
    resumen,
    porCiudad,
    tiposAccion,
    umbrales,
}: Props) {
    const puede = usePuede();
    const [descargar, setDescargar] = useState(false);
    // `focoAlCerrar`: el botón "Registrar acción" que abrió el formulario, para devolverle el foco al cerrar
    const [accion, setAccion] = useState<{ informe: Informe; fila: Fila; focoAlCerrar: HTMLElement } | null>(null);
    const [observacion, setObservacion] = useState<Fila | null>(null);

    const ir = (cambios: { fecha?: string | null; sede?: number | null }) => {
        const params = { fecha: cambios.fecha !== undefined ? cambios.fecha : fecha, sede: cambios.sede !== undefined ? cambios.sede : sede };
        router.get(route('informes.index'), Object.fromEntries(Object.entries(params).filter(([, v]) => v)), {
            preserveScroll: true,
            preserveState: true,
        });
    };

    const nivelDia = semaforo(resumen.cumplimiento);

    return (
        <MarcoLinea
            slug={LINEA_LOGISTICA}
            titulo={fecha ? `Informe diario · ${fmt.fechaMedia(fecha)}` : 'Informe diario'}
            seccion="informes"
            pestanas
            acciones={
                <div className="flex flex-wrap items-center gap-2">
                    {/* Moverse entre jornadas con informe */}
                    <NavegadorFecha
                        id="fecha-informe"
                        etiqueta="Jornada"
                        fecha={fecha}
                        hoy={hoy}
                        anterior={anterior}
                        siguiente={siguiente}
                        atajo={ultima ? { fecha: ultima, texto: ultima === hoy ? 'Ir a hoy' : 'Ir a la más reciente' } : null}
                        onIr={(f) => ir({ fecha: f })}
                    />
                    {sedes.length > 1 && (
                        <div className="w-52">
                            <label htmlFor="filtro-sede" className="sr-only">
                                Sede
                            </label>
                            <Selector
                                id="filtro-sede"
                                valor={sede ? String(sede) : ''}
                                onCambio={(v) => ir({ sede: v ? Number(v) : null })}
                                className="bg-card h-9 text-xs font-semibold"
                                opciones={[
                                    { valor: '', texto: 'Todas las sedes' },
                                    ...sedes.map((s) => ({ valor: String(s.id), texto: s.nombre, detalle: s.empresa ?? undefined })),
                                ]}
                            />
                        </div>
                    )}
                    {puede('informes.descargar') && (
                        <Button variant="outline" className="bg-card h-9 rounded-lg text-xs font-semibold" onClick={() => setDescargar(true)}>
                            <Download className="size-4" aria-hidden="true" />
                            Descargar Excel
                        </Button>
                    )}
                </div>
            }
        >
            {!fecha || informes.length === 0 ? (
                <section aria-labelledby="sin-informe" className="bg-card rounded-2xl border px-5 py-6 sm:px-6">
                    <h2 id="sin-informe" className="text-lg font-extrabold tracking-tight text-balance">
                        {fecha ? 'No hay informe para esta jornada' : 'Aún no hay informes'}
                    </h2>
                    <p className="text-muted-foreground mt-1 max-w-prose text-sm text-pretty">
                        El informe de cada sede y sucursal se arma solo al confirmar la preliquidación de Drivin de esa jornada, en Cargas Drivin.
                    </p>
                </section>
            ) : (
                <>
                    {/* Como la hoja "Dashboard Gerencial", en una franja */}
                    <div className="flex flex-col gap-2">
                        <Cifras>
                            <Cifra
                                etiqueta="Efectividad"
                                valor={fmt.pct(resumen.cumplimiento)}
                                detalle={nivelDia && <EstadoNivel nivel={nivelDia.nivel}>{nivelDia.texto}</EstadoNivel>}
                            />
                            <Cifra
                                etiqueta="Entregas"
                                valor={`${fmt.numero(resumen.realizadas)} de ${fmt.numero(resumen.asignadas)}`}
                                detalle={resumen.pendientes ? plural(resumen.pendientes, 'pendiente', 'pendientes') : 'Sin pendientes'}
                            />
                            <Cifra
                                etiqueta="Auxiliares"
                                valor={fmt.numero(resumen.registros)}
                                detalle={resumen.conNovedad ? plural(resumen.conNovedad, 'con novedad', 'con novedad') : 'Ninguno con novedad'}
                            />
                            <Cifra
                                etiqueta="Incidencias"
                                valor={fmt.numero(resumen.devoluciones + resumen.averias + resumen.faltantes)}
                                detalle={
                                    [
                                        resumen.devoluciones > 0 && plural(resumen.devoluciones, 'devolución', 'devoluciones'),
                                        resumen.averias > 0 && plural(resumen.averias, 'avería', 'averías'),
                                        resumen.faltantes > 0 && plural(resumen.faltantes, 'faltante', 'faltantes'),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ') || 'Ninguna'
                                }
                            />
                        </Cifras>
                        {/* La escala de la efectividad, la misma del Excel del informe: una vez, bajo las cifras */}
                        <EscalaSemaforo que="Efectividad, como en el Excel" />
                    </div>

                    {informes.map((informe) => (
                        <InformeSede
                            key={informe.id}
                            informe={informe}
                            unico={informes.length === 1}
                            onAccion={(fila, boton) => setAccion({ informe, fila, focoAlCerrar: boton })}
                            onObservacion={setObservacion}
                        />
                    ))}

                    {porCiudad.length > 1 && (
                        <Panel titulo="Resumen por ciudad" cuerpoClassName="px-0 pb-2">
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[640px] text-left text-sm">
                                    <caption className="sr-only">Resumen de la jornada por ciudad</caption>
                                    <thead className="text-muted-foreground border-y">
                                        <tr>
                                            {['Ciudad', 'Auxiliares', 'Asignadas', 'Realizadas', 'Pendientes', 'Con novedad', 'Efectividad'].map(
                                                (t) => (
                                                    <th key={t} scope="col" className={claseTh}>
                                                        {t}
                                                    </th>
                                                ),
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {porCiudad.map((c) => (
                                            <tr key={c.ciudad}>
                                                <th scope="row" className={cn(claseTd, 'font-semibold')}>
                                                    {c.ciudad}
                                                </th>
                                                <td className={cn(claseTd, 'tabular-nums')}>{c.registros}</td>
                                                <td className={cn(claseTd, 'tabular-nums')}>{c.asignadas}</td>
                                                <td className={cn(claseTd, 'tabular-nums')}>{c.realizadas}</td>
                                                <td className={cn(claseTd, 'tabular-nums')}>{c.pendientes}</td>
                                                <td className={cn(claseTd, 'tabular-nums')}>{c.conNovedad}</td>
                                                <td className={cn(claseTd, 'font-semibold tabular-nums')}>{fmt.pct(c.cumplimiento)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </Panel>
                    )}
                </>
            )}

            {descargar && (
                <DialogoDescarga
                    descripcion="Con las hojas Informe Diario, Seguimiento, Resumen por ciudad y Dashboard Gerencial."
                    fecha={fecha}
                    url={(desde, hasta) => route('informes.descargar', { desde, hasta, ...(sede ? { sede } : {}) })}
                    onCerrar={() => setDescargar(false)}
                />
            )}
            {accion && <DialogoAccion {...accion} tiposAccion={tiposAccion} umbrales={umbrales} onCerrar={() => setAccion(null)} />}
            {observacion && <DialogoObservacion fila={observacion} onCerrar={() => setObservacion(null)} />}
        </MarcoLinea>
    );
}

/**
 * El informe de una sede: su estado y su cierre arriba; cada auxiliar con sus entregas, novedades, evidencias y acción.
 * `unico`: es el único de la jornada, así que su efectividad ya está en las cifras de arriba (no se repite).
 */
function InformeSede({
    informe,
    unico,
    onAccion,
    onObservacion,
}: {
    informe: Informe;
    unico: boolean;
    onAccion: (f: Fila, boton: HTMLElement) => void;
    onObservacion: (f: Fila) => void;
}) {
    const puede = usePuede();
    const cerrado = informe.estado === 'cerrado';
    const [procesando, setProcesando] = useState(false);
    const titulo = [informe.sede, informe.sucursal].filter(Boolean).join(' · ') || 'Sin sede';
    const asignadas = informe.lineas.reduce((s, l) => s + l.asignadas, 0);
    const realizadas = informe.lineas.reduce((s, l) => s + l.realizadas, 0);
    const cumplimiento = asignadas ? (realizadas / asignadas) * 100 : null;
    const nivel = semaforo(cumplimiento);

    const cambiarEstado = (estado: 'seguimiento' | 'cerrado') =>
        router.patch(
            route('informes.estado', informe.id),
            { estado },
            { preserveScroll: true, onStart: () => setProcesando(true), onFinish: () => setProcesando(false) },
        );

    // Las celdas de cada auxiliar: las mismas en la tabla (desde 1280 px) y en los bloques (debajo)
    const trabajador = (l: Fila) => (
        <>
            <p className="font-semibold break-words">{l.auxiliar}</p>
            <p className="text-muted-foreground text-xs tabular-nums">{l.cedula ? `C.C. ${l.cedula}` : 'No está en Usuarios'}</p>
        </>
    );
    // La placa y el nombre de la ruta (el Excel dice "RUTA / placa"; aquí se lee la ruta de verdad)
    const operacion = (l: Fila) => (
        <>
            <p className="font-mono text-sm font-semibold">{l.placa ?? 'Sin placa'}</p>
            {l.ruta && (
                <p className="text-muted-foreground truncate text-xs" title={l.ruta}>
                    {l.ruta}
                </p>
            )}
        </>
    );
    // Asignadas, realizadas y pendientes (por producto), con las órdenes en que iban
    const entregas = (l: Fila) => (
        <div className="tabular-nums">
            <p className="font-semibold">
                {l.realizadas} de {l.asignadas}
            </p>
            <p className={cn('text-xs', l.pendientes > 0 ? 'text-warning font-medium' : 'text-muted-foreground')}>
                {l.pendientes === 0 ? 'Sin pendientes' : plural(l.pendientes, 'pendiente', 'pendientes')}
            </p>
            {l.ordenes > 0 && <p className="text-muted-foreground text-xs">En {plural(l.ordenes, 'orden', 'órdenes')}</p>}
        </div>
    );
    const efectividad = (l: Fila) => {
        const nivelFila = semaforo(l.cumplimiento);
        return nivelFila ? (
            <EstadoNivel nivel={nivelFila.nivel}>
                {fmt.pct(l.cumplimiento)}
                <span className="sr-only">: {nivelFila.texto}</span>
            </EstadoNivel>
        ) : (
            <span>—</span>
        );
    };
    const novedades = (l: Fila) => (
        <div className="text-xs leading-relaxed">
            <p className={cn('text-pretty', l.novedades === 'Sin novedad' && 'text-muted-foreground')}>{l.novedades}</p>
            {l.observacion && (
                <p className="mt-1 flex items-start gap-1.5">
                    <MessageCircle className="text-primary mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                    <span>
                        <span className="sr-only">Observación: </span>
                        {l.observacion}
                    </span>
                </p>
            )}
            {!cerrado && puede('informes.editar') && (
                <button
                    type="button"
                    onClick={() => onObservacion(l)}
                    className="text-primary focus-visible:ring-ring mt-1 inline-flex min-h-6 items-center gap-1 rounded-sm text-xs font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
                >
                    <Pencil className="size-3" aria-hidden="true" />
                    {l.observacion ? 'Editar observación' : 'Agregar observación'}
                    <span className="sr-only"> de {l.auxiliar}</span>
                </button>
            )}
        </div>
    );
    // Averías, devoluciones y faltantes: solo las que hubo
    const incidencias = (l: Fila) => (
        <div className="text-xs">
            {l.averias + l.devoluciones + l.faltantes === 0 ? (
                <span className="text-muted-foreground">Ninguna</span>
            ) : (
                <ul role="list" className="grid gap-0.5">
                    {l.devoluciones > 0 && <li className="font-semibold">{plural(l.devoluciones, 'devolución', 'devoluciones')}</li>}
                    {l.averias > 0 && <li className="text-critical font-semibold">{plural(l.averias, 'avería', 'averías')}</li>}
                    {l.faltantes > 0 && <li className="text-warning font-semibold">{plural(l.faltantes, 'faltante', 'faltantes')}</li>}
                </ul>
            )}
        </div>
    );
    const evidencias = (l: Fila) => (
        <div className="text-xs">
            {l.pod === true ? (
                <span className="text-good font-semibold">Sí</span>
            ) : l.pod === false ? (
                <span className="text-critical font-semibold">
                    No
                    {l.sinEvidencia > 0 && (
                        <span className="text-muted-foreground block font-normal">
                            {plural(l.sinEvidencia, 'orden sin fotos', 'órdenes sin fotos')}
                        </span>
                    )}
                </span>
            ) : (
                <span className="text-muted-foreground">Sin auditar</span>
            )}
        </div>
    );
    // Las acciones de la persona con Editar y Eliminar a la vista. Si se elimina una, el foco pasa a la siguiente o a
    // "Registrar acción" (también es una fila de la lista para eso), y si no queda nada, a la celda
    const acciones = (l: Fila) => (
        <div {...propsLista} className={cn('rounded-md text-xs', claseFocoLista)}>
            {l.acciones.length > 0 && (
                <ul role="list" className="grid gap-2">
                    {l.acciones.map((a) => (
                        <AccionRegistrada key={a.id} accion={a} auxiliar={l.auxiliar} editable={!cerrado} />
                    ))}
                </ul>
            )}
            {!cerrado && l.auxiliarId && puede('seguimiento.registrar') && (
                <div data-fila="" className="mt-1">
                    <button
                        type="button"
                        onClick={(e) => onAccion(l, e.currentTarget)}
                        // 24 px de alto aunque el texto sea pequeño (WCAG 2.5.8)
                        className="text-primary focus-visible:ring-ring inline-flex min-h-6 items-center gap-1 rounded-sm text-xs font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
                    >
                        <Plus className="size-3" aria-hidden="true" />
                        Registrar acción
                        <span className="sr-only"> para {l.auxiliar}</span>
                    </button>
                </div>
            )}
            {l.acciones.length === 0 && (cerrado || !l.auxiliarId || !puede('seguimiento.registrar')) && (
                <span className="text-muted-foreground">Sin acción</span>
            )}
        </div>
    );

    return (
        <Panel
            titulo={
                <span className="flex flex-wrap items-center gap-2">
                    {informe.color && <span className="size-2.5 rounded-full" style={{ backgroundColor: informe.color }} aria-hidden="true" />}
                    {titulo}
                    <span
                        className={cn(
                            'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[0.72rem] font-semibold',
                            cerrado
                                ? 'bg-muted text-muted-foreground'
                                : informe.estado === 'seguimiento'
                                  ? 'bg-warning-soft text-warning'
                                  : 'bg-secondary text-secondary-foreground',
                        )}
                    >
                        {cerrado ? <Lock className="size-3.5" aria-hidden="true" /> : <EnRevision className="size-3.5" aria-hidden="true" />}
                        {informe.estadoLabel}
                    </span>
                </span>
            }
            descripcion={
                <>
                    {[informe.empresa, informe.ciudad].filter(Boolean).join(' · ')}
                    {!unico && cumplimiento !== null && (
                        <>
                            {' · '}Efectividad <strong className="text-foreground">{fmt.pct(cumplimiento)}</strong>
                            {nivel && ` (${nivel.texto.toLowerCase()})`}
                        </>
                    )}
                    {/* La meta de la sede es un dato aparte: la efectividad se califica con la escala del Excel */}
                    {' · '}Meta de la sede {fmt.pctEntero(informe.meta)}
                    {cerrado && informe.cerradoPor && <> · Cerrado por {informe.cerradoPor}</>}
                </>
            }
            acciones={
                puede('informes.cerrar') && (
                    <div className="flex flex-wrap gap-2">
                        {informe.estado === 'borrador' && (
                            <Button
                                variant="outline"
                                className="h-8 rounded-lg text-xs"
                                disabled={procesando}
                                onClick={() => cambiarEstado('seguimiento')}
                            >
                                <EnRevision className="size-3.5" aria-hidden="true" />
                                Pasar a seguimiento
                            </Button>
                        )}
                        {cerrado ? (
                            <Button
                                variant="outline"
                                className="h-8 rounded-lg text-xs"
                                disabled={procesando}
                                onClick={() => cambiarEstado('seguimiento')}
                            >
                                <Undo2 className="size-3.5" aria-hidden="true" />
                                Reabrir
                            </Button>
                        ) : (
                            <Button className="h-8 rounded-lg text-xs" disabled={procesando} onClick={() => cambiarEstado('cerrado')}>
                                <CheckCircle2 className="size-3.5" aria-hidden="true" />
                                Cerrar informe
                            </Button>
                        )}
                    </div>
                )
            }
            cuerpoClassName="px-0 pb-0"
        >
            {informe.sinAuditar > 0 && !cerrado && (
                <p className="bg-warning-soft/60 text-warning mx-5 mb-3 flex flex-wrap items-center gap-2 rounded-lg px-3 py-2 text-xs font-medium">
                    <ClipboardCheck className="size-4" aria-hidden="true" />
                    {plural(informe.sinAuditar, 'orden aprobada sin auditar', 'órdenes aprobadas sin auditar')}: se auditan en Auditoría POD.
                </p>
            )}

            {/* Desde 1280 px, la tabla del informe (como su Excel), a sangre dentro de la tarjeta de la sede */}
            <div className="hidden border-t xl:block">
                <table className="w-full table-fixed text-left text-sm">
                    <caption className="sr-only">Informe de {titulo}</caption>
                    <colgroup>
                        {['18%', '13%', '11%', '10%', '17%', '9%', '9%', '13%'].map((ancho, i) => (
                            <col key={i} style={{ width: ancho }} />
                        ))}
                    </colgroup>
                    <thead className="text-muted-foreground border-b">
                        <tr>
                            {['Trabajador', 'Operación', 'Entregas', 'Efectividad', 'Novedades', 'Incidencias', 'Evidencias', 'Acción'].map((t) => (
                                <th key={t} scope="col" className={claseTh}>
                                    {t}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {informe.lineas.map((l) => (
                            <tr key={l.id} className="align-top">
                                <th scope="row" className={cn(claseTd, 'font-normal')}>
                                    {trabajador(l)}
                                </th>
                                <td className={claseTd}>{operacion(l)}</td>
                                <td className={claseTd}>{entregas(l)}</td>
                                <td className={claseTd}>{efectividad(l)}</td>
                                <td className={claseTd}>{novedades(l)}</td>
                                <td className={claseTd}>{incidencias(l)}</td>
                                <td className={claseTd}>{evidencias(l)}</td>
                                <td className={claseTd}>{acciones(l)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {/* Debajo de 1280 px, un bloque por auxiliar con cada dato rotulado: nada se desplaza de lado */}
            <ul role="list" aria-label={`Informe de ${titulo}`} className="divide-y border-t xl:hidden">
                {informe.lineas.map((l) => (
                    <li key={l.id} className="grid gap-3 px-5 py-4">
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">{trabajador(l)}</div>
                            {efectividad(l)}
                        </div>
                        <dl className="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-x-3 gap-y-2 text-sm sm:grid-cols-[7.5rem_minmax(0,1fr)]">
                            {(
                                [
                                    ['Operación', operacion(l)],
                                    ['Entregas', entregas(l)],
                                    ['Novedades', novedades(l)],
                                    ['Incidencias', incidencias(l)],
                                    ['Evidencias', evidencias(l)],
                                    ['Acción', acciones(l)],
                                ] as const
                            ).map(([rotulo, valor]) => (
                                <div key={rotulo} className="contents">
                                    <dt className="text-muted-foreground text-xs font-semibold">{rotulo}</dt>
                                    <dd className="min-w-0">{valor}</dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>

            <ObservacionesInforme informe={informe} />
        </Panel>
    );
}

const COLOR_ACCION: Record<string, string> = {
    felicitacion: 'bg-good-soft text-good',
    retroalimentacion: 'bg-warning-soft text-warning',
    llamado_atencion: 'bg-critical-soft text-critical',
    llamado_escrito: 'bg-critical-soft text-critical',
};

/**
 * Una acción registrada a la persona: su tipo y detalle y, debajo, Editar y Eliminar a la vista
 * (components/admin/acciones.tsx), con el nombre de la persona en lo que oye un lector de pantalla.
 */
function AccionRegistrada({ accion, auxiliar, editable }: { accion: Accion; auxiliar: string; editable: boolean }) {
    const puede = usePuede();
    const [editando, setEditando] = useState(false);
    const [eliminando, setEliminando] = useState(false);
    const botonEditar = useRef<HTMLButtonElement>(null);
    const botonEliminar = useRef<HTMLButtonElement>(null);
    const deCual = `${accion.tipoLabel.toLowerCase()} de ${auxiliar}`;
    return (
        <li data-fila="">
            <span className={cn('inline-flex rounded-full px-2 py-0.5 text-[0.7rem] font-semibold', COLOR_ACCION[accion.tipo])}>
                {accion.tipoLabel}
            </span>
            {accion.descripcion && <span className="mt-0.5 block break-words">{accion.descripcion}</span>}
            {editable && puede('seguimiento.registrar') && (
                <>
                    <div className="mt-1 flex flex-wrap items-center gap-1">
                        <BotonFila ref={botonEditar} texto="Editar" de={deCual} icono={Pencil} onClick={() => setEditando(true)} />
                        <BotonFila ref={botonEliminar} texto="Eliminar" de={deCual} icono={Trash2} peligro onClick={() => setEliminando(true)} />
                    </div>
                    <ConfirmarEliminar
                        abierto={eliminando}
                        titulo={`¿Eliminar la acción «${accion.tipoLabel}» de ${auxiliar}?`}
                        url={route('seguimiento.eliminar', accion.id)}
                        consecuencia="Deja de contar en el seguimiento de la persona. No se borra: queda en el historial, con quién y cuándo se eliminó."
                        onCerrar={() => setEliminando(false)}
                        origen={botonEliminar}
                    />
                    {editando && <DialogoEditarAccion accion={accion} focoAlCerrar={botonEditar.current} onCerrar={() => setEditando(false)} />}
                </>
            )}
        </li>
    );
}

function DialogoEditarAccion({ accion, focoAlCerrar, onCerrar }: { accion: Accion; focoAlCerrar: HTMLElement | null; onCerrar: () => void }) {
    const { tiposAccion } = usePage<{ tiposAccion: Props['tiposAccion'] }>().props;
    const form = useForm({ tipo: accion.tipo, descripcion: accion.descripcion ?? '' });
    const borrador = useBorradorAlAbrir('informe-accion-corregir', accion.id, form);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing) return;
        form.put(route('seguimiento.actualizar', accion.id), {
            preserveScroll: true,
            onSuccess: () => {
                borrador.limpiar();
                onCerrar();
            },
        });
    };

    return (
        <DialogoFormulario
            titulo="Editar la acción"
            descripcion="Corrige el tipo o el detalle de lo que se registró."
            focoAlCerrar={focoAlCerrar}
            onCerrar={onCerrar}
            onEnviar={enviar}
            procesando={form.processing}
            textoEnviar="Guardar cambios"
            borrador={borrador}
        >
            <Campo id="tipo-accion" etiqueta="Acción" requerido error={form.errors.tipo}>
                <Selector
                    {...propsCampo('tipo-accion', form.errors.tipo)}
                    valor={form.data.tipo}
                    onCambio={(v) => form.setData('tipo', v)}
                    opciones={tiposAccion}
                />
            </Campo>
            <Campo id="detalle-accion" etiqueta="Detalle" error={form.errors.descripcion}>
                <Textarea
                    {...propsCampo('detalle-accion', form.errors.descripcion)}
                    rows={3}
                    maxLength={500}
                    value={form.data.descripcion}
                    onChange={(e) => form.setData('descripcion', e.target.value)}
                />
            </Campo>
        </DialogoFormulario>
    );
}

function ObservacionesInforme({ informe }: { informe: Informe }) {
    const puede = usePuede();
    const editable = informe.estado !== 'cerrado' && puede('informes.editar');
    const form = useForm({ observaciones: informe.observaciones ?? '' });
    // Lo escrito sin guardar sigue aquí al volver al informe (otro día, otra página)
    const borrador = useBorradorAlAbrir('informe-observaciones', informe.id, form);

    if (!editable) {
        return informe.observaciones ? (
            <p className="border-t px-5 py-4 text-sm">
                <span className="font-semibold">Observaciones:</span> {informe.observaciones}
            </p>
        ) : null;
    }

    const id = `observaciones-${informe.id}`;
    const guardar = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing) return;
        form.patch(route('informes.observaciones', informe.id), {
            preserveScroll: true,
            // Lo guardado es el nuevo punto de partida: el botón se va hasta que se escriba otra cosa, y el foco
            // (que estaba en él) vuelve al campo
            onSuccess: () => {
                borrador.limpiar(form.data);
                form.setDefaults();
                document.getElementById(id)?.focus();
            },
        });
    };

    return (
        <form onSubmit={guardar} className="grid gap-2 border-t px-5 py-4">
            <label htmlFor={id} className="text-sm font-semibold">
                Observaciones del informe
            </label>
            {borrador.recuperado && <AvisoBorrador onDescartar={borrador.descartar} className="rounded-lg px-3 py-2" />}
            <textarea
                id={id}
                rows={2}
                maxLength={1000}
                value={form.data.observaciones}
                onChange={(e) => form.setData('observaciones', e.target.value)}
                aria-describedby={form.errors.observaciones ? `${id}-error` : undefined}
                className="border-input bg-background focus-visible:border-ring focus-visible:ring-ring/25 w-full rounded-lg border px-3 py-2 text-sm leading-relaxed transition-[color,border-color,box-shadow] focus-visible:ring-[3px] focus-visible:outline-hidden"
            />
            <InputError id={`${id}-error`} message={form.errors.observaciones} />
            {form.isDirty && (
                <BotonEnviar procesando={form.processing} textoProcesando="Guardando…" variant="outline" className="h-8 w-fit rounded-lg text-xs">
                    Guardar observaciones
                </BotonEnviar>
            )}
        </form>
    );
}

function DialogoAccion({
    informe,
    fila,
    tiposAccion,
    umbrales,
    focoAlCerrar,
    onCerrar,
}: {
    informe: Informe;
    fila: Fila;
    focoAlCerrar: HTMLElement;
    tiposAccion: Props['tiposAccion'];
    umbrales: Props['umbrales'];
    onCerrar: () => void;
}) {
    const form = useForm({ user_id: fila.auxiliarId, informe_id: informe.id, tipo: fila.sugerencia ?? '', descripcion: '' });
    const borrador = useBorradorAlAbrir('informe-accion', fila.id, form);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing) return;
        form.post(route('seguimiento.registrar'), {
            preserveScroll: true,
            onSuccess: () => {
                borrador.limpiar();
                onCerrar();
            },
        });
    };

    const porQue =
        fila.sugerencia === 'felicitacion'
            ? `Efectividad del ${fmt.pct(fila.cumplimiento)} y sin novedades.`
            : fila.sugerencia === 'llamado_atencion'
              ? `Efectividad por debajo del ${fmt.pctEntero(umbrales.llamado)}.`
              : fila.sugerencia === 'retroalimentacion'
                ? fila.novedades && fila.novedades !== 'Sin novedad'
                    ? `Novedades del día: ${fila.novedades}.`
                    : `Efectividad del ${fmt.pct(fila.cumplimiento)}, por debajo del ${fmt.pctEntero(umbrales.felicitacion)} de la felicitación.`
                : null;

    return (
        <DialogoFormulario
            titulo={`Acción para ${fila.auxiliar}`}
            focoAlCerrar={focoAlCerrar}
            descripcion={`${[informe.sede, informe.sucursal].filter(Boolean).join(' · ')} · ${fmt.numero(fila.realizadas)} de ${fmt.numero(fila.asignadas)} entregas (${fmt.pct(fila.cumplimiento)}). ${fila.novedades}.`}
            onCerrar={onCerrar}
            onEnviar={enviar}
            procesando={form.processing}
            textoEnviar="Registrar acción"
            borrador={borrador}
        >
            <fieldset className="grid gap-2" aria-describedby={form.errors.tipo ? 'tipo-error' : porQue ? 'tipo-sugerencia' : undefined}>
                <legend className="mb-1 text-sm font-medium">
                    Qué se hace <span aria-hidden="true">*</span>
                </legend>
                {porQue && (
                    <p id="tipo-sugerencia" className="text-muted-foreground -mt-1 mb-1 text-xs">
                        Sugerida por los umbrales de Parámetros: {porQue}
                    </p>
                )}
                <div className="grid gap-1.5 sm:grid-cols-2">
                    {tiposAccion.map((t) => {
                        const elegido = form.data.tipo === t.valor;
                        const id = `tipo-${t.valor}`;
                        return (
                            <label
                                key={t.valor}
                                htmlFor={id}
                                className={cn(
                                    'has-[:focus-visible]:border-ring has-[:focus-visible]:ring-ring/25 flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm transition-[color,border-color,box-shadow] has-[:focus-visible]:ring-[3px]',
                                    elegido ? 'border-primary bg-secondary font-semibold' : 'hover:bg-muted/60',
                                )}
                            >
                                <input
                                    id={id}
                                    type="radio"
                                    name="tipo"
                                    value={t.valor}
                                    checked={elegido}
                                    onChange={() => form.setData('tipo', t.valor)}
                                    className="accent-primary size-4 shrink-0 outline-hidden"
                                />
                                <span className="flex-1">{t.texto}</span>
                                {fila.sugerencia === t.valor && (
                                    <span className="bg-brand-coral-soft text-brand-coral-ink rounded-full px-1.5 py-0.5 text-[0.65rem] font-bold">
                                        Sugerida
                                    </span>
                                )}
                            </label>
                        );
                    })}
                </div>
                <InputError id="tipo-error" message={form.errors.tipo} />
            </fieldset>

            <div className="grid gap-1.5">
                <label htmlFor="descripcion-accion" className="text-sm font-medium">
                    Detalle
                </label>
                <textarea
                    id="descripcion-accion"
                    rows={3}
                    maxLength={500}
                    placeholder="Ej.: Se le recuerda tomar la foto de la fachada y de la remesa firmada."
                    value={form.data.descripcion}
                    onChange={(e) => form.setData('descripcion', e.target.value)}
                    aria-describedby={form.errors.descripcion ? 'descripcion-accion-error' : undefined}
                    className="border-input bg-background focus-visible:border-ring focus-visible:ring-ring/25 w-full rounded-lg border px-3 py-2 text-sm leading-relaxed transition-[color,border-color,box-shadow] focus-visible:ring-[3px] focus-visible:outline-hidden"
                />
                <InputError id="descripcion-accion-error" message={form.errors.descripcion} />
            </div>
        </DialogoFormulario>
    );
}

function DialogoObservacion({ fila, onCerrar }: { fila: Fila; onCerrar: () => void }) {
    const form = useForm({ observacion: fila.observacion ?? '' });
    const borrador = useBorradorAlAbrir('informe-observacion', fila.id, form);

    const enviar = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing) return;
        form.patch(route('informes.observacion', fila.id), {
            preserveScroll: true,
            onSuccess: () => {
                borrador.limpiar();
                onCerrar();
            },
        });
    };

    return (
        <DialogoFormulario
            titulo={`Observación sobre ${fila.auxiliar}`}
            descripcion="Se suma a las novedades de su fila en el informe y en el Excel. Se conserva aunque el informe se recalcule."
            onCerrar={onCerrar}
            onEnviar={enviar}
            procesando={form.processing}
            textoEnviar="Guardar"
            borrador={borrador}
        >
            <div className="grid gap-1.5">
                <label htmlFor="observacion-fila" className="text-sm font-medium">
                    Observación
                </label>
                <textarea
                    id="observacion-fila"
                    rows={3}
                    maxLength={500}
                    autoFocus
                    value={form.data.observacion}
                    onChange={(e) => form.setData('observacion', e.target.value)}
                    aria-describedby={form.errors.observacion ? 'observacion-fila-error' : undefined}
                    className="border-input bg-background focus-visible:border-ring focus-visible:ring-ring/25 w-full rounded-lg border px-3 py-2 text-sm leading-relaxed transition-[color,border-color,box-shadow] focus-visible:ring-[3px] focus-visible:outline-hidden"
                />
                <InputError id="observacion-fila-error" message={form.errors.observacion} />
            </div>
        </DialogoFormulario>
    );
}
