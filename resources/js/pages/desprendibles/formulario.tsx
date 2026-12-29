import { Campo } from '@/components/admin/campo';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import { OpcionesRadio } from '@/components/admin/opciones-radio';
import { Plus, Trash2 } from '@/components/iconos';
import InputError from '@/components/input-error';
import { Selector } from '@/components/selector';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { comoNumero, leerPesos, pesos } from '@/lib/pesos';
import { useForm } from '@inertiajs/react';
import { useRef } from 'react';

export interface FormaPago {
    /** Null: el turno de la tarifa de pago. */
    turno: number | null;
    turno_dominical: number | null;
    auxilio: boolean;
    salud_pension: boolean;
}
export interface Deuda {
    id: number;
    concepto: string;
    valor: number;
    abono: number;
    /** Lo que queda después de esta quincena. */
    saldo: number;
    /** Tiene abonos de otras quincenas: ya no se quita. */
    fija: boolean;
}
export interface Movimiento {
    tipo: 'descuento' | 'pago';
    concepto: string;
    valor: number;
}
export interface Persona {
    id: number;
    nombre: string;
    cedula: string | null;
    falta: string | null;
    forma: FormaPago | null;
    turnos: number;
    dias: number;
    devengado: number;
    valorAuxilio: number;
    saludPension: number;
    descuentos: number;
    pagos: number;
    neto: number;
    deudas: Deuda[];
    movimientos: Movimiento[];
    sinTarifa: string[];
}

// Tipos y no interfaces: useForm solo acepta objetos de forma cerrada
type FilaDeuda = {
    clave: number;
    id: number | null;
    concepto: string;
    valor: string;
    abono: string;
};
type FilaMovimiento = {
    clave: number;
    tipo: Movimiento['tipo'];
    concepto: string;
    valor: string;
};

interface Props {
    persona: Persona;
    quincena: { desde: string; nombre: string };
    origen: HTMLElement | null;
    onCerrar: () => void;
}

const leido = (texto: string) => (texto.trim() === '' ? 0 : (leerPesos(texto) ?? texto));

/** Cómo se le paga a una persona y lo que se le descuenta o se le suma en la quincena. */
export function FormularioDesprendible({ persona: p, quincena, origen, onCerrar }: Props) {
    const siguiente = useRef(1000);
    const texto = (n: number | null | undefined) => (n ? comoNumero(n) : '');
    const form = useForm({
        propio: p.forma ? p.forma.turno !== null : false,
        turno: texto(p.forma?.turno),
        turno_dominical: texto(p.forma?.turno_dominical),
        auxilio: p.forma?.auxilio ?? true,
        salud_pension: p.forma?.salud_pension ?? true,
        deudas: p.deudas.map((d, i): FilaDeuda => ({ clave: i, id: d.id, concepto: d.concepto, valor: comoNumero(d.valor), abono: texto(d.abono) })),
        movimientos: p.movimientos.map((m, i): FilaMovimiento => ({ clave: i, tipo: m.tipo, concepto: m.concepto, valor: comoNumero(m.valor) })),
    });
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;

    useFocoPrimerError(errors, [
        'turno',
        'turno_dominical',
        ...data.deudas.flatMap((_, i) => ['concepto', 'valor', 'abono'].map((c) => `deudas.${i}.${c}`)),
        ...data.movimientos.flatMap((_, i) => ['tipo', 'concepto', 'valor'].map((c) => `movimientos.${i}.${c}`)),
    ]);

    form.transform(
        (d) =>
            ({
                ...d,
                quincena: quincena.desde,
                turno: d.propio ? (leerPesos(d.turno) ?? d.turno) : null,
                turno_dominical: d.propio && d.turno_dominical.trim() ? (leerPesos(d.turno_dominical) ?? d.turno_dominical) : null,
                deudas: d.deudas.map(({ id, concepto, valor, abono }) => ({ id, concepto, valor: leido(valor), abono: leido(abono) })),
                movimientos: d.movimientos.map(({ tipo, concepto, valor }) => ({ tipo, concepto, valor: leido(valor) })),
            }) as unknown as typeof d,
    );

    const cambiarDeuda = (i: number, cambio: Partial<FilaDeuda>) =>
        setData(
            'deudas',
            data.deudas.map((d, n) => (n === i ? { ...d, ...cambio } : d)),
        );
    const cambiarMovimiento = (i: number, cambio: Partial<FilaMovimiento>) =>
        setData(
            'movimientos',
            data.movimientos.map((m, n) => (n === i ? { ...m, ...cambio } : m)),
        );
    const quitar = (lista: 'deudas' | 'movimientos', i: number) => {
        form.clearErrors(); // los errores van por posición
        if (lista === 'deudas')
            setData(
                'deudas',
                data.deudas.filter((_, n) => n !== i),
            );
        else
            setData(
                'movimientos',
                data.movimientos.filter((_, n) => n !== i),
            );
        document.getElementById(lista === 'deudas' ? 'agregar-deuda' : 'agregar-movimiento')?.focus();
    };

    const campoPesos = (id: string, etiqueta: string, valor: string, onCambio: (v: string) => void, requerido: boolean, ayuda?: string) => (
        <Campo id={id} etiqueta={etiqueta} requerido={requerido} ayuda={ayuda} error={errors[id]}>
            <div className="relative">
                <span className="text-muted-foreground pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm" aria-hidden="true">
                    $
                </span>
                <Input
                    {...propsCampo(id, errors[id], ayuda ? `${id}-ayuda` : undefined)}
                    required={requerido}
                    inputMode="decimal"
                    autoComplete="off"
                    value={valor}
                    onChange={(e) => onCambio(e.target.value)}
                    onBlur={() => {
                        const n = leerPesos(valor);
                        if (n !== null) onCambio(comoNumero(n));
                    }}
                    className="h-10 rounded-lg pl-7 text-right tabular-nums"
                />
            </div>
        </Campo>
    );
    const campoConcepto = (id: string, valor: string, ejemplo: string, onCambio: (v: string) => void) => (
        <Campo id={id} etiqueta="De qué es" requerido error={errors[id]}>
            <Input
                {...propsCampo(id, errors[id])}
                required
                maxLength={120}
                autoComplete="off"
                placeholder={ejemplo}
                value={valor}
                onChange={(e) => onCambio(e.target.value)}
                className="h-10 rounded-lg"
            />
        </Campo>
    );
    const botonQuitar = (que: string, onClick: () => void) => (
        <Button
            type="button"
            variant="ghost"
            onClick={onClick}
            className="text-critical hover:text-critical h-9 rounded-lg px-2 text-xs font-semibold"
        >
            <Trash2 className="size-4" aria-hidden="true" />
            Quitar<span className="sr-only"> {que}</span>
        </Button>
    );
    const botonAgregar = (id: string, textoBoton: string, onClick: () => void) => (
        <Button id={id} type="button" variant="outline" onClick={onClick} className="h-10 w-fit rounded-lg px-3 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            {textoBoton}
        </Button>
    );
    const casilla = (campo: 'auxilio' | 'salud_pension', etiqueta: string) => (
        <div className="flex items-center gap-3">
            <Checkbox id={campo} checked={data[campo]} onCheckedChange={(v) => setData(campo, v === true)} />
            <label htmlFor={campo} className="text-sm font-medium">
                {etiqueta}
            </label>
        </div>
    );

    return (
        <FormularioLateral
            abierto
            onCambio={(abierto) => !abierto && onCerrar()}
            titulo={p.nombre}
            descripcion={`Quincena del ${quincena.nombre}.`}
            onEnviar={() => form.put(route('desprendibles.update', p.id), { preserveScroll: true, preserveState: true, onSuccess: onCerrar })}
            procesando={form.processing}
            textoEnviar="Guardar"
            focoAlCerrar={origen}
        >
            <section aria-labelledby="titulo-forma" className="grid gap-4">
                <div>
                    <h3 id="titulo-forma" className="font-bold">
                        Forma de pago
                    </h3>
                    <p className="text-muted-foreground text-sm">Rige desde esta quincena hasta que la cambies. Las anteriores quedan igual.</p>
                </div>
                <OpcionesRadio
                    id="propio"
                    etiqueta="Cuánto vale su turno"
                    requerido
                    valor={data.propio ? 'propio' : 'tarifa'}
                    onCambio={(v) =>
                        // Quien gana un valor fijo por turno casi nunca lleva auxilio ni descuento
                        setData((d) => ({ ...d, propio: v === 'propio', auxilio: v !== 'propio', salud_pension: v !== 'propio' }))
                    }
                    opciones={[
                        { valor: 'tarifa', texto: 'El de la tarifa de pago' },
                        { valor: 'propio', texto: 'Un valor fijo' },
                    ]}
                />
                {data.propio && (
                    <div className="grid items-start gap-3 sm:grid-cols-2">
                        {campoPesos('turno', 'Valor del turno', data.turno, (v) => setData('turno', v), true)}
                        {campoPesos(
                            'turno_dominical',
                            'Domingo o festivo',
                            data.turno_dominical,
                            (v) => setData('turno_dominical', v),
                            false,
                            'Vacío: el mismo valor.',
                        )}
                    </div>
                )}
                <div className="grid gap-3">
                    {casilla('auxilio', 'Lleva auxilio de transporte')}
                    {casilla('salud_pension', 'Se le descuenta salud y pensión')}
                </div>
            </section>

            <section aria-labelledby="titulo-deudas" className="grid gap-3 border-t pt-5">
                <div>
                    <h3 id="titulo-deudas" className="font-bold">
                        Averías y préstamos
                    </h3>
                    <p className="text-muted-foreground text-sm">Lo que debe y cuánto abona en esta quincena. El saldo pasa a la siguiente.</p>
                </div>
                {data.deudas.map((d, i) => {
                    const guardada = p.deudas.find((x) => x.id === d.id);
                    const debe = guardada ? guardada.saldo + guardada.abono : leerPesos(d.valor);
                    const abono = d.abono.trim() === '' ? 0 : leerPesos(d.abono);
                    const saldo = debe !== null && abono !== null ? debe - abono : null;
                    return (
                        <div key={d.clave} className="bg-muted/40 grid gap-3 rounded-xl border p-3">
                            {guardada ? (
                                <p className="text-sm">
                                    <strong>{guardada.concepto}</strong>
                                    <span className="text-muted-foreground"> · debe {pesos(guardada.saldo + guardada.abono)}</span>
                                </p>
                            ) : (
                                campoConcepto(`deudas.${i}.concepto`, d.concepto, 'Avería, préstamo…', (v) => cambiarDeuda(i, { concepto: v }))
                            )}
                            <div className="grid items-start gap-3 sm:grid-cols-2">
                                {!guardada && campoPesos(`deudas.${i}.valor`, 'Cuánto debe', d.valor, (v) => cambiarDeuda(i, { valor: v }), true)}
                                {campoPesos(`deudas.${i}.abono`, 'Abona esta quincena', d.abono, (v) => cambiarDeuda(i, { abono: v }), false)}
                            </div>
                            <div className="flex min-h-9 items-center justify-between gap-3">
                                <p className="text-muted-foreground text-xs">{saldo !== null && saldo >= 0 && <>Le quedan {pesos(saldo)}.</>}</p>
                                {!guardada?.fija && botonQuitar(d.concepto || 'esta deuda', () => quitar('deudas', i))}
                            </div>
                        </div>
                    );
                })}
                {botonAgregar('agregar-deuda', 'Agregar avería o préstamo', () =>
                    setData('deudas', [...data.deudas, { clave: siguiente.current++, id: null, concepto: '', valor: '', abono: '' }]),
                )}
            </section>

            <section aria-labelledby="titulo-movimientos" className="grid gap-3 border-t pt-5">
                <div>
                    <h3 id="titulo-movimientos" className="font-bold">
                        Otros descuentos y pagos
                    </h3>
                    <p className="text-muted-foreground text-sm">Solo de esta quincena, como un saldo pendiente de la anterior.</p>
                </div>
                {data.movimientos.map((m, i) => (
                    <div key={m.clave} className="bg-muted/40 grid gap-3 rounded-xl border p-3">
                        {campoConcepto(`movimientos.${i}.concepto`, m.concepto, 'Saldo quincena pasada…', (v) =>
                            cambiarMovimiento(i, { concepto: v }),
                        )}
                        <div className="grid items-start gap-3 sm:grid-cols-2">
                            <Campo id={`movimientos.${i}.tipo`} etiqueta="Qué se hace" requerido error={errors[`movimientos.${i}.tipo`]}>
                                <Selector
                                    {...propsCampo(`movimientos.${i}.tipo`, errors[`movimientos.${i}.tipo`])}
                                    valor={m.tipo}
                                    onCambio={(v) => cambiarMovimiento(i, { tipo: v as Movimiento['tipo'] })}
                                    opciones={[
                                        { valor: 'descuento', texto: 'Se le descuenta' },
                                        { valor: 'pago', texto: 'Se le suma' },
                                    ]}
                                />
                            </Campo>
                            {campoPesos(`movimientos.${i}.valor`, 'Valor', m.valor, (v) => cambiarMovimiento(i, { valor: v }), true)}
                        </div>
                        <div className="flex justify-end">{botonQuitar(m.concepto || 'este renglón', () => quitar('movimientos', i))}</div>
                    </div>
                ))}
                {botonAgregar('agregar-movimiento', 'Agregar descuento o pago', () =>
                    setData('movimientos', [...data.movimientos, { clave: siguiente.current++, tipo: 'descuento', concepto: '', valor: '' }]),
                )}
            </section>
            <InputError message={errors.deudas ?? errors.movimientos} />
        </FormularioLateral>
    );
}
