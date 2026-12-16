import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from '@/components/iconos';
import * as React from 'react';

import { cn } from '@/lib/utils';

const Dialog = DialogPrimitive.Root;

const DialogTrigger = DialogPrimitive.Trigger;

const DialogPortal = DialogPrimitive.Portal;

const DialogClose = DialogPrimitive.Close;

const DialogOverlay = React.forwardRef<
    React.ElementRef<typeof DialogPrimitive.Overlay>,
    React.ComponentPropsWithoutRef<typeof DialogPrimitive.Overlay>
>(({ className, ...props }, ref) => (
    <DialogPrimitive.Overlay
        ref={ref}
        className={cn(
            'fixed inset-0 z-50 bg-black/80 data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0',
            className,
        )}
        {...props}
    />
));
DialogOverlay.displayName = DialogPrimitive.Overlay.displayName;

const DialogContent = React.forwardRef<
    React.ElementRef<typeof DialogPrimitive.Content>,
    React.ComponentPropsWithoutRef<typeof DialogPrimitive.Content> & {
        /** Para confirmaciones que ya traen su botón "Cancelar" (evita dos controles que hacen lo mismo). */
        sinBotonCerrar?: boolean;
        /** El botón que lo abrió, si se abre por código: recibe el foco al cerrar (ver abajo). */
        focoAlCerrar?: HTMLElement | null;
    }
>(({ className, children, sinBotonCerrar = false, focoAlCerrar, onOpenAutoFocus, onCloseAutoFocus, ...props }, ref) => {
    // Radix devuelve el foco a su DialogTrigger; un diálogo que se abre por código no lo tiene, y el foco quedaba en el
    // body (quien usa teclado volvía a empezar desde arriba). Por defecto, si al cerrar el foco no quedó en ningún lado,
    // va al origen dado, al que lo tenía al abrir (en Safari un clic no enfoca el botón: por eso el origen explícito) o
    // al contenido. Quien pasa su propio onCloseAutoFocus con preventDefault decide por su cuenta
    const previo = React.useRef<HTMLElement | null>(null);

    return (
        <DialogPortal>
            <DialogOverlay />
            <DialogPrimitive.Content
                ref={ref}
                className={cn(
                    'fixed left-[50%] top-[50%] z-50 grid w-full max-w-lg translate-x-[-50%] translate-y-[-50%] gap-4 border bg-background p-6 shadow-lg duration-200 data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 sm:rounded-lg',
                    className,
                )}
                onOpenAutoFocus={(e) => {
                    const activo = document.activeElement;
                    previo.current = activo instanceof HTMLElement && activo !== document.body ? activo : null;
                    onOpenAutoFocus?.(e);
                }}
                onCloseAutoFocus={(e) => {
                    onCloseAutoFocus?.(e);
                    if (e.defaultPrevented) return;
                    // Después de que Radix enfoque su DialogTrigger, si lo hay: solo se corrige si el foco se perdió
                    queueMicrotask(() => {
                        if (document.activeElement && document.activeElement !== document.body) return;
                        [focoAlCerrar, previo.current, document.getElementById('contenido')].find((el) => el?.isConnected)?.focus();
                    });
                }}
                {...props}
            >
                {children}
                {!sinBotonCerrar && (
                    <DialogPrimitive.Close className="absolute right-4 top-4 rounded-sm opacity-70 transition-opacity hover:opacity-100 focus:outline-hidden focus-visible:opacity-100 focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none data-[state=open]:bg-accent data-[state=open]:text-muted-foreground">
                        <X className="h-4 w-4" aria-hidden="true" />
                        <span className="sr-only">Cerrar</span>
                    </DialogPrimitive.Close>
                )}
            </DialogPrimitive.Content>
        </DialogPortal>
    );
});
DialogContent.displayName = DialogPrimitive.Content.displayName;

const DialogHeader = ({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) => (
    <div className={cn('flex flex-col space-y-1.5 text-center sm:text-left', className)} {...props} />
);
DialogHeader.displayName = 'DialogHeader';

const DialogFooter = ({ className, ...props }: React.HTMLAttributes<HTMLDivElement>) => (
    <div className={cn('flex flex-col-reverse sm:flex-row sm:justify-end sm:space-x-2', className)} {...props} />
);
DialogFooter.displayName = 'DialogFooter';

const DialogTitle = React.forwardRef<React.ElementRef<typeof DialogPrimitive.Title>, React.ComponentPropsWithoutRef<typeof DialogPrimitive.Title>>(
    ({ className, ...props }, ref) => (
        <DialogPrimitive.Title ref={ref} className={cn('text-lg font-semibold leading-none tracking-tight', className)} {...props} />
    ),
);
DialogTitle.displayName = DialogPrimitive.Title.displayName;

const DialogDescription = React.forwardRef<
    React.ElementRef<typeof DialogPrimitive.Description>,
    React.ComponentPropsWithoutRef<typeof DialogPrimitive.Description>
>(({ className, ...props }, ref) => <DialogPrimitive.Description ref={ref} className={cn('text-sm text-muted-foreground', className)} {...props} />);
DialogDescription.displayName = DialogPrimitive.Description.displayName;

export { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogOverlay, DialogPortal, DialogTitle, DialogTrigger };
