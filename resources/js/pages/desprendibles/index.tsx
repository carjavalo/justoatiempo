import { BotonFila, clasePrincipalFila } from '@/components/admin/acciones';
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
import { AlertTriangle, ChevronLeft, ChevronRight, Download, FileText } from '@/components/iconos';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fmt } from '@/lib/formato';
import { duracion, horaCorta } from '@/lib/horas';
import { pesos } from '@/lib/pesos';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';
import { FormularioDesprendible, type Persona } from './formulario';

interface Corte {
    quincena: { desde: string; hasta: string; nombre: string; abierta: boolean };
    anterior: string;
    siguiente: string | null;
    personas: Persona[];
    /** Solo de las que ya se pueden pagar. */
    totales: Record<'personas' | 'devengado' | 'auxilio' | 'saludPension' | 'descuentos' | 'pagos' | 'neto', number>;
    /** Personas con turnos en lugares que quien mira no ve. */
    ocultas: number;
    raros: { id: number; persona: string; fecha: string; minutos: number; inicio: string; fin: string; cruza: boolean }[];
    /** Por qué no se pueden descargar todavía. */
    bloqueo: string | null;
}

const enlace = 'text-primary font-semibold underline-offset-4 hover:underline';
const cuantas = (n: number) => `${fmt.numero(n)} ${n === 1 ? 'persona' : 'personas'}`;

/** La forma de pago en una línea: "Con prestaciones", "$65.000 por turno". */
function describirForma({ forma }: Persona): string {
    if (!forma) return 'Sin forma de pago';
    if (forma.turno === null && forma.auxilio && forma.salud_pension) return 'Con prestaciones';
    const lleva = [forma.auxilio && 'auxilio', forma.salud_pension && 'salud y pensión'].filter(Boolean).join(' y ');
    return `${forma.turno === null ? 'Turno de la tarifa' : `${pesos(forma.turno)} por turno`}${lleva ? `, con ${lleva}` : forma.turno === null ? ', sin prestaciones' : ''}`;
}

/** Los desprendibles de una quincena: se revisa lo de cada persona, se ajustan sus abonos y se descargan en Excel. */
export default function Desprendibles({ corte }: { corte: Corte | null }) {
    const puede = usePuede();

    return (
        <AppLayout>
            <Head title="Desprendibles" />
            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Desprendibles"
                    descripcion="Lo que se le paga a cada persona en la quincena. Revísalo aquí y descárgalo en Excel."
                />
                {corte ? (
                    <Revision corte={corte} />
                ) : (
                    <EstadoVacio
                        icono={FileText}
                        titulo="Aún no hay qué pagar"
                        texto="Los desprendibles salen de los turnos del cuadro de operaciones."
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
    const [editando, setEditando] = useState<{ persona: Persona; origen: HTMLElement | null } | null>(null);
    const { quincena, personas } = corte;

    const flecha = (dia: string, nombre: string, Icono: typeof ChevronLeft) => (
        <Button asChild variant="outline" size="icon" className="size-10 shrink-0 rounded-lg">
            <Link href={route('desprendibles.index', { quincena: dia })} aria-label={nombre}>
                <Icono className="size-4" aria-hidden="true" />
            </Link>
        </Button>
    );

    return (
        <>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div className="flex items-center gap-2 sm:gap-3">
                    {flecha(corte.anterior, 'Quincena anterior', ChevronLeft)}
                    <h2 className="text-sm font-bold sm:text-base" aria-live="polite">
                        Del {quincena.nombre}
                    </h2>
                    {corte.siguiente && flecha(corte.siguiente, 'Quincena siguiente', ChevronRight)}
                </div>
                {quincena.abierta && <span className="text-muted-foreground text-sm">Aún no termina</span>}
            </div>

            <Avisos corte={corte} />

            {personas.length === 0 ? (
                <SinResultados texto="No hay turnos registrados en esta quincena." />
            ) : (
                <>
                    <Total corte={corte} />
                    <Lista
                        corte={corte}
                        onEditar={puede('desprendibles.editar') ? (persona, origen) => setEditando({ persona, origen }) : undefined}
                    />
                    {puede('turnos.ver') && (
                        <p className="text-muted-foreground text-sm">
                            ¿Algo no cuadra?{' '}
                            <Link href={route('turnos.index', { desde: quincena.desde, hasta: quincena.hasta })} className={enlace}>
                                Ver y corregir estos turnos en el cuadro
                            </Link>
                        </p>
                    )}
                </>
            )}

            {editando && (
                <FormularioDesprendible
                    key={`${quincena.desde}-${editando.persona.id}`}
                    {...editando}
                    quincena={quincena}
                    onCerrar={() => setEditando(null)}
                />
            )}
        </>
    );
}

/** Lo que falta para poder descargar y lo que conviene mirar antes. */
function Avisos({ corte }: { corte: Corte }) {
    const puede = usePuede();
    const [confirmando, setConfirmando] = useState(false);
    const [enviando, setEnviando] = useState(false);
    const { personas, raros, ocultas, quincena } = corte;
    const sinForma = personas.filter((p) => !p.forma);
    const lugaresSinTarifa = [...new Set(personas.flatMap((p) => p.sinTarifa))].sort();
    const sinCedula = personas.filter((p) => !p.cedula);
    const negativos = personas.filter((p) => !p.falta && p.neto < 0);
    const avisos: { clave: string; contenido: ReactNode }[] = [];

    if (sinForma.length > 0) {
        avisos.push({
            clave: 'forma',
            contenido: (
                <>
                    <strong>{cuantas(sinForma.length)} sin forma de pago:</strong> no {sinForma.length === 1 ? 'está sumada' : 'están sumadas'} en el
                    total. Ponle primero a quien gana un valor fijo por turno; a los demás los puedes dejar con prestaciones de una vez.
                    {puede('desprendibles.editar') && (
                        <div className="mt-2">
                            <Button variant="outline" className="h-9 rounded-lg px-3 text-xs font-semibold" onClick={() => setConfirmando(true)}>
                                {sinForma.length === 1 ? 'Dejarla con prestaciones' : `Dejar a las ${sinForma.length} con prestaciones`}
                            </Button>
                        </div>
                    )}
                </>
            ),
        });
    }
    if (lugaresSinTarifa.length > 0) {
        avisos.push({
            clave: 'tarifa',
            contenido: (
                <>
                    <strong>Hay turnos sin tarifa de pago</strong> ({lugaresSinTarifa.join(', ')}).{' '}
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
                    <strong>Confirma las horas de {raros.length === 1 ? 'este turno' : 'estos turnos'}:</strong>
                    <ul role="list" className="mt-1 grid gap-0.5">
                        {raros.map((t) => {
                            const texto = `${t.persona}, ${fmt.fechaMedia(t.fecha)}`;
                            return (
                                <li key={t.id}>
                                    {puede('turnos.ver') ? (
                                        <Link href={route('turnos.index', { q: t.persona, desde: t.fecha, hasta: t.fecha })} className={enlace}>
                                            {texto}
                                        </Link>
                                    ) : (
                                        texto
                                    )}
                                    : {horaCorta(t.inicio)} a {horaCorta(t.fin)} ({t.cruza ? 'se cruza con otro turno suyo' : duracion(t.minutos)})
                                </li>
                            );
                        })}
                    </ul>
                </>
            ),
        });
    }
    if (negativos.length > 0) {
        avisos.push({
            clave: 'negativos',
            contenido: (
                <>
                    <strong>Se les descuenta más de lo que ganaron:</strong> {negativos.map((p) => p.nombre).join(', ')}.
                </>
            ),
        });
    }
    if (sinCedula.length > 0) {
        avisos.push({
            clave: 'cedula',
            contenido: (
                <>
                    <strong>Sin número de documento:</strong> {sinCedula.map((p) => p.nombre).join(', ')}. En el Excel esa casilla saldrá vacía.
                </>
            ),
        });
    }
    if (ocultas > 0) {
        avisos.push({
            clave: 'ocultas',
            contenido: (
                <>
                    <strong>
                        {cuantas(ocultas)} no {ocultas === 1 ? 'aparece' : 'aparecen'} aquí:
                    </strong>{' '}
                    también {ocultas === 1 ? 'trabajó' : 'trabajaron'} en lugares que no ves, y su desprendible saldría incompleto.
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
            <Dialog open={confirmando} onOpenChange={setConfirmando}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>¿Dejar a {cuantas(sinForma.length)} con prestaciones?</DialogTitle>
                        <DialogDescription>
                            Se les paga el turno de la tarifa, con auxilio de transporte y descuento de salud y pensión, desde esta quincena. Después
                            puedes cambiar a cada una.
                        </DialogDescription>
                    </DialogHeader>
                    <p className="max-h-48 overflow-y-auto text-sm">{sinForma.map((p) => p.nombre).join(', ')}</p>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setConfirmando(false)}>
                            Cancelar
                        </Button>
                        <Button
                            disabled={enviando}
                            onClick={() =>
                                router.post(
                                    route('desprendibles.formas'),
                                    { quincena: quincena.desde },
                                    {
                                        preserveScroll: true,
                                        onStart: () => setEnviando(true),
                                        onFinish: () => {
                                            setEnviando(false);
                                            setConfirmando(false);
                                        },
                                    },
                                )
                            }
                        >
                            Dejar con prestaciones
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>
    );
}

function Total({ corte }: { corte: Corte }) {
    const puede = usePuede();
    const { totales: t, bloqueo, quincena } = corte;
    const renglones: [string, number][] = [
        ['Turnos, extras y recargos', t.devengado],
        ['Auxilio de transporte', t.auxilio],
        ['Salud y pensión', -t.saludPension],
        ['Abonos y descuentos', -t.descuentos],
        ['Otros pagos', t.pagos],
    ];

    return (
        <section aria-labelledby="titulo-total" className="bg-card rounded-2xl border p-5">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 id="titulo-total" className="text-base font-bold">
                        Total a pagar
                    </h2>
                    <p className="text-muted-foreground text-sm">{cuantas(t.personas)}</p>
                    <p className="mt-1 text-2xl font-extrabold tracking-tight tabular-nums">{pesos(t.neto)}</p>
                </div>
                {puede('desprendibles.descargar') && (
                    <div className="grid gap-1.5 sm:justify-items-end">
                        {bloqueo ? (
                            <Button disabled className="h-10 rounded-lg px-4 font-semibold" aria-describedby="bloqueo">
                                <Download className="size-4" aria-hidden="true" />
                                Descargar todos
                            </Button>
                        ) : (
                            <Button asChild className="h-10 rounded-lg px-4 font-semibold">
                                <a href={route('desprendibles.descargar', { quincena: quincena.desde })} download>
                                    <Download className="size-4" aria-hidden="true" />
                                    Descargar todos
                                </a>
                            </Button>
                        )}
                        <p id="bloqueo" className="text-muted-foreground max-w-xs text-xs sm:text-right">
                            {bloqueo ?? 'Un Excel con el resumen y una hoja por persona.'}
                        </p>
                    </div>
                )}
            </div>
            <dl className="mt-4 grid gap-x-6 gap-y-2 border-t pt-4 text-sm sm:grid-cols-3 lg:grid-cols-5">
                {renglones.map(([rotulo, valor]) => (
                    <div key={rotulo} className="flex items-baseline justify-between gap-3 sm:block">
                        <dt className="text-muted-foreground">{rotulo}</dt>
                        <dd className="font-semibold tabular-nums">{conSigno(valor)}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

/** "−$150.000": con el menos antes del signo pesos. */
const conSigno = (n: number) => (Math.round(n) < 0 ? `−${pesos(-n)}` : pesos(Math.abs(n)));

function Lista({ corte, onEditar }: { corte: Corte; onEditar?: (p: Persona, origen: HTMLElement) => void }) {
    const puede = usePuede();
    const { personas, quincena } = corte;
    const acciones = (p: Persona) => (
        <div className="flex items-center justify-end gap-1">
            {onEditar && (
                <Button variant="outline" className={clasePrincipalFila} onClick={(e) => onEditar(p, e.currentTarget)}>
                    {p.forma ? 'Ajustar' : 'Poner forma de pago'}
                    <span className="sr-only"> de {p.nombre}</span>
                </Button>
            )}
            {puede('desprendibles.descargar') && !p.falta && (
                <BotonFila
                    texto="Descargar"
                    de={`el desprendible de ${p.nombre}`}
                    icono={Download}
                    href={route('desprendibles.descargar', { quincena: quincena.desde, persona: p.id })}
                    download
                />
            )}
        </div>
    );
    const valor = (p: Persona, n: number) => (p.falta ? '—' : conSigno(n));
    const otros = (p: Persona) => p.pagos - p.descuentos;

    return (
        <section aria-labelledby="titulo-personas" className="grid grid-cols-1 gap-3">
            <h2 id="titulo-personas" className="text-lg font-extrabold tracking-tight">
                Por persona
            </h2>
            <div className="hidden lg:block">
                <Tabla titulo="Desprendibles por persona" minimo="min-w-[960px]">
                    <thead className="text-muted-foreground border-b text-left">
                        <tr>
                            <th scope="col" className={claseTh}>
                                Persona
                            </th>
                            {['Días', 'Turnos y extras', 'Auxilio', 'Salud y pensión', 'Abonos y otros', 'A pagar'].map((c) => (
                                <th key={c} scope="col" className={cn(claseTh, 'text-right')}>
                                    {c}
                                </th>
                            ))}
                            <th scope="col" className={claseTh}>
                                <span className="sr-only">Acciones</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {personas.map((p) => (
                            <FilaTabla key={p.id}>
                                <th scope="row" className={cn(claseTd, 'text-left font-normal')}>
                                    <span className="block font-semibold">{p.nombre}</span>
                                    <Forma persona={p} />
                                </th>
                                <td className={cn(claseTd, 'text-right tabular-nums')}>{p.falta ? '—' : p.dias}</td>
                                <td className={cn(claseTd, 'text-right tabular-nums')}>{valor(p, p.devengado)}</td>
                                <td className={cn(claseTd, 'text-right tabular-nums')}>{valor(p, p.valorAuxilio)}</td>
                                <td className={cn(claseTd, 'text-right tabular-nums')}>{valor(p, -p.saludPension)}</td>
                                <td className={cn(claseTd, 'text-right tabular-nums')}>{valor(p, otros(p))}</td>
                                <td className={cn(claseTd, 'text-right font-bold tabular-nums')}>{valor(p, p.neto)}</td>
                                <td className={claseTd}>{acciones(p)}</td>
                            </FilaTabla>
                        ))}
                    </tbody>
                </Tabla>
            </div>
            <ListaBloques titulo="Desprendibles por persona">
                {personas.map((p) => (
                    <FilaBloque key={p.id}>
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                                <h3 className="font-semibold break-words">{p.nombre}</h3>
                                <Forma persona={p} />
                            </div>
                            <p className="font-bold tabular-nums">{valor(p, p.neto)}</p>
                        </div>
                        {!p.falta && (
                            <DatosBloque
                                datos={[
                                    ['Días', p.dias],
                                    ['Turnos y extras', conSigno(p.devengado)],
                                    ['Auxilio', conSigno(p.valorAuxilio)],
                                    ['Salud y pensión', conSigno(-p.saludPension)],
                                    ['Abonos y otros', conSigno(otros(p))],
                                ]}
                            />
                        )}
                        <div className="mt-3">{acciones(p)}</div>
                    </FilaBloque>
                ))}
            </ListaBloques>
        </section>
    );
}

function Forma({ persona: p }: { persona: Persona }) {
    return (
        <span className={cn('block text-sm', p.falta ? 'text-warning font-semibold' : 'text-muted-foreground')}>
            {p.falta && p.forma ? p.falta : describirForma(p)}
        </span>
    );
}
