import { EXTRA_ACCIONES } from '@/components/admin/acciones';
import { ChevronLeft, ChevronRight, type TipoIcono } from '@/components/iconos';
import { ANCHO_PLATAFORMA, cn } from '@/lib/utils';
import { type Paginado } from '@/types';
import { Link } from '@inertiajs/react';
import { type ReactNode } from 'react';

/** Contenedor común de las páginas de administración. */
export const contenedorModulo = cn('mx-auto flex w-full flex-1 flex-col gap-6 p-4 pt-3 md:p-6 md:pt-3 lg:p-8 lg:pt-4', ANCHO_PLATAFORMA);

export function EncabezadoModulo({ titulo, descripcion, accion }: { titulo: string; descripcion: string; accion?: ReactNode }) {
    return (
        <div className="flex flex-wrap items-end justify-between gap-4">
            <div className="min-w-0">
                <h1 className="text-2xl font-extrabold tracking-tight md:text-[1.75rem]">{titulo}</h1>
                <p className="text-muted-foreground mt-1 max-w-prose text-sm text-pretty">{descripcion}</p>
            </div>
            {accion}
        </div>
    );
}

/** Estado con texto, no solo color. */
export function EstadoBadge({ activo, femenino = false }: { activo: boolean; femenino?: boolean }) {
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap',
                activo ? 'bg-good-soft text-good' : 'bg-muted text-muted-foreground',
            )}
        >
            <span className={cn('size-1.5 rounded-full', activo ? 'bg-good' : 'bg-muted-foreground/60')} aria-hidden="true" />
            {activo ? (femenino ? 'Activa' : 'Activo') : femenino ? 'Inactiva' : 'Inactivo'}
        </span>
    );
}

/**
 * Tabla con desplazamiento horizontal accesible por teclado en pantallas angostas. Con `columnas`, cada columna
 * tiene su ancho fijo: un texto largo (un nombre de muchas palabras) se recorta con "…" en su columna en vez
 * de ensanchar la tabla y apretar a las demás. El texto completo queda en `title` y para los lectores de pantalla.
 * Con una columna fija (p. ej. ANCHO_ACCIONES), los porcentajes de las demás deben dejarle lugar en el `minimo`, que
 * se calcula con mouse: suma de porcentajes ≤ 1 − ancho fijo ÷ mínimo; si no, el navegador encoge las de porcentaje
 * para que quepa la fija (no se ve desbordada: se ven apretadas). Con el dedo la
 * columna de acciones crece (EXTRA_ACCIONES, en acciones.tsx) y la Tabla le suma eso al mínimo sola: las demás columnas
 * conservan su espacio y la tabla se desplaza de lado. La página da solo el mínimo de mouse (`min-w-[812px]`).
 * Es la lista de sus filas (`data-lista`): si la fila con el foco desaparece y no queda otra, el foco viene aquí.
 */
export function Tabla({
    titulo,
    children,
    minimo = 'min-w-[720px]',
    columnas,
}: {
    titulo: string;
    children: ReactNode;
    minimo?: string;
    columnas?: string[];
}) {
    // Lo que crece su columna de acciones con el dedo (nada con mouse, ni sin esa columna)
    const extra = columnas?.map((ancho) => EXTRA_ACCIONES.get(ancho)).find(Boolean) ?? '0px';

    return (
        <div className="bg-card overflow-hidden rounded-2xl border shadow-[0_1px_2px_rgba(16,24,40,0.04)]">
            <div
                className="focus-visible:ring-ring relative overflow-x-auto focus-visible:ring-2 focus-visible:outline-hidden focus-visible:ring-inset"
                tabIndex={0}
                role="region"
                aria-label={`${titulo}, desplazable`}
                data-lista=""
            >
                {/* El mínimo va en el contenido de esta envoltura y el extra en su relleno derecho; la tabla ocupa los dos.
                    Mide así lo que haya de ancho, pero nunca menos que mínimo + extra */}
                <div className={cn('box-content', minimo)} style={{ paddingRight: extra }}>
                    <table className={cn('text-left text-sm', columnas && 'table-fixed')} style={{ width: `calc(100% + ${extra})` }}>
                        <caption className="sr-only">{titulo}</caption>
                        {columnas && (
                            <colgroup>
                                {columnas.map((ancho, i) => (
                                    <col key={i} style={{ width: ancho }} />
                                ))}
                            </colgroup>
                        )}
                        {children}
                    </table>
                </div>
            </div>
        </div>
    );
}

export const claseTh = 'px-3 py-3 text-[0.72rem] font-semibold tracking-wide uppercase first:pl-5 last:pr-5';
export const claseTd = 'px-3 py-3.5 align-middle first:pl-5 last:pr-5';

/** Un registro de una tabla; el inactivo, atenuado. Lleva `data-fila` (ver components/admin/acciones.tsx). */
export function FilaTabla({ activo = true, children }: { activo?: boolean; children: ReactNode }) {
    return (
        <tr data-fila="" className={cn('hover:bg-muted/40 transition-colors', !activo && 'text-muted-foreground')}>
            {children}
        </tr>
    );
}

/**
 * Marca una lista de registros como respaldo del foco (`data-lista`, que se puede enfocar por código): si la fila
 * que lo tenía desaparece y no queda otra, el foco viene aquí en vez de perderse. La Tabla y ListaBloques ya lo traen.
 */
export const propsLista = { 'data-lista': '', tabIndex: -1 } as const;
/** El borde de foco de una lista que recibe el foco por código (el mismo anillo de los botones). */
export const claseFocoLista = 'focus-visible:ring-ring outline-hidden focus-visible:ring-2';

/**
 * Los bloques del teléfono (debajo de 1024 px), uno por registro (FilaBloque). `agrupada`: un contenedor de grupos
 * (cada uno con su título y su lista), en vez de una sola lista.
 */
export function ListaBloques({ titulo, agrupada = false, children }: { titulo: string; agrupada?: boolean; children: ReactNode }) {
    const clase = cn('bg-card overflow-hidden rounded-2xl border shadow-[0_1px_2px_rgba(16,24,40,0.04)] lg:hidden', claseFocoLista);
    return agrupada ? (
        <div role="group" aria-label={titulo} {...propsLista} className={clase}>
            {children}
        </div>
    ) : (
        <ul role="list" aria-label={titulo} {...propsLista} className={cn(clase, 'divide-y')}>
            {children}
        </ul>
    );
}

/** Un registro en los bloques del teléfono; el inactivo, atenuado. Lleva `data-fila` (ver components/admin/acciones.tsx). */
export function FilaBloque({ activo = true, children }: { activo?: boolean; children: ReactNode }) {
    return (
        <li data-fila="" className={cn('grid gap-3 px-4 py-4 sm:px-5', !activo && 'text-muted-foreground')}>
            {children}
        </li>
    );
}

export function Paginacion<T>({ pagina, nombre }: { pagina: Paginado<T>; nombre: string }) {
    if (pagina.last_page <= 1) return null;

    return (
        <nav aria-label={`Paginación de ${nombre}`} className="flex items-center justify-between gap-3 text-sm">
            <span className="text-muted-foreground">
                Página {pagina.current_page} de {pagina.last_page}
            </span>
            <div className="flex gap-1.5">
                <PaginaLink href={pagina.prev_page_url} etiqueta="Página anterior">
                    <ChevronLeft className="size-4" aria-hidden="true" />
                </PaginaLink>
                <PaginaLink href={pagina.next_page_url} etiqueta="Página siguiente">
                    <ChevronRight className="size-4" aria-hidden="true" />
                </PaginaLink>
            </div>
        </nav>
    );
}

function PaginaLink({ href, etiqueta, children }: { href: string | null; etiqueta: string; children: ReactNode }) {
    const clase = 'flex size-9 items-center justify-center rounded-lg border';
    if (!href) {
        return (
            <span className={cn(clase, 'text-muted-foreground/40')} aria-hidden="true">
                {children}
            </span>
        );
    }
    return (
        <Link
            href={href}
            preserveScroll
            preserveState
            className={cn(clase, 'bg-card hover:bg-muted focus-visible:ring-ring focus-visible:ring-2 focus-visible:outline-hidden')}
            aria-label={etiqueta}
        >
            {children}
        </Link>
    );
}

/** Filas seguidas con la misma clave, en el orden en que llegan (el servidor ya las ordena por grupo). */
export function agrupar<T>(filas: T[], clave: (fila: T) => string): { clave: string; filas: T[] }[] {
    const grupos: { clave: string; filas: T[] }[] = [];
    for (const fila of filas) {
        const k = clave(fila);
        const ultimo = grupos[grupos.length - 1];
        if (ultimo?.clave === k) ultimo.filas.push(fila);
        else grupos.push({ clave: k, filas: [fila] });
    }
    return grupos;
}

/** Fila que encabeza un grupo dentro de la tabla (la sede de unas sucursales, la empresa de unas sedes). */
export function EncabezadoGrupo({ columnas, children }: { columnas: number; children: ReactNode }) {
    return (
        <tr className="bg-muted/50">
            <th scope="rowgroup" colSpan={columnas} className="px-5 py-2.5 text-left text-sm font-semibold">
                {children}
            </th>
        </tr>
    );
}

/** Los datos de cada fila en los bloques del teléfono: el rótulo a la izquierda y su valor al lado. */
export function DatosBloque({ datos }: { datos: [string, ReactNode][] }) {
    return (
        <dl className="grid grid-cols-[6.5rem_minmax(0,1fr)] items-baseline gap-x-3 gap-y-2 text-sm">
            {datos.map(([rotulo, valor]) => (
                <div key={rotulo} className="contents">
                    <dt className="text-muted-foreground text-xs font-semibold">{rotulo}</dt>
                    <dd className="min-w-0">{valor}</dd>
                </div>
            ))}
        </dl>
    );
}

/** Primera vez, sin registros: explica para qué sirve el módulo y ofrece la única acción posible. */
export function EstadoVacio({ icono: Icono, titulo, texto, accion }: { icono: TipoIcono; titulo: string; texto: string; accion: ReactNode }) {
    return (
        <div className="bg-card flex flex-col items-center rounded-2xl border border-dashed px-6 py-14 text-center">
            <span className="bg-secondary text-primary flex size-16 items-center justify-center rounded-2xl">
                <Icono className="size-8" aria-hidden="true" />
            </span>
            <h2 className="mt-5 text-lg font-extrabold tracking-tight">{titulo}</h2>
            <p className="text-muted-foreground mt-1.5 max-w-md text-sm">{texto}</p>
            <div className="mt-6">{accion}</div>
        </div>
    );
}

export function SinResultados({ texto }: { texto: string }) {
    return <p className="bg-card text-muted-foreground rounded-2xl border px-6 py-10 text-center text-sm">{texto}</p>;
}

/**
 * Conteo que lleva a la lista filtrada: un destino más específico que el del panel, no lo repite. Sin `href`
 * (el rol no abre esa lista) es solo el número.
 */
export function ConteoEnlace({
    n,
    uno,
    varios,
    ninguno,
    de,
    href,
}: {
    n: number;
    uno: string;
    varios: string;
    ninguno: string;
    de: string;
    href?: string;
}) {
    if (n === 0) return <span className="text-muted-foreground text-xs">{ninguno}</span>;
    if (!href) {
        return (
            <span className="font-semibold whitespace-nowrap">
                {n} {n === 1 ? uno : varios}
            </span>
        );
    }
    return (
        <Link
            href={href}
            className="text-primary focus-visible:ring-ring rounded-sm font-semibold whitespace-nowrap underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden"
        >
            {n} {n === 1 ? uno : varios}
            <span className="sr-only"> de {de}</span>
        </Link>
    );
}

const CONECTORES = new Set(['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'o', 'u', 'a']);

/** Ícono con iniciales para identificar filas de un vistazo (decorativo: el nombre va al lado). */
export function Iniciales({ texto, className }: { texto: string; className?: string }) {
    const iniciales = texto
        .split(/\s+/)
        // Solo palabras con contenido: "Coordinador / Supervisor" → CS (no "C/"), "Conductor de ruta" → CR
        .filter((p) => /^[\p{L}\p{N}]/u.test(p) && !CONECTORES.has(p.toLowerCase()))
        .slice(0, 2)
        .map((p) => p[0])
        .join('')
        .toUpperCase();

    return (
        <span
            className={cn('bg-secondary text-primary flex size-9 shrink-0 items-center justify-center rounded-xl text-xs font-bold', className)}
            aria-hidden="true"
        >
            {iniciales}
        </span>
    );
}
