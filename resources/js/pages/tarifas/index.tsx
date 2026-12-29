import { AccionesFila, clasePrincipalFila } from '@/components/admin/acciones';
import { contenedorModulo, EncabezadoModulo, EstadoVacio, propsLista } from '@/components/admin/piezas';
import { ChevronDown, Dinero, Plus } from '@/components/iconos';
import { Button } from '@/components/ui/button';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { fmt } from '@/lib/formato';
import { enReloj, horaCorta } from '@/lib/horas';
import { pesosExactos } from '@/lib/pesos';
import { cn } from '@/lib/utils';
import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { FormularioTarifa, type LugarTarifa, type Tarifa, VALORES } from './formulario';

interface Props {
    tarifas: Tarifa[];
    lugares: LugarTarifa[];
    ciudades: string[];
    /** Las de pago solo llegan a quien ve los desprendibles. */
    tipos: Tarifa['tipo'][];
}

const TIPOS: { tipo: Tarifa['tipo']; titulo: string; texto: string }[] = [
    { tipo: 'cobro', titulo: 'Lo que se cobra al cliente', texto: 'Con estas se calcula el cuadro de operaciones.' },
    { tipo: 'pago', titulo: 'Lo que se paga a la persona', texto: 'Con estas se calculan los desprendibles.' },
];

const porcentaje = (n: number) => `${n.toLocaleString('es-CO')} %`;

/**
 * Las tarifas de cobro y de pago por lugar. Cuando un precio cambia se crea otra con su fecha («Cambiar precios»): lo
 * trabajado antes conserva la suya, y la anterior queda a la mano.
 */
export default function Tarifas({ tarifas, lugares, ciudades, tipos }: Props) {
    const puede = usePuede();
    const [formulario, setFormulario] = useState<{ tarifa: Tarifa | null; modo: 'crear' | 'editar'; origen: HTMLElement | null } | null>(null);

    const botonNueva = (texto: string) => (
        <Button onClick={() => setFormulario({ tarifa: null, modo: 'crear', origen: null })} className="h-10 rounded-lg px-4 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            {texto}
        </Button>
    );
    const tarjeta = (t: Tarifa) => (
        <Tarjeta
            key={t.id}
            tarifa={t}
            onCambiarPrecios={puede('tarifas.crear') ? (origen) => setFormulario({ tarifa: t, modo: 'crear', origen }) : undefined}
            onEditar={puede('tarifas.editar') ? (origen) => setFormulario({ tarifa: t, modo: 'editar', origen }) : undefined}
        />
    );

    return (
        <AppLayout>
            <Head title="Tarifas" />

            <div className={contenedorModulo}>
                <EncabezadoModulo
                    titulo="Tarifas"
                    descripcion="El valor del turno, de cada hora extra y de cada recargo por lugar. A cada turno se le aplica la del lugar más específico que ya haya empezado."
                    accion={tarifas.length > 0 && puede('tarifas.crear') && botonNueva('Nueva tarifa')}
                />

                {tarifas.length === 0 ? (
                    <EstadoVacio
                        icono={Dinero}
                        titulo="Aún no hay tarifas"
                        texto="Escribe cuánto se cobra por turno, hora extra y recargo. Con eso el cuadro calcula el valor de cada turno."
                        accion={puede('tarifas.crear') && botonNueva('Crear la primera tarifa')}
                    />
                ) : (
                    TIPOS.map(({ tipo, titulo, texto }) => {
                        const suyas = tarifas.filter((t) => t.tipo === tipo);
                        if (suyas.length === 0) return null;
                        const actuales = suyas.filter((t) => t.estado !== 'anterior');
                        const anteriores = suyas.filter((t) => t.estado === 'anterior');
                        return (
                            <section key={tipo} aria-labelledby={`titulo-${tipo}`} className="grid gap-4">
                                <div>
                                    <h2 id={`titulo-${tipo}`} className="text-lg font-extrabold tracking-tight">
                                        {titulo}
                                    </h2>
                                    <p className="text-muted-foreground text-sm">{texto}</p>
                                </div>
                                <ul role="list" {...propsLista} className="grid gap-4 outline-hidden xl:grid-cols-2">
                                    {actuales.map(tarjeta)}
                                </ul>
                                {anteriores.length > 0 && (
                                    <details className="group">
                                        <summary className="text-primary focus-visible:ring-ring inline-flex cursor-pointer list-none items-center gap-1.5 rounded-md text-sm font-semibold underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:outline-hidden">
                                            <ChevronDown className="size-4 transition-transform group-open:rotate-180" aria-hidden="true" />
                                            {anteriores.length === 1 ? 'Ver la tarifa anterior' : `Ver las ${anteriores.length} tarifas anteriores`}
                                        </summary>
                                        <ul role="list" {...propsLista} className="mt-4 grid gap-4 outline-hidden xl:grid-cols-2">
                                            {anteriores.map(tarjeta)}
                                        </ul>
                                    </details>
                                )}
                            </section>
                        );
                    })
                )}
            </div>

            {formulario && (
                <FormularioTarifa
                    key={`${formulario.modo}-${formulario.tarifa?.id ?? 'nueva'}`}
                    {...formulario}
                    lugares={lugares}
                    ciudades={ciudades}
                    tipos={tipos}
                    onCerrar={() => setFormulario(null)}
                />
            )}
        </AppLayout>
    );
}

const ESTADOS: Record<Tarifa['estado'], { texto: string; clase: string }> = {
    vigente: { texto: 'Vigente', clase: 'bg-good-soft text-good' },
    programada: { texto: 'Aún no empieza', clase: 'bg-secondary text-secondary-foreground' },
    anterior: { texto: 'Anterior', clase: 'bg-muted text-muted-foreground' },
};

function Tarjeta({
    tarifa: t,
    onCambiarPrecios,
    onEditar,
}: {
    tarifa: Tarifa;
    onCambiarPrecios?: (origen: HTMLElement | null) => void;
    onEditar?: (origen: HTMLElement | null) => void;
}) {
    const puede = usePuede();
    const estado = ESTADOS[t.estado];
    const reglas = [
        `Turno completo de ${enReloj(t.minutos_turno)} h`,
        `noche de ${horaCorta(t.noche_desde)} a ${horaCorta(t.noche_hasta)}`,
        t.recargo_en_extra ? 'la extra nocturna también lleva recargo' : 'la extra nocturna no lleva recargo',
        t.recargo_madrugada && 'el recargo cuenta la madrugada antes de amanecer',
        t.turno_proporcional && 'el turno incompleto se paga por horas',
    ].filter(Boolean);

    return (
        <li data-fila="" className="bg-card flex flex-col gap-4 rounded-2xl border p-5 shadow-[0_1px_2px_rgba(16,24,40,0.04)]">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div className="min-w-0">
                    <h3 className="font-bold break-words">{t.nombre}</h3>
                    <p className="text-muted-foreground text-sm break-words">{t.lugarNombre}</p>
                </div>
                <span className={cn('rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap', estado.clase)}>{estado.texto}</span>
            </div>

            <table className="w-full text-sm">
                <caption className="sr-only">Valores de {t.nombre}</caption>
                <thead className="text-muted-foreground text-xs">
                    <tr>
                        <th scope="col" className="pb-1.5 text-left font-semibold">
                            <span className="sr-only">Concepto</span>
                        </th>
                        <th scope="col" className="pb-1.5 text-right font-semibold">
                            Ordinario
                        </th>
                        <th scope="col" className="pb-1.5 pl-3 text-right font-semibold">
                            Domingo o festivo
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y border-t">
                    {VALORES.map(({ texto, ordinario, dominical }) => (
                        <tr key={ordinario}>
                            <th scope="row" className="py-1.5 text-left font-normal">
                                {texto}
                            </th>
                            <td className="py-1.5 text-right font-semibold tabular-nums">{pesosExactos(t[ordinario])}</td>
                            <td className="py-1.5 pl-3 text-right font-semibold tabular-nums">{pesosExactos(t[dominical])}</td>
                        </tr>
                    ))}
                </tbody>
            </table>

            <div className="text-muted-foreground grid gap-1 text-xs text-pretty">
                <p>{reglas.join(', ')}.</p>
                {t.tipo === 'pago' && (
                    <p>
                        Auxilio de transporte de {pesosExactos(t.auxilio_mes)} al mes, salud y pensión {porcentaje(t.salud_pension)}.
                    </p>
                )}
                {t.tipo === 'cobro' && (
                    <p>
                        Administración {porcentaje(t.administracion)}, imprevistos {porcentaje(t.imprevistos)}, utilidad {porcentaje(t.utilidad)}, IVA
                        sobre la utilidad {porcentaje(t.iva_utilidad)}.
                    </p>
                )}
            </div>

            <div className="mt-auto flex flex-wrap items-center justify-between gap-x-4 gap-y-3 border-t pt-3">
                <p className="text-sm">
                    Desde el {fmt.fechaMedia(t.desde)}
                    <span className="text-muted-foreground">
                        {' '}
                        · {t.turnos === 0 ? 'sin turnos' : `${fmt.numero(t.turnos)} ${t.turnos === 1 ? 'turno' : 'turnos'}`}
                    </span>
                </p>
                <div className="flex flex-wrap items-center gap-1">
                    {onCambiarPrecios && t.estado !== 'anterior' && (
                        <Button variant="outline" className={clasePrincipalFila} onClick={(e) => onCambiarPrecios(e.currentTarget)}>
                            Cambiar precios
                            <span className="sr-only"> de {t.nombre} desde otra fecha</span>
                        </Button>
                    )}
                    {(onEditar || (puede('tarifas.eliminar') && t.turnos === 0)) && (
                        <AccionesFila
                            className="mt-0 border-0 pt-0 [@media(pointer:fine)]:gap-1"
                            lugar="pie"
                            nombre={`la tarifa ${t.nombre}`}
                            activo
                            consecuencia=""
                            onEditar={onEditar}
                            // Con turnos no se elimina: cambiarían de precio o quedarían sin él
                            urlEliminar={puede('tarifas.eliminar') && t.turnos === 0 ? route('tarifas.destroy', t.id) : undefined}
                            consecuenciaEliminar="Ningún turno se calcula con ella. No se borra: queda en el historial."
                        />
                    )}
                </div>
            </div>
        </li>
    );
}
