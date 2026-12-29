import { Campo } from '@/components/admin/campo';
import { FiltroLista, useFiltros } from '@/components/admin/filtros';
import {
    claseTd,
    claseTh,
    contenedorModulo,
    DatosBloque,
    EncabezadoModulo,
    EstadoVacio,
    FilaBloque,
    FilaTabla,
    ListaBloques,
    SinResultados,
    Tabla,
} from '@/components/admin/piezas';
import { AlertTriangle, Download, FileSpreadsheet } from '@/components/iconos';
import { Semanas, type SemanasVecinas } from '@/components/semanas';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fmt } from '@/lib/formato';
import { duracion, enReloj, horaCorta } from '@/lib/horas';
import { pesos } from '@/lib/pesos';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';

type Concepto = 'administracion' | 'imprevistos' | 'utilidad' | 'ivaUtilidad';
type Totales = Record<Concepto | 'servicios' | 'total', number>;

interface Hoja extends Totales {
    tarifa: string;
    tarifaDesde: string;
    turnos: number;
    porcentajes: Record<Concepto, number>;
}

interface FilaDesglose {
    id: string;
    nombre: string;
    turnos: number;
    dominicales: number;
    extras: number;
    recargo: number;
    total: number;
}

interface Corte {
    clientes: { id: number; nombre: string }[];
    filtros: { empresa: string; desde: string; hasta: string };
    primera: string | null;
    semanas: SemanasVecinas;
    turnos: number;
    personas: number;
    totales: Totales;
    /** Una por tarifa: así sale el archivo. */
    hojas: Hoja[];
    porServicio: FilaDesglose[];
    porPersona: FilaDesglose[];
    sinTarifa: { turnos: number; servicios: string[] };
    raros: { id: number; persona: string | null; fecha: string; minutos: number; inicio: string; fin: string }[];
    sinCedula: (string | null)[];
    /** Por qué no se puede descargar todavía. */
    bloqueo: string | null;
    elaboro: string;
}

const CONCEPTOS: [Concepto, string][] = [
    ['administracion', 'Administración'],
    ['imprevistos', 'Imprevistos'],
    ['utilidad', 'Utilidad'],
    ['ivaUtilidad', 'IVA sobre la utilidad'],
];

const cuantos = (n: number) => `${fmt.numero(n)} ${n === 1 ? 'turno' : 'turnos'}`;

/** La prefactura de un cliente: se eligen las fechas, se revisa lo que se va a cobrar y se descarga en Excel. */
export default function Prefacturas({ corte }: { corte: Corte | null }) {
    const puede = usePuede();

    return (
        <AppLayout>
            <Head title="Prefactura" />
            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Prefactura"
                    descripcion="Lo que se le cobra a un cliente en unas fechas. Revísalo aquí y descárgalo en Excel."
                />
                {corte ? (
                    <Revision corte={corte} />
                ) : (
                    <EstadoVacio
                        icono={FileSpreadsheet}
                        titulo="Aún no hay qué cobrar"
                        texto="La prefactura sale de los turnos del cuadro de operaciones, para los clientes que ves completos."
                        accion={
                            puede('turnos.ver') && (
                                <Button asChild className="h-10 rounded-lg px-4 font-semibold">
                                    <Link href={route('turnos.index')}>Ir al cuadro de operaciones</Link>
                                </Button>
                            )
                        }
                    />
                )}
            </div>
        </AppLayout>
    );
}

function Revision({ corte }: { corte: Corte }) {
    const puede = usePuede();
    const { valores, cambiar } = useFiltros(route('prefacturas.index'), corte.filtros);
    const { empresa, desde, hasta } = corte.filtros;

    return (
        <>
            <div className="flex flex-wrap items-center gap-3">
                <FiltroLista
                    id="cliente"
                    etiqueta="Cliente"
                    className="w-full sm:w-64"
                    valor={valores.empresa}
                    onCambio={(v) => cambiar('empresa', v)}
                    opciones={corte.clientes.map((c) => ({ valor: String(c.id), texto: c.nombre }))}
                />
                <Semanas
                    semanas={corte.semanas}
                    desde={desde}
                    hasta={hasta}
                    primera={corte.primera}
                    url={([d, h]) => route('prefacturas.index', { empresa, desde: d, hasta: h })}
                    onAplicar={(d, h) => {
                        cambiar('desde', d, { inmediato: false });
                        cambiar('hasta', h);
                    }}
                />
            </div>

            {corte.turnos === 0 ? (
                <SinResultados texto="Este cliente no tiene turnos registrados en estas fechas." />
            ) : (
                <>
                    <Avisos corte={corte} />
                    <div className={cn('grid items-start gap-4', puede('prefacturas.descargar') && 'lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]')}>
                        <Cobro corte={corte} />
                        {puede('prefacturas.descargar') && <Descarga corte={corte} />}
                    </div>
                    <Desglose titulo="Por servicio" columna="Servicio" filas={corte.porServicio} />
                    <Desglose titulo="Por persona" columna="Persona" filas={corte.porPersona} />
                    {puede('turnos.ver') && (
                        <p className="text-muted-foreground text-sm">
                            ¿Algo no cuadra?{' '}
                            <Link
                                href={route('turnos.index', { lugar: `${empresa}-0-0`, desde, hasta })}
                                className="text-primary font-semibold underline-offset-4 hover:underline"
                            >
                                Ver y corregir estos turnos en el cuadro
                            </Link>
                        </p>
                    )}
                </>
            )}
        </>
    );
}

/** Lo que hay que mirar antes de descargar; sin tarifa no se puede, lo demás solo se advierte. */
function Avisos({ corte }: { corte: Corte }) {
    const puede = usePuede();
    const enlace = 'text-primary font-semibold underline-offset-4 hover:underline';
    const { sinTarifa, raros, sinCedula, filtros } = corte;
    const avisos: { clave: string; contenido: ReactNode }[] = [];

    if (sinTarifa.turnos > 0) {
        avisos.push({
            clave: 'tarifa',
            contenido: (
                <>
                    <strong>{cuantos(sinTarifa.turnos)} sin tarifa de cobro</strong> ({sinTarifa.servicios.join(', ')}): no{' '}
                    {sinTarifa.turnos === 1 ? 'está sumado' : 'están sumados'} y por eso aún no se puede descargar.{' '}
                    {puede('tarifas.ver') ? (
                        <Link href={route('tarifas.index')} className={enlace}>
                            Ver las tarifas
                        </Link>
                    ) : (
                        'Pídele a quien administra las tarifas que la agregue.'
                    )}
                </>
            ),
        });
    }
    if (raros.length > 0) {
        avisos.push({
            clave: 'raros',
            contenido: (
                <>
                    <strong>{cuantos(raros.length)} de menos de 1 hora o de más de 16.</strong> Confirma que las horas estén bien escritas:
                    <ul role="list" className="mt-1 grid gap-0.5">
                        {raros.map((t) => {
                            const texto = `${t.persona ?? 'Persona eliminada'}, ${fmt.fechaMedia(t.fecha)}`;
                            return (
                                <li key={t.id}>
                                    {puede('turnos.ver') ? (
                                        <Link
                                            href={route('turnos.index', {
                                                lugar: `${filtros.empresa}-0-0`,
                                                q: t.persona ?? '',
                                                desde: t.fecha,
                                                hasta: t.fecha,
                                            })}
                                            className={enlace}
                                        >
                                            {texto}
                                        </Link>
                                    ) : (
                                        texto
                                    )}
                                    : {horaCorta(t.inicio)} a {horaCorta(t.fin)} ({duracion(t.minutos)})
                                </li>
                            );
                        })}
                    </ul>
                </>
            ),
        });
    }
    if (sinCedula.length > 0) {
        avisos.push({
            clave: 'cedula',
            contenido: (
                <>
                    <strong>Sin número de documento:</strong> {sinCedula.map((n) => n ?? 'Persona eliminada').join(', ')}. En el Excel esa casilla
                    saldrá vacía.
                </>
            ),
        });
    }
    if (avisos.length === 0) return null;

    return (
        <section aria-label="Para revisar antes de descargar" className="grid gap-2">
            {avisos.map((a) => (
                <div key={a.clave} className="bg-warning-soft flex items-start gap-2.5 rounded-xl px-4 py-3 text-sm">
                    <AlertTriangle className="text-warning mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <div className="min-w-0">{a.contenido}</div>
                </div>
            ))}
        </section>
    );
}

/** El total, sumado como en el pie del Excel. */
function Cobro({ corte }: { corte: Corte }) {
    const { hojas, totales } = corte;
    const porcentaje = (c: Concepto) => {
        const distintos = [...new Set(hojas.map((h) => h.porcentajes[c]))];
        return distintos.length === 1 ? ` (${fmt.numero(distintos[0])} %)` : '';
    };

    return (
        <section aria-labelledby="titulo-cobro" className="bg-card rounded-2xl border p-5">
            <h2 id="titulo-cobro" className="text-base font-bold">
                Total a cobrar
            </h2>
            <p className="text-muted-foreground text-sm">
                {cuantos(corte.turnos)} de {fmt.numero(corte.personas)} {corte.personas === 1 ? 'persona' : 'personas'}
            </p>
            <dl className="mt-3 divide-y text-sm">
                <Renglon rotulo="Servicios" valor={totales.servicios} />
                {CONCEPTOS.map(([c, nombre]) => (
                    <Renglon key={c} rotulo={nombre + porcentaje(c)} valor={totales[c]} />
                ))}
                <div className="flex items-baseline justify-between gap-4 pt-3">
                    <dt className="font-bold">Total</dt>
                    <dd className="text-2xl font-extrabold tracking-tight tabular-nums">{pesos(totales.total)}</dd>
                </div>
            </dl>
            {hojas.length > 1 && (
                <div className="bg-muted/50 mt-4 rounded-xl px-4 py-3 text-sm">
                    <p className="font-semibold">El Excel sale en {hojas.length} hojas, una por tarifa</p>
                    <ul role="list" className="mt-1.5 grid gap-1">
                        {hojas.map((h, i) => (
                            <li key={i} className="flex flex-wrap justify-between gap-x-4">
                                <span>
                                    {i + 1}. {h.tarifa}, desde el {fmt.fechaMedia(h.tarifaDesde)} · {cuantos(h.turnos)}
                                </span>
                                <span className="font-semibold tabular-nums">{pesos(h.total)}</span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}

function Renglon({ rotulo, valor }: { rotulo: string; valor: number }) {
    return (
        <div className="flex items-baseline justify-between gap-4 py-2">
            <dt className="text-muted-foreground">{rotulo}</dt>
            <dd className="font-semibold tabular-nums">{pesos(valor)}</dd>
        </div>
    );
}

function Descarga({ corte }: { corte: Corte }) {
    const [reviso, setReviso] = useState('');
    const { empresa, desde, hasta } = corte.filtros;

    return (
        <form
            aria-labelledby="titulo-descarga"
            className="bg-card grid gap-4 rounded-2xl border p-5"
            onSubmit={(e) => {
                e.preventDefault();
                if (corte.bloqueo) return;
                // Descarga directa del archivo (no es una página)
                window.location.href = route('prefacturas.descargar', { empresa, desde, hasta, ...(reviso.trim() && { reviso: reviso.trim() }) });
            }}
        >
            <div>
                <h2 id="titulo-descarga" className="text-base font-bold">
                    Descargar en Excel
                </h2>
                <p className="text-muted-foreground text-sm">En la plantilla aprobada, con un turno por fila y sus fórmulas.</p>
            </div>
            <dl className="text-sm">
                <dt className="font-medium">Elaboró</dt>
                <dd className="text-muted-foreground">{corte.elaboro}</dd>
            </dl>
            <Campo id="reviso" etiqueta="Revisó" ayuda="Opcional: el nombre que va en el encabezado.">
                <Input
                    id="reviso"
                    value={reviso}
                    maxLength={80}
                    autoComplete="off"
                    aria-describedby="reviso-ayuda"
                    onChange={(e) => setReviso(e.target.value)}
                    className="h-10 rounded-lg"
                />
            </Campo>
            <div className="grid gap-2">
                <Button
                    type="submit"
                    disabled={corte.bloqueo !== null}
                    aria-describedby={corte.bloqueo ? 'bloqueo' : undefined}
                    className="h-10 rounded-lg px-4 font-semibold"
                >
                    <Download className="size-4" aria-hidden="true" />
                    Descargar prefactura
                </Button>
                {corte.bloqueo && (
                    <p id="bloqueo" className="text-warning text-sm">
                        {corte.bloqueo}
                    </p>
                )}
            </div>
        </form>
    );
}

/** Los turnos sumados por servicio o por persona, para compararlos con lo que se esperaba. */
function Desglose({ titulo, columna, filas }: { titulo: string; columna: string; filas: FilaDesglose[] }) {
    if (filas.length === 0) return null;
    const nombre = (f: FilaDesglose) => f.nombre || 'Persona eliminada';
    const derecha = cn(claseTd, 'text-right tabular-nums');
    const numero = (n: number, texto: string) => <span className={cn(n === 0 && 'text-muted-foreground')}>{texto}</span>;

    return (
        <section className="grid gap-3">
            <h2 className="text-base font-bold">{titulo}</h2>
            <div className="hidden md:block">
                <Tabla titulo={titulo} minimo="min-w-[640px]" columnas={['32%', '11%', '15%', '13%', '13%', '16%']}>
                    <thead className="text-muted-foreground border-b">
                        <tr>
                            <th scope="col" className={claseTh}>
                                {columna}
                            </th>
                            {['Turnos', 'En domingo o festivo', 'Horas extra', 'Recargo noct.', 'Valor'].map((t) => (
                                <th key={t} scope="col" className={cn(claseTh, 'text-right')}>
                                    {t}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {filas.map((f) => (
                            <FilaTabla key={f.id}>
                                <th scope="row" className={cn(claseTd, 'font-semibold break-words')}>
                                    {nombre(f)}
                                </th>
                                <td className={derecha}>{fmt.numero(f.turnos)}</td>
                                <td className={derecha}>{numero(f.dominicales, fmt.numero(f.dominicales))}</td>
                                <td className={derecha}>{numero(f.extras, enReloj(f.extras))}</td>
                                <td className={derecha}>{numero(f.recargo, enReloj(f.recargo))}</td>
                                <td className={cn(derecha, 'font-semibold')}>{pesos(f.total)}</td>
                            </FilaTabla>
                        ))}
                    </tbody>
                </Tabla>
            </div>
            <div className="md:hidden">
                <ListaBloques titulo={titulo}>
                    {filas.map((f) => (
                        <FilaBloque key={f.id}>
                            <p className="font-semibold break-words">{nombre(f)}</p>
                            <DatosBloque
                                datos={[
                                    ['Turnos', fmt.numero(f.turnos) + (f.dominicales ? ` (${fmt.numero(f.dominicales)} en domingo o festivo)` : '')],
                                    ['Horas extra', duracion(f.extras)],
                                    ['Recargo noct.', duracion(f.recargo)],
                                    ['Valor', <strong key="valor">{pesos(f.total)}</strong>],
                                ]}
                            />
                        </FilaBloque>
                    ))}
                </ListaBloques>
            </div>
        </section>
    );
}
