import { elementoEnfocado, enfocarPrimero, recordarRetorno, type RetornoFoco } from '@/components/admin/acciones';
import { AvisoBorrador } from '@/components/aviso-borrador';
import { BotonEnviar } from '@/components/boton-enviar';
import { ArrowLeft } from '@/components/iconos';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { cn } from '@/lib/utils';
import { type FormEventHandler, type ReactNode, useRef } from 'react';

interface Props {
    abierto: boolean;
    onCambio: (abierto: boolean) => void;
    titulo: string;
    descripcion: string;
    onEnviar: () => void;
    procesando: boolean;
    textoEnviar: string;
    /** Elemento que recibe el foco al cerrar (p. ej. el botón Editar de la fila editada). */
    focoAlCerrar?: HTMLElement | null;
    /** Si abrió con lo que se había escrito antes (useBorrador) y cómo empezar de nuevo. */
    recuperado?: boolean;
    onDescartar?: () => void;
    /** "amplio" para formularios con filas de opciones (los permisos de un rol): caben en una línea. */
    ancho?: 'normal' | 'amplio';
    children: ReactNode;
}

/**
 * Formulario en panel lateral: crea o edita sin perder de vista la lista. Se cierra con "Volver", con la X, con Escape
 * o al guardar; lo que se escribió sigue ahí al abrirlo de nuevo (useBorrador).
 */
export function FormularioLateral({
    abierto,
    onCambio,
    titulo,
    descripcion,
    onEnviar,
    procesando,
    textoEnviar,
    focoAlCerrar,
    recuperado,
    onDescartar,
    ancho = 'normal',
    children,
}: Props) {
    // Radix devuelve el foco a su "trigger"; aquí el panel se abre por código, así que al abrir se recuerda el origen
    // (el botón Editar de la fila, o quien tenía el foco, p. ej. "Nuevo usuario") y, por si al guardar su fila sale de
    // la lista (ya no cumple el filtro, cambió de grupo), la fila vecina
    const retorno = useRef<RetornoFoco | null>(null);

    const enviar: FormEventHandler = (e) => {
        e.preventDefault();
        if (!procesando) onEnviar();
    };

    return (
        <Sheet open={abierto} onOpenChange={onCambio}>
            <SheetContent
                side="right"
                className={cn('flex w-full flex-col gap-0 p-0', ancho === 'amplio' ? 'sm:max-w-2xl' : 'sm:max-w-lg')}
                onOpenAutoFocus={() => {
                    retorno.current = recordarRetorno(focoAlCerrar ?? elementoEnfocado());
                }}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    enfocarPrimero(focoAlCerrar, retorno.current?.origen, retorno.current?.vecina, retorno.current?.lista);
                }}
            >
                <SheetHeader className="border-b px-6 pt-6 pb-5 text-left">
                    <SheetTitle className="pr-8 text-xl font-extrabold tracking-tight">{titulo}</SheetTitle>
                    <SheetDescription>{descripcion}</SheetDescription>
                </SheetHeader>
                <form onSubmit={enviar} noValidate className="flex min-h-0 flex-1 flex-col">
                    {recuperado && onDescartar && <AvisoBorrador onDescartar={onDescartar} className="border-b px-6 py-2.5" />}
                    <div className="grid flex-1 content-start gap-5 overflow-y-auto px-6 py-6">{children}</div>
                    <div className="bg-card flex flex-wrap items-center justify-between gap-3 border-t px-6 py-4">
                        <Button type="button" variant="ghost" onClick={() => onCambio(false)} className="h-10 rounded-lg px-3 font-semibold">
                            <ArrowLeft className="size-4" aria-hidden="true" />
                            Volver
                        </Button>
                        <div className="flex items-center gap-3">
                            <p className="text-muted-foreground text-xs">
                                <span aria-hidden="true">*</span> Obligatorio
                            </p>
                            <BotonEnviar procesando={procesando} textoProcesando="Guardando…" className="h-10 rounded-lg px-5 font-semibold">
                                {textoEnviar}
                            </BotonEnviar>
                        </div>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
