import { Campo } from '@/components/admin/campo';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import { AlertTriangle, CheckCircle2 } from '@/components/iconos';
import { Selector } from '@/components/selector';
import { SelectorBuscable } from '@/components/selector-buscable';
import { Input } from '@/components/ui/input';
import { useBorradorAlAbrir } from '@/hooks/use-borrador';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { duracion, horaCorta, leerHora } from '@/lib/horas';
import { pesos } from '@/lib/pesos';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/** Lo que calcula el servidor de un turno, en minutos y pesos (null: sin tarifa, o sin permiso para ver los valores). */
interface Calculo {
    minutos: number;
    dominical: boolean;
    festivo: boolean;
    otroDia: boolean;
    sinTarifa: boolean;
    extraDiurna: number | null;
    extraNocturna: number | null;
    recargoNocturno: number | null;
    valorTurno: number | null;
    total: number | null;
}

export interface FilaTurno extends Calculo {
    id: number;
    fecha: string;
    userId: number;
    persona: string | null;
    cedula: string | null;
    lugar: string;
    servicio: string;
    ciudad: string | null;
    vehiculoId: number | null;
    placa: string | null;
    analista: string | null;
    inicio: string;
    fin: string;
}

export interface DatosFormulario {
    lugares: { clave: string; nombre: string; detalle: string; hoja: boolean }[];
    personas: { id: number; nombre: string; detalle: string }[];
    vehiculos: { id: number; placa: string; tipo: string | null }[];
    analistas: string[];
}

interface Props extends DatosFormulario {
    /** El turno que se edita; null para registrar nuevos. */
    turno: FilaTurno | null;
    origen: HTMLElement | null;
    onCerrar: () => void;
}

const ORDEN_CAMPOS = ['fecha', 'lugar', 'vehiculo_id', 'analista', 'user_id', 'hora_inicio', 'hora_fin'];
/** Más de esto casi siempre es una hora mal escrita (la mañana por la tarde). */
const MINUTOS_DUDOSOS = 16 * 60;

/**
 * Registrar o editar un turno. Al registrar, el formulario sigue abierto después de guardar con el mismo día, lugar,
 * vehículo y analista, para pasar de una vez todos los de una planilla: solo cambian la persona y las horas.
 */
export function FormularioTurno({ turno, origen, onCerrar, lugares, personas, vehiculos, analistas }: Props) {
    const hojas = lugares.filter((l) => l.hoja);
    const form = useForm({
        fecha: turno?.fecha ?? '',
        lugar: turno?.lugar ?? (hojas.length === 1 ? hojas[0].clave : ''),
        vehiculo_id: turno?.vehiculoId ? String(turno.vehiculoId) : '',
        analista: turno?.analista ?? '',
        user_id: turno ? String(turno.userId) : '',
        hora_inicio: turno?.inicio ?? '',
        hora_fin: turno?.fin ?? '',
    });
    const borrador = useBorradorAlAbrir('turnos', turno?.id ?? null, form);
    const [guardados, setGuardados] = useState<string[]>([]);
    const { data, setData, errors } = form;

    useFocoPrimerError(errors, ORDEN_CAMPOS);

    // Guardado uno, sigue la persona del siguiente (su campo se vuelve a dibujar vacío: ver su `key`)
    useEffect(() => {
        if (guardados.length > 0) document.getElementById('user_id')?.focus();
    }, [guardados.length]);

    form.transform((d) => ({ ...d, hora_inicio: leerHora(d.hora_inicio) ?? d.hora_inicio, hora_fin: leerHora(d.hora_fin) ?? d.hora_fin }));

    const guardar = () => {
        const opciones = { preserveScroll: true, preserveState: true };
        if (turno) {
            form.put(route('turnos.update', turno.id), {
                ...opciones,
                onSuccess: () => {
                    borrador.limpiar();
                    onCerrar();
                },
            });
            return;
        }
        form.post(route('turnos.store'), {
            ...opciones,
            onSuccess: () => {
                const nombre = personas.find((p) => String(p.id) === data.user_id)?.nombre ?? 'Turno';
                setGuardados((g) => [`${nombre}, de ${horaCorta(data.hora_inicio)} a ${horaCorta(data.hora_fin)}`, ...g]);
                const siguiente = { ...data, user_id: '', hora_inicio: '', hora_fin: '' };
                borrador.limpiar(siguiente);
                setData(siguiente);
            },
        });
    };

    // Lo que ya tenía el turno se conserva aunque hoy no se ofrezca (una persona retirada, un vehículo inactivo)
    const conActual = <T extends { valor: string }>(opciones: T[], actual: T | null) =>
        actual && !opciones.some((o) => o.valor === actual.valor) ? [...opciones, actual] : opciones;
    const opcionesLugar = conActual(
        hojas.map((l) => ({ valor: l.clave, texto: l.nombre, detalle: l.detalle })),
        turno && { valor: turno.lugar, texto: turno.servicio, detalle: 'Ya no está activo' },
    );
    const opcionesPersona = conActual(
        personas.map((p) => ({ valor: String(p.id), texto: p.nombre, detalle: p.detalle })),
        turno && { valor: String(turno.userId), texto: turno.persona ?? 'Persona eliminada', detalle: 'Ya no está activa' },
    );
    const opcionesVehiculo = conActual(
        [
            { valor: '', texto: 'Ninguno: trabajó en bodega', detalle: '' },
            ...vehiculos.map((v) => ({ valor: String(v.id), texto: v.placa, detalle: v.tipo ?? '' })),
        ],
        turno?.vehiculoId ? { valor: String(turno.vehiculoId), texto: turno.placa ?? 'Vehículo eliminado', detalle: 'Ya no está activo' } : null,
    );
    const sugeridos = analistas.filter((a) => a.toLowerCase() !== data.analista.trim().toLowerCase());

    const campoHora = (campo: 'hora_inicio' | 'hora_fin', etiqueta: string, ejemplo: string) => (
        <Campo id={campo} etiqueta={etiqueta} requerido error={errors[campo]}>
            <Input
                {...propsCampo(campo, errors[campo], 'horas-ayuda')}
                required
                inputMode="text"
                autoComplete="off"
                maxLength={10}
                placeholder={ejemplo}
                value={data[campo]}
                onChange={(e) => setData(campo, e.target.value)}
                // "1703" queda "17:03" al salir del campo
                onBlur={() => setData(campo, leerHora(data[campo]) ?? data[campo])}
                className="h-10 rounded-lg tabular-nums"
            />
        </Campo>
    );

    return (
        <FormularioLateral
            abierto
            onCambio={(abierto) => !abierto && onCerrar()}
            titulo={turno ? 'Editar turno' : 'Registrar turnos'}
            descripcion={
                turno
                    ? 'Al guardar se vuelven a calcular sus horas extra, sus recargos y su valor.'
                    : 'Al guardar puedes seguir con otra persona del mismo día y lugar.'
            }
            onEnviar={guardar}
            procesando={form.processing}
            textoEnviar={turno ? 'Guardar cambios' : 'Guardar turno'}
            recuperado={borrador.recuperado}
            onDescartar={borrador.descartar}
            focoAlCerrar={origen}
        >
            <div role="status" className={cn(guardados.length === 0 && 'sr-only')}>
                {guardados.length > 0 && (
                    <p className="bg-good-soft flex items-start gap-2.5 rounded-xl px-4 py-3 text-sm">
                        <CheckCircle2 className="text-good mt-0.5 size-4" aria-hidden="true" />
                        <span>
                            <span className="font-semibold">Guardado:</span> {guardados[0]}.
                            {guardados.length > 1 && ` Llevas ${guardados.length} turnos.`}
                        </span>
                    </p>
                )}
            </div>

            <Campo id="fecha" etiqueta="Fecha en que empezó" requerido error={errors.fecha}>
                <Input
                    {...propsCampo('fecha', errors.fecha)}
                    type="date"
                    required
                    value={data.fecha}
                    onChange={(e) => setData('fecha', e.target.value)}
                    className="h-10 w-48 rounded-lg"
                />
            </Campo>

            <Campo id="lugar" etiqueta="Servicio" requerido error={errors.lugar}>
                <Selector
                    {...propsCampo('lugar', errors.lugar)}
                    valor={data.lugar}
                    onCambio={(v) => setData('lugar', v)}
                    opciones={opcionesLugar}
                    placeholder="Elige dónde trabajó"
                />
            </Campo>

            <Campo id="vehiculo_id" etiqueta="Vehículo" error={errors.vehiculo_id}>
                <SelectorBuscable
                    {...propsCampo('vehiculo_id', errors.vehiculo_id)}
                    valor={data.vehiculo_id}
                    onCambio={(v) => setData('vehiculo_id', v)}
                    opciones={opcionesVehiculo}
                />
            </Campo>

            <Campo id="analista" etiqueta="Analista" error={errors.analista}>
                <Input
                    {...propsCampo('analista', errors.analista)}
                    maxLength={120}
                    autoComplete="off"
                    value={data.analista}
                    onChange={(e) => setData('analista', e.target.value)}
                    className="h-10 rounded-lg"
                />
                {sugeridos.length > 0 && (
                    <div className="flex flex-wrap gap-1.5" role="group" aria-label="Analistas recientes">
                        {sugeridos.map((a) => (
                            <button
                                key={a}
                                type="button"
                                onClick={() => setData('analista', a)}
                                className="bg-muted/60 hover:bg-secondary focus-visible:border-ring focus-visible:ring-ring/25 rounded-full border px-2.5 py-1 text-xs font-medium transition-[color,border-color,box-shadow] focus-visible:ring-[3px] focus-visible:outline-hidden"
                            >
                                {a}
                            </button>
                        ))}
                    </div>
                )}
            </Campo>

            <Campo id="user_id" etiqueta="Persona" requerido error={errors.user_id}>
                <SelectorBuscable
                    key={guardados.length}
                    {...propsCampo('user_id', errors.user_id)}
                    valor={data.user_id}
                    onCambio={(v) => setData('user_id', v)}
                    opciones={opcionesPersona}
                    placeholder="Busca por nombre o cédula"
                />
            </Campo>

            <div className="grid gap-1.5">
                <div className="grid grid-cols-2 gap-4">
                    {campoHora('hora_inicio', 'Hora de inicio', '6:30')}
                    {campoHora('hora_fin', 'Hora de fin', '17:03')}
                </div>
                <p id="horas-ayuda" className="text-muted-foreground text-xs">
                    En 24 horas; puedes escribir 1703. Si terminó después de medianoche, escribe la hora del otro día.
                </p>
            </div>

            <VistaPrevia fecha={data.fecha} lugar={data.lugar} inicio={leerHora(data.hora_inicio)} fin={leerHora(data.hora_fin)} />
        </FormularioLateral>
    );
}

/** Cómo queda el turno con lo que se lleva escrito: lo calcula el servidor, con la misma cuenta de la liquidación. */
function VistaPrevia({ fecha, lugar, inicio, fin }: { fecha: string; lugar: string; inicio: string | null; fin: string | null }) {
    const [calculo, setCalculo] = useState<Calculo | null>(null);
    const completo = Boolean(fecha && lugar && inicio && fin && inicio !== fin);

    useEffect(() => {
        setCalculo(null);
        if (!completo) return;
        const pedido = new AbortController();
        const espera = window.setTimeout(async () => {
            try {
                const r = await fetch(route('turnos.calcular', { fecha, lugar, hora_inicio: inicio, hora_fin: fin }), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: pedido.signal,
                });
                if (r.ok) setCalculo(await r.json());
            } catch {
                // Sin conexión o cancelado: es solo una vista previa, al guardar se calcula de todas formas
            }
        }, 250);
        return () => {
            window.clearTimeout(espera);
            pedido.abort();
        };
    }, [completo, fecha, lugar, inicio, fin]);

    if (!calculo) return null;

    const c = calculo;
    const filas: [string, string][] = [
        ['Tiempo trabajado', duracion(c.minutos)],
        ...(c.extraDiurna ? [['Extra diurna', duracion(c.extraDiurna)] as [string, string]] : []),
        ...(c.extraNocturna ? [['Extra nocturna', duracion(c.extraNocturna)] as [string, string]] : []),
        ...(c.recargoNocturno ? [['Recargo nocturno', duracion(c.recargoNocturno)] as [string, string]] : []),
    ];

    return (
        <section aria-label="Cálculo del turno" className="bg-muted/50 grid gap-3 rounded-xl border px-4 py-3.5 text-sm">
            <dl className="grid gap-1.5">
                {filas.map(([rotulo, valor]) => (
                    <div key={rotulo} className="flex justify-between gap-4">
                        <dt className="text-muted-foreground">{rotulo}</dt>
                        <dd className="tabular-nums">{valor}</dd>
                    </div>
                ))}
                {c.total !== null && (
                    <div className="mt-1 flex justify-between gap-4 border-t pt-2.5 font-semibold">
                        <dt>Valor del turno</dt>
                        <dd className="tabular-nums">{pesos(c.total)}</dd>
                    </div>
                )}
            </dl>
            {(c.dominical || c.otroDia) && (
                <p className="text-muted-foreground text-xs">
                    {[c.dominical && `${c.festivo ? 'Es festivo' : 'Es domingo'}: va con tarifa dominical.`, c.otroDia && 'Termina al día siguiente.']
                        .filter(Boolean)
                        .join(' ')}
                </p>
            )}
            {(c.minutos > MINUTOS_DUDOSOS || c.sinTarifa) && (
                <p className="text-warning flex items-start gap-2 text-xs font-semibold">
                    <AlertTriangle className="mt-px size-4" aria-hidden="true" />
                    <span>
                        {[
                            c.minutos > MINUTOS_DUDOSOS && `Son ${duracion(c.minutos)}: revisa las horas.`,
                            c.sinTarifa && 'Este lugar no tiene tarifa para esa fecha: se guarda, pero no se puede calcular hasta que la tenga.',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                    </span>
                </p>
            )}
        </section>
    );
}
