import { AccionesFila, ANCHO_ACCIONES } from '@/components/admin/acciones';
import { Campo } from '@/components/admin/campo';
import { BarraFiltros, CampoBusqueda, FiltroLista, POCOS_PARA_FILTRAR, useFiltros } from '@/components/admin/filtros';
import { FormularioLateral } from '@/components/admin/formulario-lateral';
import {
    claseTd,
    claseTh,
    contenedorModulo,
    ConteoEnlace,
    DatosBloque,
    EncabezadoModulo,
    EstadoBadge,
    EstadoVacio,
    FilaBloque,
    FilaTabla,
    ListaBloques,
    Paginacion,
    SinResultados,
    Tabla,
} from '@/components/admin/piezas';
import { Building2, Plus } from '@/components/iconos';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { useBorrador } from '@/hooks/use-borrador';
import { usePuede } from '@/hooks/use-puede';
import AppLayout from '@/layouts/app-layout';
import { propsCampo, useFocoPrimerError } from '@/lib/formularios';
import { iconoLinea } from '@/lib/iconos-linea';
import { digitoVerificacion, formatearNit, partesNit } from '@/lib/nit';
import { cn } from '@/lib/utils';
import { type Paginado } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { type ReactNode, useState } from 'react';

interface FilaEmpresa {
    id: number;
    nombre: string;
    nit: string | null;
    contactoNombre: string | null;
    contactoEmail: string | null;
    contactoTelefono: string | null;
    activo: boolean;
    sedes: number;
    usuarios: number;
    lineas: number[];
}

interface LineaCatalogo {
    id: number;
    slug: string;
    nombre: string;
    icono: string | null;
    activa: boolean;
}

interface Props {
    empresas: Paginado<FilaEmpresa>;
    total: number;
    filtros: { q: string; estado: string };
    lineas: LineaCatalogo[];
}

const VACIO = { nombre: '', nit: '', lineas: [] as number[], contacto_nombre: '', contacto_email: '', contacto_telefono: '' };
const ORDEN_CAMPOS = Object.keys(VACIO);
const plural = (n: number, uno: string, varios: string) => `${n} ${n === 1 ? uno : varios}`;

const mayuscula = (texto: string) => texto.charAt(0).toUpperCase() + texto.slice(1);

/** "su sede se conserva", "sus 3 sedes se conservan", "no tiene sedes"… */
function seConserva(n: number, uno: string, varios: string): string {
    if (n === 0) return `no tiene ${varios}`;
    return n === 1 ? `su ${uno} se conserva` : `sus ${n} ${varios} se conservan`;
}

export default function Empresas({ empresas, total, filtros, lineas }: Props) {
    const puede = usePuede();
    const { valores, cambiar, limpiar, activos } = useFiltros(route('empresas.index'), filtros);
    const [abierto, setAbierto] = useState(false);
    const [editando, setEditando] = useState<FilaEmpresa | null>(null);
    const [origen, setOrigen] = useState<HTMLElement | null>(null);
    const form = useForm(VACIO);
    const borrador = useBorrador('empresas', form);

    useFocoPrimerError(form.errors, ORDEN_CAMPOS);

    const abrir = (empresa: FilaEmpresa | null, boton: HTMLElement | null = null) => {
        setEditando(empresa);
        setOrigen(boton);
        form.clearErrors();
        borrador.abrir(
            empresa?.id ?? null,
            empresa
                ? {
                      nombre: empresa.nombre,
                      nit: formatearNit(empresa.nit),
                      lineas: empresa.lineas,
                      contacto_nombre: empresa.contactoNombre ?? '',
                      contacto_email: empresa.contactoEmail ?? '',
                      contacto_telefono: empresa.contactoTelefono ?? '',
                  }
                : VACIO,
        );
        setAbierto(true);
    };

    const alternarLinea = (id: number, marcada: boolean) =>
        form.setData('lineas', marcada ? [...form.data.lineas, id] : form.data.lineas.filter((l) => l !== id));

    const nombresLineas = (ids: number[]) => lineas.filter((l) => ids.includes(l.id)).map((l) => l.nombre);

    const guardar = () => {
        const opciones = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                borrador.limpiar();
                setAbierto(false);
            },
        };
        if (editando) form.put(route('empresas.update', editando.id), opciones);
        else form.post(route('empresas.store'), opciones);
    };

    const botonNueva = (texto: string) => (
        <Button onClick={() => abrir(null)} className="h-10 rounded-lg px-4 font-semibold">
            <Plus className="size-4" aria-hidden="true" />
            {texto}
        </Button>
    );

    // Lo de cada empresa: lo mismo en la tabla (desde 1024 px) y en los bloques (debajo). Solo se marca lo que
    // distingue: el estado si está inactiva, y el NIT o el contacto cuando los hay
    const empresaDe = (e: FilaEmpresa) => (
        <div className="min-w-0">
            <p className="text-foreground flex flex-wrap items-center gap-x-2 gap-y-1 font-semibold">
                <span className="break-words">{e.nombre}</span>
                {!e.activo && <EstadoBadge activo={false} femenino />}
            </p>
            {e.nit && <p className="text-muted-foreground mt-0.5 text-xs tabular-nums">NIT {formatearNit(e.nit)}</p>}
        </div>
    );
    const lineasDe = (e: FilaEmpresa) => {
        const nombres = nombresLineas(e.lineas);
        return nombres.length === 0 ? (
            <span className="text-muted-foreground text-xs">Ninguna</span>
        ) : (
            <ul role="list" className="grid gap-0.5 text-xs leading-relaxed">
                {nombres.map((n) => (
                    <li key={n} className="text-pretty">
                        {n}
                    </li>
                ))}
            </ul>
        );
    };
    const tieneContacto = (e: FilaEmpresa) => Boolean(e.contactoNombre || e.contactoEmail || e.contactoTelefono);
    const contactoDe = (e: FilaEmpresa) =>
        tieneContacto(e) ? (
            <div className="min-w-0 text-xs leading-relaxed">
                {e.contactoNombre && <p className="text-foreground text-sm font-medium break-words">{e.contactoNombre}</p>}
                {e.contactoEmail && (
                    <p className="truncate" title={e.contactoEmail}>
                        {e.contactoEmail}
                    </p>
                )}
                {e.contactoTelefono && <p className="tabular-nums">{e.contactoTelefono}</p>}
            </div>
        ) : (
            <span className="text-muted-foreground text-xs">
                <span aria-hidden="true">—</span>
                <span className="sr-only">Sin contacto</span>
            </span>
        );
    const sedesDe = (e: FilaEmpresa) => (
        <ConteoEnlace
            n={e.sedes}
            uno="sede"
            varios="sedes"
            ninguno="Ninguna"
            de={e.nombre}
            href={puede('sedes.ver') ? route('sedes.index', { empresa: e.id }) : undefined}
        />
    );
    const usuariosDe = (e: FilaEmpresa) => (
        <ConteoEnlace
            n={e.usuarios}
            uno="usuario"
            varios="usuarios"
            ninguno="Ninguno"
            de={e.nombre}
            href={puede('usuarios.ver') ? route('usuarios.index', { empresa: e.id }) : undefined}
        />
    );
    const accionesDe = (e: FilaEmpresa, lugar?: 'pie') => (
        <AccionesFila
            lugar={lugar}
            nombre={e.nombre}
            activo={e.activo}
            urlEstado={puede('empresas.estado') ? route('empresas.estado', e.id) : undefined}
            onEditar={puede('empresas.editar') ? (boton) => abrir(e, boton) : undefined}
            urlEliminar={puede('empresas.eliminar') ? route('empresas.destroy', e.id) : undefined}
            consecuenciaEliminar={`Se eliminan también sus sedes y sucursales. Quienes estaban asignados a ella quedan sin esa asignación (sigue en su historial) y se quita su programación de los días por venir. Sus órdenes e informes se conservan.`}
            consecuencia={`No se le podrán asignar nuevas sedes ni usuarios. ${mayuscula(seConserva(e.sedes, 'sede', 'sedes'))} y ${seConserva(e.usuarios, 'usuario', 'usuarios')}. Puedes volver a activarla cuando quieras.`}
        />
    );
    // Los filtros aparecen cuando hay muchas empresas (o si ya hay uno puesto, para poder quitarlo)
    const conFiltros = total > POCOS_PARA_FILTRAR || activos;

    return (
        <AppLayout>
            <Head title="Empresas" />

            <div className={contenedorModulo}>
                {/* Sin empresas, la acción vive en el estado vacío: un solo botón para crear */}
                <EncabezadoModulo
                    titulo="Empresas"
                    descripcion="Las empresas clientes de Justo a Tiempo (por ejemplo, Ditransa), con su contacto y las líneas de servicio que reciben."
                    accion={total > 0 && puede('empresas.crear') && botonNueva('Nueva empresa')}
                />

                {total === 0 ? (
                    <EstadoVacio
                        icono={Building2}
                        titulo="Aún no hay empresas registradas"
                        texto="Registra cada empresa cliente con su razón social, NIT y contacto. Después podrás crear sus sedes y asignarles usuarios."
                        accion={puede('empresas.crear') && botonNueva('Registrar la primera empresa')}
                    />
                ) : (
                    <>
                        {conFiltros && (
                            <BarraFiltros
                                resumen={empresas.total ? plural(empresas.total, 'empresa', 'empresas') : 'Ninguna empresa coincide con los filtros.'}
                                soloAnunciar={empresas.total === 0}
                                activos={activos}
                                onLimpiar={limpiar}
                                idBusqueda="buscar-empresas"
                            >
                                <CampoBusqueda
                                    id="buscar-empresas"
                                    etiqueta="Buscar empresas"
                                    placeholder="Buscar por razón social, NIT o contacto"
                                    valor={valores.q}
                                    onCambio={(v) => cambiar('q', v, { inmediato: false })}
                                />
                                <FiltroLista
                                    id="filtro-estado"
                                    etiqueta="Estado"
                                    valor={valores.estado}
                                    onCambio={(v) => cambiar('estado', v)}
                                    opciones={[
                                        { valor: '', texto: 'Activas e inactivas' },
                                        { valor: 'activas', texto: 'Solo activas' },
                                        { valor: 'inactivas', texto: 'Solo inactivas' },
                                    ]}
                                />
                            </BarraFiltros>
                        )}

                        {empresas.data.length === 0 ? (
                            <SinResultados texto="Ninguna empresa coincide con los filtros." />
                        ) : (
                            <>
                                <div className="hidden lg:block">
                                    <Tabla
                                        titulo="Empresas clientes"
                                        minimo="min-w-[852px]"
                                        columnas={['22%', '20%', '18%', '11%', '11%', ANCHO_ACCIONES]}
                                    >
                                        <thead className="text-muted-foreground border-b">
                                            <tr>
                                                <th scope="col" className={claseTh}>
                                                    Empresa
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Líneas de servicio
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Contacto
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Sedes
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    Usuarios
                                                </th>
                                                <th scope="col" className={claseTh}>
                                                    <span className="sr-only">Acciones</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {empresas.data.map((e) => (
                                                <FilaTabla key={e.id} activo={e.activo}>
                                                    <th scope="row" className={cn(claseTd, 'font-normal')}>
                                                        {empresaDe(e)}
                                                    </th>
                                                    <td className={claseTd}>{lineasDe(e)}</td>
                                                    <td className={claseTd}>{contactoDe(e)}</td>
                                                    <td className={claseTd}>{sedesDe(e)}</td>
                                                    <td className={claseTd}>{usuariosDe(e)}</td>
                                                    <td className={claseTd}>{accionesDe(e)}</td>
                                                </FilaTabla>
                                            ))}
                                        </tbody>
                                    </Tabla>
                                </div>
                                <ListaBloques titulo="Empresas clientes">
                                    {empresas.data.map((e) => (
                                        <FilaBloque key={e.id} activo={e.activo}>
                                            {empresaDe(e)}
                                            <DatosBloque
                                                datos={[
                                                    ['Líneas', lineasDe(e)],
                                                    ...(tieneContacto(e) ? [['Contacto', contactoDe(e)] as [string, ReactNode]] : []),
                                                    ['Sedes', sedesDe(e)],
                                                    ['Usuarios', usuariosDe(e)],
                                                ]}
                                            />
                                            {accionesDe(e, 'pie')}
                                        </FilaBloque>
                                    ))}
                                </ListaBloques>
                            </>
                        )}

                        <Paginacion pagina={empresas} nombre="empresas" />
                    </>
                )}
            </div>

            <FormularioLateral
                abierto={abierto}
                onCambio={setAbierto}
                titulo={editando ? 'Editar empresa' : 'Nueva empresa'}
                descripcion={editando ? `Actualiza los datos de ${editando.nombre}.` : 'Registra una empresa cliente para luego crear sus sedes.'}
                onEnviar={guardar}
                procesando={form.processing}
                textoEnviar={editando ? 'Guardar cambios' : 'Crear empresa'}
                recuperado={borrador.recuperado}
                onDescartar={borrador.descartar}
                focoAlCerrar={origen}
            >
                <Campo id="nombre" etiqueta="Razón social" requerido error={form.errors.nombre}>
                    <Input
                        {...propsCampo('nombre', form.errors.nombre)}
                        required
                        autoComplete="organization"
                        value={form.data.nombre}
                        onChange={(e) => form.setData('nombre', e.target.value)}
                        className="h-10 rounded-lg"
                    />
                </Campo>

                <Campo id="nit" etiqueta="NIT" ayuda={form.errors.nit ? undefined : <AyudaNit valor={form.data.nit} />} error={form.errors.nit}>
                    <Input
                        {...propsCampo('nit', form.errors.nit, form.errors.nit ? undefined : 'nit-ayuda')}
                        inputMode="numeric"
                        autoComplete="off"
                        placeholder="900.123.456-8"
                        value={form.data.nit}
                        onChange={(e) => {
                            form.setData('nit', e.target.value);
                            // Al corregirlo, vuelve la ayuda en vivo en lugar del error anterior
                            if (form.errors.nit) form.clearErrors('nit');
                        }}
                        className="h-10 rounded-lg"
                    />
                </Campo>

                <fieldset className="grid gap-2" aria-describedby={form.errors.lineas ? 'lineas-error' : 'lineas-ayuda'}>
                    <legend className="mb-2 text-sm leading-none font-medium">Líneas de servicio que recibe</legend>
                    <p id="lineas-ayuda" className="text-muted-foreground mb-1 text-xs">
                        En cada línea marcada, la empresa aparece en su tablero y puede tener personal asignado.
                    </p>
                    {/* Una sola lista, una línea por fila; la marcada, sombreada */}
                    <ul role="list" className="bg-card divide-y overflow-hidden rounded-xl border">
                        {lineas
                            .filter((l) => l.activa || editando?.lineas.includes(l.id))
                            .map((l, i) => {
                                const Icono = iconoLinea(l);
                                // La primera casilla lleva el id "lineas" para recibir el foco si el campo tiene error
                                const id = i === 0 ? 'lineas' : `linea-${l.id}`;
                                const marcada = form.data.lineas.includes(l.id);
                                return (
                                    <li
                                        key={l.id}
                                        className={cn(
                                            'flex items-center gap-3 px-3.5 py-2.5 transition-colors',
                                            marcada ? 'bg-secondary dark:bg-primary/10' : 'hover:bg-muted/50',
                                        )}
                                    >
                                        <Checkbox
                                            id={id}
                                            checked={marcada}
                                            onCheckedChange={(v) => alternarLinea(l.id, v === true)}
                                            aria-invalid={form.errors.lineas ? true : undefined}
                                        />
                                        <Icono className="text-primary size-4 shrink-0" aria-hidden="true" />
                                        <label htmlFor={id} className="flex-1 cursor-pointer text-sm">
                                            {l.activa ? l.nombre : `${l.nombre} (inactiva)`}
                                        </label>
                                    </li>
                                );
                            })}
                    </ul>
                    <InputError id="lineas-error" message={form.errors.lineas} />
                </fieldset>

                <fieldset className="grid gap-4">
                    <legend className="mb-3 text-sm leading-none font-semibold">Contacto principal</legend>
                    <Campo id="contacto_nombre" etiqueta="Nombre" error={form.errors.contacto_nombre}>
                        <Input
                            {...propsCampo('contacto_nombre', form.errors.contacto_nombre)}
                            autoComplete="off"
                            value={form.data.contacto_nombre}
                            onChange={(e) => form.setData('contacto_nombre', e.target.value)}
                            className="h-10 rounded-lg"
                        />
                    </Campo>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Campo id="contacto_email" etiqueta="Correo" error={form.errors.contacto_email}>
                            <Input
                                {...propsCampo('contacto_email', form.errors.contacto_email)}
                                type="email"
                                autoComplete="off"
                                value={form.data.contacto_email}
                                onChange={(e) => form.setData('contacto_email', e.target.value)}
                                className="h-10 rounded-lg"
                            />
                        </Campo>
                        <Campo id="contacto_telefono" etiqueta="Teléfono" error={form.errors.contacto_telefono}>
                            <Input
                                {...propsCampo('contacto_telefono', form.errors.contacto_telefono)}
                                type="tel"
                                autoComplete="off"
                                value={form.data.contacto_telefono}
                                onChange={(e) => form.setData('contacto_telefono', e.target.value)}
                                className="h-10 rounded-lg"
                            />
                        </Campo>
                    </div>
                </fieldset>
            </FormularioLateral>
        </AppLayout>
    );
}

/** Calcula el dígito de verificación mientras se escribe. */
function AyudaNit({ valor }: { valor: string }) {
    if (!valor.trim()) return <>Opcional. Puedes escribirlo con o sin dígito de verificación.</>;
    const partes = partesNit(valor);
    if (!partes) return <>Usa solo números y, si quieres, un guion con el dígito de verificación.</>;
    const dv = digitoVerificacion(partes.numero);
    if (partes.dv === null)
        return (
            <>
                Dígito de verificación: {dv}. Se guardará como {formatearNit(`${partes.numero}-${dv}`)}.
            </>
        );
    if (partes.dv !== dv)
        return (
            <span className="text-warning font-medium">
                El dígito de verificación de {formatearNit(partes.numero)} es {dv}, no {partes.dv}.
            </span>
        );
    return <>NIT válido: {formatearNit(`${partes.numero}-${dv}`)}.</>;
}
