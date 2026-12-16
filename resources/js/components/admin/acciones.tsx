import { MoreHorizontal, Pencil, Power, PowerOff, Trash2, type TipoIcono } from '@/components/iconos';
import { Button, type ButtonProps } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { ESPERA_GLOBO, Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { forwardRef, useRef, useState, type AnchorHTMLAttributes, type FocusEvent, type ReactNode, type Ref, type RefObject } from 'react';

/*
 * Acciones de cada registro, a la vista: el cliente pidió que Editar y Eliminar no haya que buscarlos en un menú.
 *
 * El patrón (úsalo igual en filas propias: asignaciones, novedades, programación, seguimiento, informes…):
 * - Orden fijo: [Editar] [Activar/Desactivar] [Eliminar] y, solo si hay algo secundario (enlaces, subir/bajar…), [⋯].
 * - Cada acción es un `BotonFila`: siempre el ícono; la palabra se ve con el dedo (en pantallas táctiles no hay globo
 *   de ayuda) y con mouse queda para lectores de pantalla, con un globo que la muestra al pasar o al enfocar. El nombre
 *   accesible incluye el registro (`de`): "Editar Ditransa", "Eliminar la sede TuGo". `peligro` (rojo) para eliminar,
 *   desactivar o quitar. Se dice "Editar", no "Modificar", igual que los títulos de los formularios. Con `href` es un
 *   enlace con la misma forma (p. ej. Descargar, con `download`).
 * - Lo secundario va en `MasAcciones` (el ⋯, "Más acciones para X"), con `DropdownMenuItem` adentro.
 * - Filas: cada fila lleva `data-fila` (FilaTabla y FilaBloque, en piezas.tsx, ya lo traen) y su lista `data-lista`
 *   (Tabla y ListaBloques ya lo traen; en otra lista, `propsLista`). Si la fila desaparece al eliminarla, el foco pasa
 *   al primer botón de la fila vecina en vez de perderse.
 * - Foco: Editar entrega su botón a `onEditar(boton)` para que el formulario se lo devuelva al cerrar. A
 *   ConfirmarEliminar se le pasa `origen` (la referencia del botón Eliminar): al Cancelar vuelve ahí; si se eliminó,
 *   va a `focoAlCerrar` si se dio, si no a la fila vecina, a la lista y por último a #contenido.
 * - En una tabla, la columna de acciones mide ANCHO_ACCIONES (ANCHO_ACCIONES_CON_MAS si lleva el ⋯) y el `minimo` es
 *   el de siempre (`min-w-[812px]`, el de mouse): la Tabla le suma sola lo que esa columna crece con el dedo. En los
 *   bloques del teléfono, AccionesFila con `lugar="pie"` va al final del bloque, con sus acciones seguidas.
 * - Una acción principal con su palabra siempre a la vista (Ver PDF, Marcar como atendida) es un Button outline con
 *   `clasePrincipalFila`: la misma altura que los BotonFila que la acompañan.
 *
 * Una fila propia, por ejemplo:
 *     const eliminar = useRef<HTMLButtonElement>(null);
 *     <div className="flex items-center gap-1">
 *         <BotonFila texto="Editar" de={`la novedad ${n.tipo}`} icono={Pencil} onClick={(e) => abrir(n, e.currentTarget)} />
 *         <BotonFila ref={eliminar} texto="Eliminar" de={`la novedad ${n.tipo}`} icono={Trash2} peligro onClick={() => setEliminando(true)} />
 *         <MasAcciones de={`la novedad ${n.tipo}`}>
 *             <DropdownMenuItem onSelect={…}>Dar seguimiento</DropdownMenuItem>
 *         </MasAcciones>
 *     </div>
 *     <ConfirmarEliminar abierto={eliminando} origen={eliminar} nombre={…} url={…} onCerrar={() => setEliminando(false)} />
 */

/**
 * Ancho de la columna de acciones de una tabla, según el puntero (los valores están en app.css): con mouse, los íconos;
 * con el dedo, cada acción con su palabra, todas en una fila.
 */
export const ANCHO_ACCIONES = 'var(--ancho-columna-acciones)';
/** Con el ⋯ de "Más acciones" (p. ej. usuarios, por sus enlaces): un botón y una separación más. */
export const ANCHO_ACCIONES_CON_MAS = 'var(--ancho-columna-acciones-mas)';
/**
 * Lo que cada columna de acciones crece con el dedo (con mouse, nada; los valores están en app.css). La Tabla
 * (components/admin/piezas.tsx) lo suma a su mínimo cuando entre sus columnas está una de estas.
 */
export const EXTRA_ACCIONES: ReadonlyMap<string, string> = new Map([
    [ANCHO_ACCIONES, 'var(--extra-columna-acciones)'],
    [ANCHO_ACCIONES_CON_MAS, 'var(--extra-columna-acciones-mas)'],
]);

/** La acción principal de una fila, con su palabra siempre (p. ej. Ver PDF): outline, a la altura de los BotonFila. */
export const clasePrincipalFila = 'h-10 shrink-0 rounded-lg px-3 text-xs font-semibold [@media(pointer:fine)]:h-9';

// 40 px con el dedo y 36 px con mouse (WCAG 2.5.8 pide al menos 24); nunca se encogen. Con el dedo llevan borde: se
// reconocen como botones aunque no haya globo de ayuda; al enfocarlos el borde toma el color del anillo (uno solo, sin
// la línea gris por dentro), como el botón outline. El criterio del puntero es el de segun-puntero.tsx
const claseBase =
    'h-10 shrink-0 rounded-lg border bg-background focus-visible:border-ring [@media(pointer:fine)]:h-9 [@media(pointer:fine)]:border-transparent [@media(pointer:fine)]:bg-transparent';
const claseConPalabra = cn(
    claseBase,
    'min-w-10 gap-1.5 px-3 text-xs font-semibold [@media(pointer:fine)]:w-9 [@media(pointer:fine)]:min-w-0 [@media(pointer:fine)]:px-0',
);
const claseSoloIcono = cn(claseBase, 'w-10 px-0 [@media(pointer:fine)]:w-9');
const claseColor = 'text-muted-foreground hover:text-foreground';
const clasePeligro = 'text-critical hover:bg-critical-soft hover:text-critical';
// El globo repite la palabra: solo con mouse (con el dedo la palabra ya se ve)
const claseGlobo = 'hidden [@media(pointer:fine)]:block';

/**
 * El globo se abre al pasar el mouse o al llegar con el teclado. Cuando el foco vuelve por código después de usar el
 * mouse (al cerrar el formulario de Editar, al eliminar la fila de arriba) no se abre: ahí solo estorbaría. Radix no
 * abre el globo si el evento llega con preventDefault (ver lib/modalidad.ts).
 */
const globoSoloConTeclado = (e: FocusEvent<HTMLElement>) => {
    if (document.documentElement.dataset.modalidad !== 'teclado') e.preventDefault();
};

interface PropsComunesFila {
    /** La acción: "Editar", "Eliminar". Se ve con el dedo y en el globo de ayuda. */
    texto: string;
    /** De qué registro, para lectores de pantalla: "Ditransa", "la sede TuGo". El nombre queda "Editar Ditransa". */
    de: string;
    icono: TipoIcono;
    /** En rojo: eliminar, desactivar, quitar. */
    peligro?: boolean;
}

/** Un botón (lo normal) o, con `href`, un enlace con la misma forma (p. ej. Descargar, con `download`). */
type PropsBotonFila = PropsComunesFila &
    (
        | (Omit<ButtonProps, 'children' | 'variant' | 'size' | 'asChild'> & { href?: undefined })
        | (Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'children'> & { href: string })
    );

/** Una acción de una fila, a la vista (ver el patrón arriba). Acepta `ref` para devolverle el foco. */
export const BotonFila = forwardRef<HTMLButtonElement | HTMLAnchorElement, PropsBotonFila>(
    ({ texto, de, icono: Icono, peligro = false, className, ...props }, ref) => {
        const clase = cn(claseConPalabra, peligro ? clasePeligro : claseColor, 'aria-disabled:opacity-70', className);
        const contenido = (
            <>
                <Icono className="size-4" aria-hidden="true" />
                <span className="[@media(pointer:fine)]:sr-only">{texto}</span>
                <span className="sr-only"> {de}</span>
            </>
        );

        let accion: ReactNode;
        if (props.href !== undefined) {
            const { onFocus, ...enlace } = props;
            accion = (
                <Button asChild variant="ghost" className={clase}>
                    <a
                        ref={ref as Ref<HTMLAnchorElement>}
                        data-boton-fila=""
                        onFocus={(e) => {
                            onFocus?.(e);
                            globoSoloConTeclado(e);
                        }}
                        {...enlace}
                    >
                        {contenido}
                    </a>
                </Button>
            );
        } else {
            const { onFocus, ...boton } = props;
            accion = (
                <Button
                    ref={ref as Ref<HTMLButtonElement>}
                    type="button"
                    variant="ghost"
                    data-boton-fila=""
                    className={clase}
                    onFocus={(e) => {
                        onFocus?.(e);
                        globoSoloConTeclado(e);
                    }}
                    {...boton}
                >
                    {contenido}
                </Button>
            );
        }

        return (
            <Tooltip delayDuration={ESPERA_GLOBO}>
                {/* El nombre ya dice la acción: el globo no se anuncia otra vez como descripción */}
                <TooltipTrigger asChild aria-describedby={undefined}>
                    {accion}
                </TooltipTrigger>
                <TooltipContent className={claseGlobo}>{texto}</TooltipContent>
            </Tooltip>
        );
    },
);
BotonFila.displayName = 'BotonFila';

/**
 * El lugar de una acción que falta en una fila (un rol base, la línea de Drivin, el propio usuario): mantiene a las
 * demás en su columna. Solo con mouse, del tamaño de un BotonFila; con el dedo las acciones llevan su palabra y se
 * acomodan como quepan, así que no ocupa nada.
 */
export function HuecoFila() {
    return <span aria-hidden="true" className="hidden size-9 shrink-0 [@media(pointer:fine)]:block" />;
}

/** El ⋯ con lo secundario de una fila ("Más acciones para X"); adentro van `DropdownMenuItem`. */
export const MasAcciones = forwardRef<HTMLButtonElement, { de: string; children: ReactNode }>(({ de, children }, ref) => (
    <DropdownMenu modal={false}>
        <Tooltip delayDuration={ESPERA_GLOBO}>
            <TooltipTrigger asChild aria-describedby={undefined}>
                <DropdownMenuTrigger asChild>
                    <Button
                        ref={ref}
                        type="button"
                        variant="ghost"
                        data-boton-fila=""
                        className={cn(claseSoloIcono, claseColor)}
                        onFocus={globoSoloConTeclado}
                    >
                        <MoreHorizontal className="size-4" aria-hidden="true" />
                        <span className="sr-only">Más acciones para {de}</span>
                    </Button>
                </DropdownMenuTrigger>
            </TooltipTrigger>
            <TooltipContent className={claseGlobo}>Más acciones</TooltipContent>
        </Tooltip>
        <DropdownMenuContent align="end" className="min-w-44">
            {children}
        </DropdownMenuContent>
    </DropdownMenu>
));
MasAcciones.displayName = 'MasAcciones';

/** A dónde volver con el foco, calculado al empezar una acción, mientras su fila todavía existe. */
export interface RetornoFoco {
    origen: HTMLElement | null;
    /** El primer botón de la fila siguiente (o de la anterior, si era la última). */
    vecina: HTMLElement | null;
    /** La lista (tabla o bloques) que contiene la fila. */
    lista: HTMLElement | null;
}

const SIN_RETORNO: RetornoFoco = { origen: null, vecina: null, lista: null };

/** El elemento con el foco, si no es el body (en Safari un clic no enfoca el botón). */
export const elementoEnfocado = () =>
    document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : null;

/** Recuerda el origen de una acción y, por si su fila desaparece (se eliminó o ya no cumple el filtro), su vecina. */
export function recordarRetorno(origen: HTMLElement | null): RetornoFoco {
    const fila = origen?.closest<HTMLElement>('[data-fila]') ?? null;
    const lista = fila?.closest<HTMLElement>('[data-lista]') ?? null;
    if (!fila || !lista) return { origen, vecina: null, lista };

    const filas = [...lista.querySelectorAll<HTMLElement>('[data-fila]')];
    const i = filas.indexOf(fila);
    const otra = filas[i + 1] ?? filas[i - 1];
    const vecina =
        otra?.querySelector<HTMLElement>('[data-boton-fila]:not([disabled])') ??
        otra?.querySelector<HTMLElement>('a[href], button:not([disabled])') ??
        null;
    return { origen, vecina, lista };
}

/** Enfoca el primero que siga en la página; si ninguno, el contenido principal. */
export function enfocarPrimero(...candidatos: (HTMLElement | null | undefined)[]) {
    [...candidatos, document.getElementById('contenido')].find((el) => el?.isConnected)?.focus();
}

interface Props {
    nombre: string;
    activo: boolean;
    /** URL del PATCH que cambia el estado. Sin URL no se ofrece (p. ej. el propio usuario, o sin permiso). */
    urlEstado?: string;
    /** Recibe el botón Editar para devolverle el foco al cerrar el formulario. Sin él (sin permiso), no se ofrece. */
    onEditar?: (origen: HTMLElement | null) => void;
    /** Qué pasa al desactivar y cómo revertirlo, para la confirmación. */
    consecuencia: string;
    /** URL del DELETE. Sin URL no se ofrece (p. ej. sin permiso, o un registro que no se elimina nunca). */
    urlEliminar?: string;
    /** Páginas propias del registro (p. ej. el carnet de un usuario): van en el ⋯ de "Más acciones". */
    enlaces?: { texto: string; href: string; icono: TipoIcono }[];
    /** Qué pasa al eliminarlo (quién queda sin asignación, qué se conserva). */
    consecuenciaEliminar?: string;
    /** Lo que hay que elegir para eliminarlo (p. ej. a qué rol pasan sus personas), con lo que se envía. */
    camposEliminar?: CamposEliminar;
    /**
     * "columna" (por defecto): en la celda de una tabla o al final de una fila, a la derecha y con un hueco donde falta
     * una acción, para que las columnas de botones queden alineadas. "pie": al final de un bloque del teléfono, seguidas.
     */
    lugar?: 'columna' | 'pie';
    className?: string;
}

/** Campos de la confirmación de eliminar: lo que se elige va con la petición. */
export interface CamposEliminar {
    iniciales: Record<string, string>;
    listo: (datos: Record<string, string>) => boolean;
    render: (datos: Record<string, string>, cambiar: (clave: string, valor: string) => void, error?: string) => ReactNode;
}

/**
 * Acciones de una fila, a la vista: editar, activar/desactivar y eliminar (las que el rol permite), y el ⋯ solo si
 * hay enlaces. Desactivar y eliminar piden confirmación porque cambian el acceso de otras personas o sacan el registro
 * de la lista; activar es inmediato. Sin ninguna acción posible no se muestra nada.
 */
export function AccionesFila({
    nombre,
    activo,
    urlEstado,
    onEditar,
    consecuencia,
    urlEliminar,
    enlaces = [],
    consecuenciaEliminar,
    camposEliminar,
    lugar = 'columna',
    className,
}: Props) {
    const [confirmando, setConfirmando] = useState(false);
    const [eliminando, setEliminando] = useState(false);
    const [procesando, setProcesando] = useState(false);
    const botonEliminar = useRef<HTMLButtonElement>(null);
    const retornoEstado = useRef<RetornoFoco>(SIN_RETORNO);

    const cambiarEstado = (nuevo: boolean) => {
        if (!urlEstado) return;
        const retorno = retornoEstado.current;
        router.patch(
            urlEstado,
            { activo: nuevo },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setProcesando(true),
                // Al activar no hay diálogo que devuelva el foco: si la fila salió de la lista (filtrada por estado), va a la vecina
                onSuccess: () => {
                    if (nuevo) window.setTimeout(() => !retorno.origen?.isConnected && enfocarPrimero(retorno.vecina, retorno.lista), 50);
                },
                onFinish: () => {
                    setProcesando(false);
                    setConfirmando(false);
                },
            },
        );
    };

    if (!onEditar && !urlEstado && !urlEliminar && enlaces.length === 0) return null;

    const enColumna = lugar === 'columna';
    // En una columna, la acción que falta deja su hueco; al pie de un bloque, las demás van seguidas
    const hueco = enColumna ? <HuecoFila /> : null;

    return (
        <div className={cn('flex flex-wrap items-center', enColumna ? 'justify-end gap-1' : 'gap-2 border-t pt-3', className)}>
            {onEditar ? <BotonFila texto="Editar" de={nombre} icono={Pencil} onClick={(e) => onEditar(e.currentTarget)} /> : hueco}
            {urlEstado ? (
                <BotonFila
                    texto={activo ? 'Desactivar' : 'Activar'}
                    de={nombre}
                    icono={activo ? PowerOff : Power}
                    peligro={activo}
                    aria-disabled={procesando || undefined}
                    onClick={(e) => {
                        if (procesando) return;
                        retornoEstado.current = recordarRetorno(e.currentTarget);
                        if (activo) setConfirmando(true);
                        else cambiarEstado(true);
                    }}
                />
            ) : (
                hueco
            )}
            {urlEliminar ? (
                <BotonFila ref={botonEliminar} texto="Eliminar" de={nombre} icono={Trash2} peligro onClick={() => setEliminando(true)} />
            ) : (
                hueco
            )}
            {enlaces.length > 0 && (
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
            )}

            {urlEstado && (
                <Dialog open={confirmando} onOpenChange={(v) => !procesando && setConfirmando(v)}>
                    <DialogContent
                        role="alertdialog"
                        sinBotonCerrar
                        className="max-w-md rounded-2xl"
                        // Vuelve a su botón (ahora "Activar"); si la fila salió de la lista filtrada, a la vecina
                        onCloseAutoFocus={(e) => {
                            e.preventDefault();
                            const r = retornoEstado.current;
                            enfocarPrimero(r.origen, r.vecina, r.lista);
                        }}
                    >
                        <DialogHeader className="text-left">
                            <DialogTitle className="text-lg font-extrabold">¿Desactivar {nombre}?</DialogTitle>
                            <DialogDescription>{consecuencia}</DialogDescription>
                        </DialogHeader>
                        <DialogFooter className="gap-2 sm:gap-0">
                            <Button
                                variant="outline"
                                onClick={() => !procesando && setConfirmando(false)}
                                aria-disabled={procesando || undefined}
                                className="rounded-lg aria-disabled:opacity-70"
                            >
                                Cancelar
                            </Button>
                            <Button
                                onClick={() => !procesando && cambiarEstado(false)}
                                aria-disabled={procesando || undefined}
                                className="rounded-lg bg-[#c2352f] text-white hover:bg-[#a92c27] aria-disabled:opacity-70"
                            >
                                {procesando ? 'Desactivando…' : 'Desactivar'}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            )}

            {urlEliminar && (
                <ConfirmarEliminar
                    abierto={eliminando}
                    nombre={nombre}
                    url={urlEliminar}
                    consecuencia={consecuenciaEliminar}
                    campos={camposEliminar}
                    onCerrar={() => setEliminando(false)}
                    origen={botonEliminar}
                />
            )}
        </div>
    );
}

/**
 * Confirmación antes de eliminar. Nada se borra de la base: lo eliminado deja de verse y queda en el historial (con
 * quién y cuándo). Con `campos`, se elige algo antes (p. ej. a qué rol pasan sus personas) y va con la petición; si el
 * servidor lo rechaza, el mensaje se muestra aquí y la confirmación sigue abierta. `titulo` y `verbo` la adaptan a lo
 * que se quita (p. ej. "¿Quitar a Ana de la programación?" con el botón "Quitar"). Por defecto envía un DELETE; con
 * `metodo="patch"` y `datosEnvio`, un cambio (p. ej. retirar a alguien de tu operación: PATCH del estado con
 * `{ activo: false }`). Cada vez que se abre empieza limpia.
 */
export function ConfirmarEliminar({
    abierto,
    nombre,
    titulo = `¿Eliminar ${nombre}?`,
    verbo = { accion: 'Eliminar', procesando: 'Eliminando…' },
    url,
    metodo = 'delete',
    datosEnvio,
    consecuencia = 'Deja de verse en la plataforma. No se borra: queda en el historial, con quién y cuándo se eliminó.',
    campos,
    onCerrar,
    focoAlCerrar,
    origen,
}: {
    abierto: boolean;
    nombre?: string;
    titulo?: string;
    verbo?: { accion: string; procesando: string };
    url: string;
    /** "delete" (por defecto) o "patch", para lo que se quita con un cambio y no eliminándolo. */
    metodo?: 'delete' | 'patch';
    /** Lo que va siempre en la petición (p. ej. `{ activo: false }` con PATCH), además de lo elegido en `campos`. */
    datosEnvio?: Record<string, string | number | boolean | null>;
    consecuencia?: string;
    campos?: CamposEliminar;
    onCerrar: () => void;
    /** A dónde va el foco después de eliminar (p. ej. el título de la lista). Al cancelar, primero vuelve al origen. */
    focoAlCerrar?: RefObject<HTMLElement | null>;
    /**
     * El botón que la abrió: al cancelar el foco vuelve ahí; si se eliminó, su fila ya no está y el foco pasa a la fila
     * vecina. Sin él, se usa el que tenía el foco al abrir.
     */
    origen?: RefObject<HTMLElement | null>;
}) {
    const [procesando, setProcesando] = useState(false);
    const [datos, setDatos] = useState<Record<string, string>>(campos?.iniciales ?? {});
    const [error, setError] = useState<string | undefined>();
    const eliminado = useRef(false);
    const retorno = useRef<RetornoFoco>(SIN_RETORNO);
    const listo = !campos || campos.listo(datos);

    // Al abrir de nuevo, sin el error ni lo elegido la vez anterior (el componente sigue montado entre aperturas)
    const [abiertaAntes, setAbiertaAntes] = useState(abierto);
    if (abierto !== abiertaAntes) {
        setAbiertaAntes(abierto);
        if (abierto) {
            setDatos(campos?.iniciales ?? {});
            setError(undefined);
        }
    }

    const cerrar = () => !procesando && onCerrar();

    const eliminar = () => {
        if (procesando || !listo) return;
        setError(undefined);
        router.visit(url, {
            method: metodo,
            data: { ...datosEnvio, ...datos },
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcesando(true),
            onSuccess: () => {
                eliminado.current = true;
                onCerrar();
            },
            onError: (errores) => setError(Object.values(errores)[0]),
            onFinish: () => setProcesando(false),
        });
    };

    return (
        <Dialog open={abierto} onOpenChange={(v) => !v && cerrar()}>
            <DialogContent
                role="alertdialog"
                sinBotonCerrar
                className="max-w-md rounded-2xl"
                // Al abrir, la fila todavía existe: se recuerda su vecina por si desaparece al eliminarla
                onOpenAutoFocus={() => {
                    eliminado.current = false;
                    retorno.current = recordarRetorno(origen?.current ?? elementoEnfocado());
                }}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    const r = retorno.current;
                    if (eliminado.current) enfocarPrimero(focoAlCerrar?.current, r.origen, r.vecina, r.lista);
                    else enfocarPrimero(r.origen, focoAlCerrar?.current, r.vecina, r.lista);
                }}
            >
                <DialogHeader className="text-left">
                    <DialogTitle className="text-lg font-extrabold">{titulo}</DialogTitle>
                    <DialogDescription>{consecuencia}</DialogDescription>
                </DialogHeader>
                {campos?.render(datos, (clave, valor) => setDatos((d) => ({ ...d, [clave]: valor })), error)}
                {!campos && error && (
                    <p role="alert" className="text-critical text-sm">
                        {error}
                    </p>
                )}
                <DialogFooter className="gap-2 sm:gap-0">
                    {/* Mientras se elimina no se cancela: la petición ya salió */}
                    <Button
                        variant="outline"
                        onClick={cerrar}
                        aria-disabled={procesando || undefined}
                        className="rounded-lg aria-disabled:opacity-70"
                    >
                        Cancelar
                    </Button>
                    <Button
                        onClick={eliminar}
                        aria-disabled={procesando || !listo || undefined}
                        className="rounded-lg bg-[#c2352f] text-white hover:bg-[#a92c27] aria-disabled:opacity-70"
                    >
                        {procesando ? verbo.procesando : verbo.accion}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
