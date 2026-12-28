import { AccionesFila, ANCHO_ACCIONES } from '@/components/admin/acciones';
import { BarraFiltros, CampoBusqueda, FiltroLista, useFiltros } from '@/components/admin/filtros';
import {
    agrupar,
    claseTd,
    claseTh,
    contenedorModulo,
    DatosBloque,
    EncabezadoGrupo,
    EncabezadoModulo,
    EstadoVacio,
    FilaBloque,
    FilaTabla,
    ListaBloques,
    Paginacion,
    SinResultados,
    Tabla,
} from '@/components/admin/piezas';
import { AlertTriangle, ChevronLeft, ChevronRight, Clock3, Plus } from '@/components/iconos';
import { RangoFechas } from '@/components/rango-fechas';
import { Button } from '@/components/ui/button';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fmt } from '@/lib/formato';
import { duracion, enReloj, horaCorta } from '@/lib/horas';
import { pesos } from '@/lib/pesos';
import { cn } from '@/lib/utils';
import { type Paginado } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { Fragment, type ReactNode, useState } from 'react';
import { type DatosFormulario, type FilaTurno, FormularioTurno } from './formulario';

interface Props extends DatosFormulario {
    turnos: Paginado<FilaTurno>;
    /** De todos los turnos que cumplen los filtros, no solo los de la página. */
    resumen: { turnos: number; personas: number; sinTarifa: number; extras: number; recargo: number; total: number | null };
    /** Si ya hay algún turno registrado (en cualquier fecha). */
    hay: boolean;
    filtros: { lugar: string; q: string; desde: string; hasta: string };
    primera: string | null;
    semanas: { anterior: [string, string]; siguiente: [string, string] | null };
    /** Si ve los valores en pesos (su rol ve las tarifas). */
    conValores: boolean;
}

/**
 * El cuadro de operaciones: cada turno trabajado, con sus horas extra, sus recargos y su valor ya calculados. Agrupado
 * por día, del más reciente al más antiguo.
 */
export default function Turnos({ turnos, resumen, hay, filtros, primera, semanas, conValores, ...datos }: Props) {
    const puede = usePuede();
    const { valores, cambiar, limpiar } = useFiltros(route('turnos.index'), filtros);
    const [formulario, setFormulario] = useState<{ turno: FilaTurno | null; origen: HTMLElement | null } | null>(null);
    const filtrado = valores.lugar !== '' || valores.q !== '';

    const irA = ([desde, hasta]: [string, string]) => ({
        href: route('turnos.index', { ...(valores.lugar && { lugar: valores.lugar }), ...(valores.q && { q: valores.q }), desde, hasta }),
        preserveScroll: true,
    });

    const botonNuevo = (texto: string) => (
        <Button onClick={() => setFormulario({ turno: null, origen: null })} className="h-10 rounded-lg px-4 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            {texto}
        </Button>
    );

    const personaDe = (t: FilaTurno) => (
        <div className="min-w-0">
            <p className="text-foreground font-semibold break-words">{t.persona ?? 'Persona eliminada'}</p>
            {t.cedula && <p className="text-muted-foreground text-xs tabular-nums">C.C. {t.cedula}</p>}
        </div>
    );
    const lugarDe = (t: FilaTurno) => (
        <div className="min-w-0">
            <p className="break-words">
                {t.servicio} · <span className={cn(t.placa && 'font-mono text-[0.8rem] font-semibold tracking-wide')}>{t.placa ?? 'Bodega'}</span>
            </p>
            {(t.analista || t.ciudad) && (
                <p className="text-muted-foreground text-xs break-words">{[t.analista, t.ciudad].filter(Boolean).join(' · ')}</p>
            )}
        </div>
    );
    const horasDe = (t: FilaTurno) => (
        <div className="tabular-nums">
            <p className="whitespace-nowrap">
                {horaCorta(t.inicio)} a {horaCorta(t.fin)}
            </p>
            <p className="text-muted-foreground text-xs">
                {duracion(t.minutos)}
                {t.otroDia && ', hasta el día siguiente'}
            </p>
        </div>
    );
    const tiempo = (minutos: number | null) => (
        <span className={cn('tabular-nums', !minutos && 'text-muted-foreground')}>{minutos === null ? '—' : enReloj(minutos)}</span>
    );
    const totalDe = (t: FilaTurno) =>
        t.total === null ? (
            <span className="text-warning text-xs font-semibold">Sin tarifa</span>
        ) : (
            <span className="font-semibold tabular-nums">{pesos(t.total)}</span>
        );
    const accionesDe = (t: FilaTurno, lugar?: 'pie') => (
        <AccionesFila
            lugar="pie"
            // En la tabla no hay activar ni desactivar: Editar y Eliminar van juntos, a la derecha
            className={lugar ? undefined : 'flex-nowrap justify-end gap-1 border-0 pt-0'}
            nombre={`el turno de ${t.persona} del ${fmt.fechaMedia(t.fecha)}`}
            activo
            consecuencia=""
            onEditar={puede('turnos.editar') ? (boton) => setFormulario({ turno: t, origen: boton }) : undefined}
            urlEliminar={puede('turnos.eliminar') ? route('turnos.destroy', t.id) : undefined}
            consecuenciaEliminar="Sale del cuadro y deja de cobrarse. No se borra: queda en el historial, con quién lo eliminó y cuándo."
        />
    );
    const tituloDia = (t: FilaTurno) => (
        <span className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
            <span className="first-letter:uppercase">{fmt.fechaLarga(t.fecha)}</span>
            {t.dominical && (
                <span className="bg-warning-soft text-warning rounded-full px-2 py-0.5 text-xs font-semibold">
                    {t.festivo ? 'Festivo' : 'Domingo'}: tarifa dominical
                </span>
            )}
        </span>
    );

    const dias = agrupar(turnos.data, (t) => t.fecha);
    const columnas = conValores
        ? ['21%', '21%', '15%', '8%', '8%', '8%', '10%', ANCHO_ACCIONES]
        : ['25%', '25%', '17%', '8%', '8%', '8%', ANCHO_ACCIONES];

    return (
        <AppLayout>
            <Head title="Cuadro de operaciones" />

            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Cuadro de operaciones"
                    descripcion="Cada turno trabajado, con sus horas de inicio y fin. Las horas extra, los recargos y el valor se calculan solos."
                    accion={hay && puede('turnos.registrar') && botonNuevo('Registrar turnos')}
                />

                {!hay ? (
                    <EstadoVacio
                        icono={Clock3}
                        titulo="Aún no hay turnos"
                        texto="Registra quién trabajó, dónde y a qué horas. El sistema calcula las horas extra, los recargos y el valor."
                        accion={puede('turnos.registrar') && botonNuevo('Registrar el primer turno')}
                    />
                ) : (
                    <>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button asChild variant="outline" size="icon" className="size-10 rounded-lg">
                                <Link {...irA(semanas.anterior)} aria-label="Semana anterior">
                                    <ChevronLeft className="size-4" aria-hidden="true" />
                                </Link>
                            </Button>
                            <RangoFechas
                                desde={filtros.desde}
                                hasta={filtros.hasta}
                                activo
                                primera={primera}
                                onAplicar={(desde, hasta) => {
                                    cambiar('desde', desde, { inmediato: false });
                                    cambiar('hasta', hasta);
                                }}
                            />
                            {semanas.siguiente && (
                                <Button asChild variant="outline" size="icon" className="size-10 rounded-lg">
                                    <Link {...irA(semanas.siguiente)} aria-label="Semana siguiente">
                                        <ChevronRight className="size-4" aria-hidden="true" />
                                    </Link>
                                </Button>
                            )}
                        </div>

                        <Resumen resumen={resumen} />

                        <BarraFiltros
                            resumen={
                                turnos.total
                                    ? `${fmt.numero(turnos.total)} ${turnos.total === 1 ? 'turno' : 'turnos'}`
                                    : 'Ningún turno en estas fechas con estos filtros.'
                            }
                            soloAnunciar={turnos.total === 0}
                            activos={filtrado}
                            onLimpiar={() => limpiar(['desde', 'hasta'])}
                            idBusqueda="buscar-turnos"
                        >
                            <CampoBusqueda
                                id="buscar-turnos"
                                etiqueta="Buscar turnos"
                                placeholder="Buscar por persona, cédula, placa o analista"
                                valor={valores.q}
                                onCambio={(v) => cambiar('q', v, { inmediato: false })}
                            />
                            {datos.lugares.length > 1 && (
                                <FiltroLista
                                    id="filtro-lugar"
                                    etiqueta="Lugar"
                                    className="sm:w-72"
                                    valor={valores.lugar}
                                    onCambio={(v) => cambiar('lugar', v)}
                                    opciones={[
                                        { valor: '', texto: 'Todos los lugares' },
                                        ...datos.lugares.map((l) => ({ valor: l.clave, texto: l.nombre, detalle: l.detalle })),
                                    ]}
                                />
                            )}
                        </BarraFiltros>

                        {turnos.data.length === 0 ? (
                            <SinResultados
                                texto={
                                    filtrado ? 'Ningún turno en estas fechas coincide con los filtros.' : 'No hay turnos registrados en estas fechas.'
                                }
                            />
                        ) : (
                            <>
                                <div className="hidden lg:block">
                                    <Tabla titulo="Cuadro de operaciones" minimo="min-w-[960px]" columnas={columnas}>
                                        <thead className="text-muted-foreground border-b">
                                            <tr>
                                                <th scope="col" className={claseTh}>
                                                    Persona
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Servicio
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Horas
                                                </th>
                                                <th scope="col" className={cn(claseTh, 'text-right')}>
                                                    Extra diurna
                                                </th>
                                                <th scope="col" className={cn(claseTh, 'text-right')}>
                                                    Extra nocturna
                                                </th>
                                                <th scope="col" className={cn(claseTh, 'text-right')}>
                                                    Recargo noct.
                                                </th>
                                                {conValores && (
                                                    <th scope="col" className={cn(claseTh, 'text-right')}>
                                                        Valor
                                                    </th>
                                                )}
                                                <th scope="col" className={claseTh}>
                                                    <span className="sr-only">Acciones</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        {dias.map((dia) => (
                                            <tbody key={dia.clave} className="divide-y border-b last:border-b-0">
                                                <EncabezadoGrupo columnas={columnas.length}>{tituloDia(dia.filas[0])}</EncabezadoGrupo>
                                                {dia.filas.map((t) => (
                                                    <FilaTabla key={t.id}>
                                                        <th scope="row" className={cn(claseTd, 'font-normal')}>
                                                            {personaDe(t)}
                                                        </th>
                                                        <td className={claseTd}>{lugarDe(t)}</td>
                                                        <td className={claseTd}>{horasDe(t)}</td>
                                                        <td className={cn(claseTd, 'text-right')}>{tiempo(t.extraDiurna)}</td>
                                                        <td className={cn(claseTd, 'text-right')}>{tiempo(t.extraNocturna)}</td>
                                                        <td className={cn(claseTd, 'text-right')}>{tiempo(t.recargoNocturno)}</td>
                                                        {conValores && <td className={cn(claseTd, 'text-right')}>{totalDe(t)}</td>}
                                                        <td className={claseTd}>{accionesDe(t)}</td>
                                                    </FilaTabla>
                                                ))}
                                            </tbody>
                                        ))}
                                    </Tabla>
                                </div>
                                <ListaBloques titulo="Cuadro de operaciones" agrupada>
                                    {dias.map((dia) => (
                                        <Fragment key={dia.clave}>
                                            <h2 className="bg-muted/50 border-b px-4 py-2.5 text-sm font-semibold sm:px-5">
                                                {tituloDia(dia.filas[0])}
                                            </h2>
                                            <ul role="list" className="divide-y border-b">
                                                {dia.filas.map((t) => (
                                                    <FilaBloque key={t.id}>
                                                        {personaDe(t)}
                                                        <DatosBloque
                                                            datos={[
                                                                ['Servicio', lugarDe(t)],
                                                                ['Horas', horasDe(t)],
                                                                ...(t.extraDiurna
                                                                    ? [['Extra diurna', tiempo(t.extraDiurna)] as [string, ReactNode]]
                                                                    : []),
                                                                ...(t.extraNocturna
                                                                    ? [['Extra nocturna', tiempo(t.extraNocturna)] as [string, ReactNode]]
                                                                    : []),
                                                                ...(t.recargoNocturno
                                                                    ? [['Recargo noct.', tiempo(t.recargoNocturno)] as [string, ReactNode]]
                                                                    : []),
                                                                ...(conValores ? [['Valor', totalDe(t)] as [string, ReactNode]] : []),
                                                            ]}
                                                        />
                                                        {accionesDe(t, 'pie')}
                                                    </FilaBloque>
                                                ))}
                                            </ul>
                                        </Fragment>
                                    ))}
                                </ListaBloques>
                            </>
                        )}

                        <Paginacion pagina={turnos} nombre="turnos" />
                    </>
                )}
            </div>

            {formulario && (
                <FormularioTurno
                    key={formulario.turno?.id ?? 'nuevo'}
                    turno={formulario.turno}
                    origen={formulario.origen}
                    onCerrar={() => setFormulario(null)}
                    {...datos}
                />
            )}
        </AppLayout>
    );
}

/** Los totales de lo que se está viendo y, si los hay, los turnos que no se pueden calcular. */
function Resumen({ resumen }: { resumen: Props['resumen'] }) {
    const puede = usePuede();
    const datos: [string, string][] = [
        ['Turnos', fmt.numero(resumen.turnos)],
        ['Personas', fmt.numero(resumen.personas)],
        ['Horas extra', duracion(resumen.extras)],
        ['Recargo nocturno', duracion(resumen.recargo)],
        ...(resumen.total !== null ? [['Total de servicios', pesos(resumen.total)] as [string, string]] : []),
    ];

    return (
        <div className="grid gap-3">
            <dl className="bg-card flex flex-wrap gap-x-10 gap-y-4 rounded-2xl border px-5 py-4">
                {datos.map(([rotulo, valor]) => (
                    <div key={rotulo} className="last:sm:ml-auto last:sm:text-right">
                        <dt className="text-muted-foreground text-xs font-semibold">{rotulo}</dt>
                        <dd className="mt-0.5 text-lg font-extrabold tracking-tight tabular-nums">{valor}</dd>
                    </div>
                ))}
            </dl>
            {resumen.sinTarifa > 0 && (
                <p className="bg-warning-soft flex items-start gap-2.5 rounded-xl px-4 py-3 text-sm">
                    <AlertTriangle className="text-warning mt-0.5 size-4" aria-hidden="true" />
                    <span>
                        {resumen.sinTarifa === 1 ? 'Un turno no tiene' : `${fmt.numero(resumen.sinTarifa)} turnos no tienen`} tarifa de cobro para su
                        lugar y su fecha: {resumen.sinTarifa === 1 ? 'no está sumado' : 'no están sumados'}.{' '}
                        {puede('tarifas.ver') ? (
                            <Link href={route('tarifas.index')} className="text-primary font-semibold underline-offset-4 hover:underline">
                                Ver las tarifas
                            </Link>
                        ) : (
                            'Pídele a quien administra las tarifas que la agregue.'
                        )}
                    </span>
                </p>
            )}
        </div>
    );
}
