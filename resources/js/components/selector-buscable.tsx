import { Check, ChevronDown } from '@/components/iconos';
import { type OpcionSelector } from '@/components/selector';
import { cn } from '@/lib/utils';
import { Combobox, ComboboxButton, ComboboxInput, ComboboxOption, ComboboxOptions } from '@headlessui/react';
import { useState } from 'react';

interface Props {
    id: string;
    valor: string;
    onCambio: (valor: string) => void;
    opciones: OpcionSelector[];
    placeholder?: string;
    'aria-invalid'?: true;
    'aria-describedby'?: string;
}

/** Cuántas se muestran a la vez: con más, se sigue escribiendo. */
const TOPE = 40;

const comparable = (texto: string) =>
    texto
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();

/**
 * Lista en la que se busca escribiendo (una persona entre cientos): encuentra por cualquier parte del texto o del
 * detalle, sin importar tildes ni el orden ("rios ana", "1144"). Con teclado: flechas, Enter y Escape. La lista se abre
 * en el mismo lugar, no en un portal, para funcionar dentro del formulario lateral.
 */
export function SelectorBuscable({ id, valor, onCambio, opciones, placeholder, ...aria }: Props) {
    const [busqueda, setBusqueda] = useState('');
    const elegida = opciones.find((o) => o.valor === valor) ?? null;
    const palabras = comparable(busqueda).split(/\s+/).filter(Boolean);
    const coinciden = opciones.filter((o) => {
        const donde = comparable(`${o.texto} ${o.detalle ?? ''}`);
        return palabras.every((p) => donde.includes(p));
    });

    return (
        <Combobox immediate value={elegida} onChange={(o: OpcionSelector | null) => o && onCambio(o.valor)} onClose={() => setBusqueda('')}>
            <div className="relative">
                <ComboboxInput
                    id={id}
                    autoComplete="off"
                    placeholder={placeholder}
                    displayValue={(o: OpcionSelector | null) => o?.texto ?? ''}
                    onChange={(e) => setBusqueda(e.target.value)}
                    onFocus={(e) => e.target.select()}
                    className="border-input bg-background placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/25 aria-invalid:border-critical aria-invalid:focus-visible:ring-critical/25 h-10 w-full rounded-lg border pr-10 pl-3 text-base transition-[color,border-color,box-shadow] focus-visible:ring-[3px] focus-visible:outline-hidden md:text-sm"
                    {...aria}
                />
                <ComboboxButton
                    aria-label="Ver la lista"
                    className="text-muted-foreground absolute inset-y-0 right-0 flex w-10 items-center justify-center"
                >
                    <ChevronDown className="size-4" aria-hidden="true" />
                </ComboboxButton>
                <ComboboxOptions
                    // Escape cierra solo la lista, no el formulario que la contiene
                    onKeyDown={(e) => e.key === 'Escape' && e.stopPropagation()}
                    className="bg-popover text-popover-foreground absolute inset-x-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-xl border p-1 shadow-lg empty:hidden"
                >
                    {coinciden.slice(0, TOPE).map((o) => (
                        <ComboboxOption
                            key={o.valor}
                            value={o}
                            className="group data-[focus]:bg-secondary data-[focus]:text-secondary-foreground relative flex cursor-pointer flex-col rounded-lg py-2 pr-9 pl-3 text-sm select-none data-[selected]:font-semibold"
                        >
                            {o.texto}
                            {o.detalle && <span className="text-muted-foreground text-xs font-normal">{o.detalle}</span>}
                            <Check
                                className={cn(
                                    'text-brand-coral-ink absolute top-1/2 right-2.5 hidden size-4 -translate-y-1/2',
                                    'group-data-[selected]:block',
                                )}
                                aria-hidden="true"
                            />
                        </ComboboxOption>
                    ))}
                    {coinciden.length === 0 && <p className="text-muted-foreground px-3 py-2 text-sm">Nadie coincide con «{busqueda}».</p>}
                    {coinciden.length > TOPE && (
                        <p className="text-muted-foreground px-3 py-2 text-xs">Y {coinciden.length - TOPE} más: escribe para encontrarlos.</p>
                    )}
                </ComboboxOptions>
            </div>
        </Combobox>
    );
}
