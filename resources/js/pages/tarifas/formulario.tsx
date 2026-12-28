import { Campo } from '@/components/admin/campo';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import { OpcionesRadio } from '@/components/admin/opciones-radio';
import { AlertTriangle } from '@/components/iconos';
import InputError from '@/components/input-error';
import { Selector } from '@/components/selector';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useBorradorAlAbrir } from '@/hooks/use-borrador';
import { fmt } from '@/lib/formato';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { enReloj, horaCorta, leerHora } from '@/lib/horas';
import { comoNumero, leerPesos, leerPorcentaje } from '@/lib/pesos';
import { useForm } from '@inertiajs/react';

type Valor =
    | 'turno'
    | 'turno_dominical'
    | 'extra_diurna'
    | 'extra_dominical_diurna'
    | 'extra_nocturna'
    | 'extra_dominical_nocturna'
    | 'recargo_nocturno'
    | 'recargo_nocturno_dominical';
type Porcentaje = 'administracion' | 'imprevistos' | 'utilidad' | 'iva_utilidad';

export interface Tarifa extends Record<Valor | Porcentaje, number> {
    id: number;
    tipo: 'cobro' | 'pago';
    nombre: string;
    /** La clave de su lugar ("3-5-0"); vacía, la general. */
    lugar: string;
    lugarNombre: string;
    ciudad: string | null;
    desde: string;
    estado: 'vigente' | 'programada' | 'anterior';
    /** Cuántos turnos se calculan con ella. */
    turnos: number;
    minutos_turno: number;
    noche_desde: string;
    noche_hasta: string;
    recargo_en_extra: boolean;
    recargo_madrugada: boolean;
    /** Solo en el pago: el turno incompleto se paga por horas, el auxilio del mes y el porcentaje que se descuenta. */
    turno_proporcional: boolean;
    auxilio_mes: number;
    salud_pension: number;
}

export interface LugarTarifa {
    clave: string;
    nombre: string;
    detalle: string;
    ciudad: string | null;
}

/** Cada concepto con su valor ordinario y el de domingo o festivo. */
export const VALORES: { texto: string; ordinario: Valor; dominical: Valor }[] = [
    { texto: 'Turno completo', ordinario: 'turno', dominical: 'turno_dominical' },
    { texto: 'Hora extra diurna', ordinario: 'extra_diurna', dominical: 'extra_dominical_diurna' },
    { texto: 'Hora extra nocturna', ordinario: 'extra_nocturna', dominical: 'extra_dominical_nocturna' },
    { texto: 'Recargo nocturno por hora', ordinario: 'recargo_nocturno', dominical: 'recargo_nocturno_dominical' },
];
const PORCENTAJES: { campo: Porcentaje; texto: string }[] = [
    { campo: 'administracion', texto: 'Administración' },
    { campo: 'imprevistos', texto: 'Imprevistos' },
    { campo: 'utilidad', texto: 'Utilidad' },
    { campo: 'iva_utilidad', texto: 'IVA sobre la utilidad' },
];
const CAMPOS_VALOR = VALORES.flatMap((v) => [v.ordinario, v.dominical]);
const ORDEN_CAMPOS = [
    'tipo',
    'nombre',
    'lugar',
    'ciudad',
    'desde',
    ...CAMPOS_VALOR,
    ...PORCENTAJES.map((p) => p.campo),
    'auxilio_mes',
    'salud_pension',
    'minutos_turno',
    'noche_desde',
    'noche_hasta',
];

interface Props {
    /** La que se edita o, al crear, de la que parten los precios nuevos (null: en blanco). */
    tarifa: Tarifa | null;
    modo: 'crear' | 'editar';
    origen: HTMLElement | null;
    lugares: LugarTarifa[];
    ciudades: string[];
    tipos: Tarifa['tipo'][];
    onCerrar: () => void;
}

/** Crear una tarifa, cambiar sus precios desde otra fecha (crea una nueva a partir de ella) o corregirla. */
export function FormularioTarifa({ tarifa: t, modo, origen, lugares, ciudades, tipos, onCerrar }: Props) {
    const editando = modo === 'editar';
    // Los números se escriben como texto ("135.627") y se leen al enviar
    const texto = (n: number | undefined) => (n === undefined ? '' : comoNumero(n));
    const form = useForm({
        tipo: t?.tipo ?? ('cobro' as Tarifa['tipo']),
        nombre: t?.nombre ?? '',
        lugar: t?.lugar ?? '',
        ciudad: t?.ciudad ?? '',
        desde: editando ? (t?.desde ?? '') : '',
        turno: texto(t?.turno),
        turno_dominical: texto(t?.turno_dominical),
        extra_diurna: texto(t?.extra_diurna),
        extra_dominical_diurna: texto(t?.extra_dominical_diurna),
        extra_nocturna: texto(t?.extra_nocturna),
        extra_dominical_nocturna: texto(t?.extra_dominical_nocturna),
        recargo_nocturno: texto(t?.recargo_nocturno),
        recargo_nocturno_dominical: texto(t?.recargo_nocturno_dominical),
        administracion: texto(t?.administracion ?? 0),
        imprevistos: texto(t?.imprevistos ?? 0),
        utilidad: texto(t?.utilidad ?? 0),
        iva_utilidad: texto(t?.iva_utilidad ?? 0),
        minutos_turno: enReloj(t?.minutos_turno ?? 420),
        noche_desde: horaCorta(t?.noche_desde ?? '19:00'),
        noche_hasta: horaCorta(t?.noche_hasta ?? '06:00'),
        recargo_en_extra: t?.recargo_en_extra ?? true,
        recargo_madrugada: t?.recargo_madrugada ?? false,
        turno_proporcional: t?.tipo === 'pago' ? t.turno_proporcional : true,
        auxilio_mes: texto(t?.auxilio_mes ?? 0),
        salud_pension: texto(t?.tipo === 'pago' ? t.salud_pension : 8),
    });
    const borrador = useBorradorAlAbrir('tarifas', `${modo}-${t?.id ?? 'nueva'}`, form);
    const { data, setData, errors } = form;

    useFocoPrimerError(errors, ORDEN_CAMPOS);

    form.transform((d) => {
        const duracion = leerHora(d.minutos_turno);
        return {
            ...d,
            ...Object.fromEntries(CAMPOS_VALOR.map((c) => [c, leerPesos(d[c]) ?? d[c]])),
            ...Object.fromEntries(PORCENTAJES.map(({ campo }) => [campo, leerPorcentaje(d[campo]) ?? d[campo]])),
            auxilio_mes: leerPesos(d.auxilio_mes) ?? d.auxilio_mes,
            salud_pension: leerPorcentaje(d.salud_pension) ?? d.salud_pension,
            minutos_turno: duracion ? Number(duracion.slice(0, 2)) * 60 + Number(duracion.slice(3)) : d.minutos_turno,
            noche_desde: leerHora(d.noche_desde) ?? d.noche_desde,
            noche_hasta: leerHora(d.noche_hasta) ?? d.noche_hasta,
        } as unknown as typeof d;
    });

    const guardar = () => {
        const opciones = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                borrador.limpiar();
                onCerrar();
            },
        };
        if (editando && t) form.put(route('tarifas.update', t.id), opciones);
        else form.post(route('tarifas.store'), opciones);
    };

    const lugar = lugares.find((l) => l.clave === data.lugar);
    const opcionesLugar = [
        { valor: '', texto: 'General: todas las empresas' },
        ...lugares.map((l) => ({ valor: l.clave, texto: l.nombre, detalle: l.detalle })),
        ...(t?.lugar && !lugares.some((l) => l.clave === t.lugar) ? [{ valor: t.lugar, texto: t.lugarNombre, detalle: 'Ya no está activo' }] : []),
    ];
    const deSucursal = data.lugar !== '' && !data.lugar.endsWith('-0');

    const campoPesos = (campo: Valor | 'auxilio_mes', etiqueta: string) => (
        <div>
            <label htmlFor={campo} className="sr-only">
                {etiqueta}
            </label>
            <div className="relative">
                <span className="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm" aria-hidden="true">
                    $
                </span>
                <Input
                    {...propsCampo(campo, errors[campo])}
                    required
                    inputMode="decimal"
                    autoComplete="off"
                    value={data[campo]}
                    onChange={(e) => setData(campo, e.target.value)}
                    // Al salir se ve como quedó leído: "135627" → "135.627"
                    onBlur={() => {
                        const n = leerPesos(data[campo]);
                        if (n !== null) setData(campo, comoNumero(n));
                    }}
                    className="h-10 rounded-lg pl-7 text-right tabular-nums"
                />
            </div>
            <InputError id={`${campo}-error`} message={errors[campo]} className="mt-1" />
        </div>
    );
    const campoCorto = (campo: 'minutos_turno' | 'noche_desde' | 'noche_hasta', etiqueta: string) => (
        <Campo id={campo} etiqueta={etiqueta} requerido error={errors[campo]}>
            <Input
                {...propsCampo(campo, errors[campo])}
                required
                autoComplete="off"
                maxLength={10}
                value={data[campo]}
                onChange={(e) => setData(campo, e.target.value)}
                onBlur={() => {
                    const hora = leerHora(data[campo]);
                    if (hora) setData(campo, horaCorta(hora));
                }}
                className="h-10 rounded-lg tabular-nums"
            />
        </Campo>
    );
    const casilla = (campo: 'recargo_en_extra' | 'recargo_madrugada' | 'turno_proporcional', etiqueta: string, ayuda: string) => (
        <div className="flex items-start gap-3">
            <Checkbox
                id={campo}
                checked={data[campo]}
                onCheckedChange={(v) => setData(campo, v === true)}
                aria-describedby={`${campo}-ayuda`}
                className="mt-0.5"
            />
            <div className="grid gap-0.5">
                <label htmlFor={campo} className="text-sm font-medium">
                    {etiqueta}
                </label>
                <p id={`${campo}-ayuda`} className="text-muted-foreground text-xs">
                    {ayuda}
                </p>
            </div>
        </div>
    );

    return (
        <FormularioLateral
            abierto
            ancho="amplio"
            onCambio={(abierto) => !abierto && onCerrar()}
            titulo={editando ? 'Editar tarifa' : t ? 'Cambiar precios' : 'Nueva tarifa'}
            descripcion={
                editando
                    ? 'Para corregirla. Si el precio cambia desde un día, vuelve y usa «Cambiar precios».'
                    : t
                      ? `Crea una tarifa a partir de «${t.nombre}». Lo trabajado antes de la fecha que elijas conserva la suya.`
                      : 'Se aplica a los turnos de su lugar desde la fecha que elijas.'
            }
            onEnviar={guardar}
            procesando={form.processing}
            textoEnviar={editando ? 'Guardar cambios' : 'Crear tarifa'}
            recuperado={borrador.recuperado}
            onDescartar={borrador.descartar}
            focoAlCerrar={origen}
        >
            {editando && t && t.turnos > 0 && (
                <p className="bg-warning-soft flex items-start gap-2.5 rounded-xl px-4 py-3 text-sm">
                    <AlertTriangle className="text-warning mt-0.5 size-4" aria-hidden="true" />
                    <span>
                        {t.turnos === 1 ? 'Un turno ya registrado se calcula' : `${fmt.numero(t.turnos)} turnos ya registrados se calculan`} con esta
                        tarifa: al guardar cambia su valor.
                    </span>
                </p>
            )}

            {tipos.length > 1 && (
                <OpcionesRadio
                    id="tipo"
                    etiqueta="Para qué es"
                    requerido
                    valor={data.tipo}
                    onCambio={(v) => setData('tipo', v)}
                    error={errors.tipo}
                    opciones={[
                        { valor: 'cobro', texto: 'Cobrar al cliente' },
                        { valor: 'pago', texto: 'Pagar a la persona' },
                    ]}
                />
            )}

            <Campo id="nombre" etiqueta="Nombre" requerido error={errors.nombre}>
                <Input
                    {...propsCampo('nombre', errors.nombre)}
                    required
                    maxLength={120}
                    autoComplete="off"
                    placeholder="Ditransa 2027"
                    value={data.nombre}
                    onChange={(e) => setData('nombre', e.target.value)}
                    className="h-10 rounded-lg"
                />
            </Campo>

            <div className="grid gap-5 sm:grid-cols-2">
                <Campo id="lugar" etiqueta="Dónde se aplica" requerido error={errors.lugar}>
                    <Selector
                        {...propsCampo('lugar', errors.lugar)}
                        valor={data.lugar}
                        onCambio={(v) => setData('lugar', v)}
                        opciones={opcionesLugar}
                    />
                </Campo>
                <Campo
                    id="desde"
                    etiqueta="Rige desde"
                    requerido
                    ayuda="También cuenta para los turnos ya registrados desde ese día."
                    error={errors.desde}
                >
                    <Input
                        {...propsCampo('desde', errors.desde, 'desde-ayuda')}
                        type="date"
                        required
                        value={data.desde}
                        onChange={(e) => setData('desde', e.target.value)}
                        className="h-10 rounded-lg"
                    />
                </Campo>
                {!deSucursal && ciudades.length > 0 && (
                    <Campo id="ciudad" etiqueta="Ciudad" error={errors.ciudad}>
                        <Selector
                            {...propsCampo('ciudad', errors.ciudad)}
                            valor={data.ciudad}
                            onCambio={(v) => setData('ciudad', v)}
                            opciones={[
                                { valor: '', texto: 'Todas' },
                                ...[...new Set([...ciudades, ...(t?.ciudad ? [t.ciudad] : [])])].map((c) => ({ valor: c, texto: `Solo ${c}` })),
                            ]}
                        />
                    </Campo>
                )}
                {deSucursal && lugar?.ciudad && <p className="text-muted-foreground self-center text-sm">Es de {lugar.ciudad}.</p>}
            </div>

            <fieldset className="grid gap-3">
                <legend className="mb-3 font-bold">Valores en pesos</legend>
                <div className="grid grid-cols-2 gap-x-3 gap-y-3 sm:grid-cols-[minmax(0,1.1fr)_1fr_1fr] sm:items-start">
                    <span className="hidden sm:block" />
                    <span className="text-muted-foreground text-right text-xs font-semibold" aria-hidden="true">
                        Ordinario
                    </span>
                    <span className="text-muted-foreground text-right text-xs font-semibold" aria-hidden="true">
                        Domingo o festivo
                    </span>
                    {VALORES.map((v) => (
                        <div key={v.ordinario} className="contents">
                            <span className="col-span-2 -mb-1.5 text-sm sm:col-span-1 sm:mb-0 sm:flex sm:h-10 sm:items-center" aria-hidden="true">
                                {v.texto} *
                            </span>
                            {campoPesos(v.ordinario, `${v.texto}, ordinario`)}
                            {campoPesos(v.dominical, `${v.texto}, domingo o festivo`)}
                        </div>
                    ))}
                </div>
            </fieldset>

            {data.tipo === 'cobro' && (
                <fieldset className="grid gap-3">
                    <legend className="mb-3 font-bold">Lo que se suma en la prefactura (%)</legend>
                    <div className="grid grid-cols-2 items-end gap-3 sm:grid-cols-4">
                        {PORCENTAJES.map(({ campo, texto }) => (
                            <Campo key={campo} id={campo} etiqueta={texto} requerido error={errors[campo]}>
                                <Input
                                    {...propsCampo(campo, errors[campo])}
                                    required
                                    inputMode="decimal"
                                    autoComplete="off"
                                    value={data[campo]}
                                    onChange={(e) => setData(campo, e.target.value)}
                                    className="h-10 rounded-lg text-right tabular-nums"
                                />
                            </Campo>
                        ))}
                    </div>
                </fieldset>
            )}

            {data.tipo === 'pago' && (
                <fieldset className="grid gap-3">
                    <legend className="mb-3 font-bold">Con prestaciones</legend>
                    <div className="grid items-end gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <span className="text-sm leading-none font-medium" aria-hidden="true">
                                Auxilio de transporte del mes *
                            </span>
                            {campoPesos('auxilio_mes', 'Auxilio de transporte del mes')}
                        </div>
                        <Campo id="salud_pension" etiqueta="Descuento de salud y pensión (%)" requerido error={errors.salud_pension}>
                            <Input
                                {...propsCampo('salud_pension', errors.salud_pension)}
                                required
                                inputMode="decimal"
                                autoComplete="off"
                                value={data.salud_pension}
                                onChange={(e) => setData('salud_pension', e.target.value)}
                                className="h-10 rounded-lg text-right tabular-nums"
                            />
                        </Campo>
                    </div>
                    <p className="text-muted-foreground text-xs">
                        El auxilio se paga por día trabajado (el del mes entre 30). A quien no los lleva se le quitan en su desprendible.
                    </p>
                </fieldset>
            )}

            <fieldset className="grid gap-4">
                <legend className="mb-3 font-bold">Cómo se calcula</legend>
                <div className="grid grid-cols-2 items-end gap-3 sm:grid-cols-3">
                    {campoCorto('minutos_turno', 'Duración del turno')}
                    {campoCorto('noche_desde', 'La noche empieza')}
                    {campoCorto('noche_hasta', 'La noche termina')}
                </div>
                {casilla('recargo_en_extra', 'La hora extra nocturna también lleva recargo', 'Se suman los dos valores, como en el Excel actual.')}
                {casilla(
                    'recargo_madrugada',
                    'Dar recargo a quien empieza de madrugada',
                    'Por las horas antes de que termine la noche. El Excel actual no las cuenta.',
                )}
                {data.tipo === 'pago' &&
                    casilla(
                        'turno_proporcional',
                        'Pagar por horas el turno incompleto',
                        'Quien trabaja menos de la duración del turno recibe la parte que le toca.',
                    )}
            </fieldset>
        </FormularioLateral>
    );
}
