import {
    datosOperacion,
    ElegirOperacion,
    operacionLista,
    primerCampoSinElegir,
    useOperacion,
    type OpcionesOperacion,
    type Operacion,
} from '@/components/cargas/elegir-operacion';
import { EstadoCargaBadge, type EstadoCarga } from '@/components/cargas/piezas';
import { Panel } from '@/components/dashboard/piezas';
import { ChevronLeft, ChevronRight, FileSpreadsheet, LoaderCircle, UploadCloud, XCircle } from '@/components/iconos';
import { LINEA_LOGISTICA, MarcoLinea } from '@/components/linea/marco-linea';
import { SegunPuntero } from '@/components/segun-puntero';
import { usePuede } from '@/hooks/use-puede';
import { fmt } from '@/lib/formato';
import { cn } from '@/lib/utils';
import { Link, router, usePage } from '@inertiajs/react';
import { useRef, useState, type DragEvent } from 'react';

interface FilaCarga {
    id: number;
    archivo: string;
    /** "Ditransa · TuGo" o "Todas las operaciones": la elegida al subirla. */
    operacion: string;
    fechaOperacion: string | null;
    estado: EstadoCarga;
    estadoLabel: string;
    filas: number;
    ordenes: number;
    filasError: number;
    advertencias: number;
    usuario: string | null;
    creada: string;
    duracionMs: number | null;
}

interface Paginado<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    to: number | null;
    prev_page_url: string | null;
    next_page_url: string | null;
}

const EXTENSIONES = '.xlsx,.xls,.csv';
const formatoFechaHora = new Intl.DateTimeFormat('es-CO', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });

export default function Cargas({
    cargas,
    jornadaPendiente,
    operaciones,
}: {
    cargas: Paginado<FilaCarga>;
    jornadaPendiente: string | null;
    /** Las operaciones a las que puede subir un archivo (sin permiso de subir, ninguna). */
    operaciones: OpcionesOperacion | null;
}) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const puede = usePuede();
    const [operacion, setOperacion] = useOperacion(operaciones);
    // Sin la operación no se puede subir: de ella depende qué filas entran y qué personal se muestra
    const lista = operacionLista(operacion);
    const [processing, setProcessing] = useState(false);
    const [progreso, setProgreso] = useState(0);
    const [arrastrando, setArrastrando] = useState(false);
    const [nombre, setNombre] = useState<string | null>(null);
    // Las veces que se intentó subir sin la operación: cada intento vuelve a anunciar el aviso, que se va al elegirla
    const [sinOperacion, setSinOperacion] = useState(0);
    const mensaje = sinOperacion > 0 && !lista ? 'Elige primero la operación del archivo.' : errors.archivo;
    const input = useRef<HTMLInputElement>(null);

    // Cambiar la operación no es otro intento de subir: el aviso vuelve solo si se intenta de nuevo sin completarla
    const cambiarOperacion = (o: Operacion) => {
        setSinOperacion(0);
        setOperacion(o);
    };

    // Se avisa por qué no se sube y el foco va a lo que falta elegir (después del clic, que lo deja en el archivo)
    const pedirOperacion = () => {
        setSinOperacion((n) => n + 1);
        requestAnimationFrame(() => document.getElementById(primerCampoSinElegir(operacion))?.focus());
    };

    // Elegir el archivo ya es la intención de subirlo: se envía de inmediato y se pasa a la revisión
    const subir = (archivo: File | undefined) => {
        if (!archivo) return;
        if (!lista) {
            pedirOperacion();
            return;
        }
        setSinOperacion(0);
        setNombre(archivo.name);
        // Se envía el archivo directamente: el estado de un formulario se actualiza tarde y saldría vacío
        router.post(
            '/cargas',
            { archivo, ...datosOperacion(operacion) },
            {
                forceFormData: true,
                preserveScroll: true,
                onStart: () => {
                    setProcessing(true);
                    setProgreso(0);
                },
                onProgress: (p) => setProgreso(p?.percentage ?? 0),
                onFinish: () => {
                    setProcessing(false);
                    if (input.current) input.current.value = '';
                },
            },
        );
    };

    const soltar = (e: DragEvent<HTMLLabelElement>) => {
        e.preventDefault();
        setArrastrando(false);
        subir(e.dataTransfer.files?.[0]);
    };

    return (
        <MarcoLinea slug={LINEA_LOGISTICA} titulo="Cargas Drivin" seccion="cargas" pestanas>
            {/* Zona de carga (solo con permiso de subir): el input es accesible por teclado; la etiqueta es la zona visible */}
            {puede('cargas.subir') && operaciones && (
                <div className="grid gap-4">
                    <ElegirOperacion opciones={operaciones} valor={operacion} onCambio={cambiarOperacion} errores={errors} disabled={processing} />
                    <div>
                        <input
                            ref={input}
                            id="archivo"
                            type="file"
                            accept={EXTENSIONES}
                            className="peer sr-only"
                            disabled={processing}
                            aria-describedby="archivo-ayuda archivo-error"
                            onClick={(e) => {
                                // Sin la operación no se abre el explorador de archivos
                                if (!lista) {
                                    e.preventDefault();
                                    pedirOperacion();
                                }
                            }}
                            onChange={(e) => subir(e.target.files?.[0])}
                        />
                        <label
                            htmlFor="archivo"
                            onDragOver={(e) => {
                                e.preventDefault();
                                setArrastrando(lista);
                            }}
                            onDragLeave={() => setArrastrando(false)}
                            onDrop={soltar}
                            className={cn(
                                'bg-card flex cursor-pointer flex-col items-center gap-x-5 gap-y-3 rounded-2xl border-2 border-dashed px-6 py-8 text-center transition-colors sm:flex-row sm:text-left',
                                'peer-focus-visible:border-ring peer-focus-visible:ring-ring/25 peer-focus-visible:border-solid peer-focus-visible:ring-[3px]',
                                lista ? 'hover:border-primary/50 hover:bg-secondary/40' : 'cursor-not-allowed',
                                arrastrando && 'border-brand-coral bg-brand-coral-soft/40',
                                processing && 'pointer-events-none',
                                mensaje && 'border-critical/60',
                            )}
                        >
                            {processing ? (
                                <>
                                    <LoaderCircle className="text-primary size-9 shrink-0 motion-safe:animate-spin" aria-hidden="true" />
                                    <span className="flex w-full min-w-0 flex-col items-center gap-2 sm:items-start">
                                        <span className="text-base font-bold break-all">Leyendo {nombre}…</span>
                                        <span
                                            className="bg-muted h-1.5 w-full max-w-xs overflow-hidden rounded-full"
                                            role="progressbar"
                                            aria-label="Progreso de la subida"
                                            aria-valuenow={progreso}
                                            aria-valuemin={0}
                                            aria-valuemax={100}
                                        >
                                            <span
                                                className="bg-primary block h-full rounded-full transition-[width]"
                                                style={{ width: `${Math.max(progreso, 5)}%` }}
                                            />
                                        </span>
                                    </span>
                                </>
                            ) : (
                                <>
                                    {/* Sin la operación se atenúan solo el ícono y el botón: el texto conserva su contraste */}
                                    <UploadCloud className={cn('text-primary size-9 shrink-0', !lista && 'opacity-60')} aria-hidden="true" />
                                    <span className="flex min-w-0 flex-1 flex-col gap-1">
                                        {/* Lo que falta subir, si se sabe: la jornada pendiente */}
                                        <span className="text-base font-bold text-balance">
                                            {jornadaPendiente ? (
                                                <>
                                                    Sube la preliquidación del{' '}
                                                    <span className="whitespace-nowrap">{fmt.fechaLarga(jornadaPendiente)}</span>
                                                </>
                                            ) : (
                                                'Sube la preliquidación de Drivin'
                                            )}
                                        </span>
                                        <span id="archivo-ayuda" className="text-muted-foreground text-xs text-pretty">
                                            {lista ? (
                                                <SegunPuntero mouse="Arrástrala aquí: " dedo={null} />
                                            ) : (
                                                'Primero elige arriba la operación del archivo. '
                                            )}
                                            Excel (.xlsx, .xls) o CSV exportado de Drivin, máximo 10 MB. Antes de importar la revisas con el sistema;
                                            nada se guarda hasta que la confirmes.
                                        </span>
                                    </span>
                                    <span
                                        className={cn(
                                            'border-input bg-background text-foreground inline-flex h-10 shrink-0 items-center rounded-lg border px-4 text-sm font-semibold',
                                            !lista && 'opacity-60',
                                        )}
                                    >
                                        Elegir el archivo
                                    </span>
                                </>
                            )}
                        </label>
                        <div id="archivo-error" aria-live="polite">
                            {mensaje && (
                                <p key={sinOperacion} className="text-critical mt-3 flex items-center gap-2 text-sm font-medium">
                                    <XCircle className="size-4 shrink-0" aria-hidden="true" />
                                    {mensaje}
                                </p>
                            )}
                        </div>
                    </div>
                </div>
            )}

            <Panel
                titulo="Historial de cargas"
                descripcion={cargas.total ? `${fmt.numero(cargas.total)} ${cargas.total === 1 ? 'carga' : 'cargas'} en total` : undefined}
                cuerpoClassName="px-0 pb-2"
            >
                {cargas.data.length === 0 ? (
                    <p className="text-muted-foreground px-5 pb-4 text-sm">Todavía no se ha subido ninguna preliquidación.</p>
                ) : (
                    <>
                        <div
                            className="focus-visible:ring-ring relative overflow-x-auto focus-visible:ring-2 focus-visible:outline-hidden focus-visible:ring-inset"
                            tabIndex={0}
                            role="region"
                            aria-label="Historial de cargas, desplazable"
                        >
                            <table className="w-full min-w-[920px] text-left text-sm">
                                <caption className="sr-only">Historial de cargas de la preliquidación</caption>
                                <thead className="text-muted-foreground border-y text-[0.72rem] tracking-wide uppercase">
                                    <tr>
                                        <th scope="col" className="py-2.5 pl-5 font-semibold">
                                            Archivo
                                        </th>
                                        <th scope="col" className="px-3 py-2.5 font-semibold">
                                            Operación
                                        </th>
                                        <th scope="col" className="px-3 py-2.5 font-semibold">
                                            Jornada
                                        </th>
                                        <th scope="col" className="px-3 py-2.5 text-right font-semibold">
                                            Órdenes
                                        </th>
                                        <th scope="col" className="px-3 py-2.5 text-right font-semibold">
                                            Filas omitidas
                                        </th>
                                        <th scope="col" className="px-3 py-2.5 font-semibold">
                                            Estado
                                        </th>
                                        <th scope="col" className="py-2.5 pr-5 pl-3 font-semibold">
                                            Subida
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {cargas.data.map((c) => (
                                        <tr key={c.id} className="hover:bg-muted/40 transition-colors">
                                            <td className="py-3 pl-5">
                                                <Link href={`/cargas/${c.id}`} className="flex items-center gap-3 font-semibold hover:underline">
                                                    <FileSpreadsheet className="text-primary size-4 shrink-0" aria-hidden="true" />
                                                    <span className="max-w-72 truncate" title={c.archivo}>
                                                        {c.archivo}
                                                    </span>
                                                </Link>
                                            </td>
                                            <td className="max-w-56 px-3 py-3 text-xs">{c.operacion}</td>
                                            <td className="px-3 py-3 whitespace-nowrap">
                                                {c.fechaOperacion ? fmt.fechaMedia(c.fechaOperacion) : '—'}
                                            </td>
                                            <td className="tabular px-3 py-3 text-right font-semibold">
                                                {c.estado === 'en_revision' ? '—' : fmt.numero(c.ordenes)}
                                            </td>
                                            <td className={cn('tabular px-3 py-3 text-right', c.filasError > 0 && 'text-warning font-semibold')}>
                                                {c.estado === 'en_revision' ? '—' : fmt.numero(c.filasError)}
                                            </td>
                                            <td className="px-3 py-3">
                                                <EstadoCargaBadge estado={c.estado} texto={c.estadoLabel} />
                                            </td>
                                            {/* Cuándo y quién, en dos líneas: con la columna de la operación, en una sola no cabe */}
                                            <td className="text-muted-foreground py-3 pr-5 pl-3 text-xs">
                                                <span className="block whitespace-nowrap">{formatoFechaHora.format(new Date(c.creada))}</span>
                                                {c.usuario && <span className="block">{c.usuario}</span>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {cargas.last_page > 1 && (
                            <nav aria-label="Paginación del historial" className="flex items-center justify-between border-t px-5 pt-3 text-xs">
                                <span className="text-muted-foreground">
                                    {cargas.from}–{cargas.to} de {cargas.total}
                                </span>
                                <div className="flex gap-1">
                                    <PaginaLink href={cargas.prev_page_url} etiqueta="Página anterior">
                                        <ChevronLeft className="size-4" aria-hidden="true" />
                                    </PaginaLink>
                                    <PaginaLink href={cargas.next_page_url} etiqueta="Página siguiente">
                                        <ChevronRight className="size-4" aria-hidden="true" />
                                    </PaginaLink>
                                </div>
                            </nav>
                        )}
                    </>
                )}
            </Panel>
        </MarcoLinea>
    );
}

function PaginaLink({ href, etiqueta, children }: { href: string | null; etiqueta: string; children: React.ReactNode }) {
    const clase = 'flex size-8 items-center justify-center rounded-lg border';
    if (!href) {
        return (
            <span className={cn(clase, 'text-muted-foreground/50')} aria-hidden="true">
                {children}
            </span>
        );
    }
    return (
        <Link href={href} preserveScroll className={cn(clase, 'hover:bg-muted')} aria-label={etiqueta}>
            {children}
        </Link>
    );
}
