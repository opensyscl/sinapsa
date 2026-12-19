"use client";

import * as React from "react";
import {
  Dialog as HanamiDialog,
  DialogBackdrop,
  DialogContent,
  DialogDescription as HanamiDescription,
  DialogTitle as HanamiTitle,
} from "@/components/ui-hanami/dialog";
import { cn } from "@/lib/utils";

/* Diálogo de Sinapsa sobre el Dialog de ui.hanami: Esc y click afuera cierran, foco atrapado
   y la hoja se despliega con movimiento. Mantiene la API open + onClose.
   El contenido va al top layer, fuera del layout, así que lleva su propio .theme-panel. */

const widths: Record<string, string> = {
  "max-w-lg": "32rem",
  "max-w-xl": "36rem",
  "max-w-2xl": "42rem",
  "max-w-3xl": "48rem",
};

export function Dialog({
  open,
  onClose,
  children,
  className,
}: {
  open: boolean;
  onClose: () => void;
  children: React.ReactNode;
  className?: string;
}) {
  const widthClass = className?.split(/\s+/).find((c) => c in widths);
  const width = widths[widthClass ?? "max-w-lg"];
  const rest = className?.split(/\s+/).filter((c) => c !== widthClass).join(" ");

  return (
    <HanamiDialog open={open} onOpenChange={(next) => !next && onClose()}>
      <DialogBackdrop className="bg-black/60 backdrop-blur-sm" />
      <DialogContent
        className={cn(
          "theme-panel rounded-3xl p-6 text-foreground",
          "shadow-[0_0_0_1px_rgba(255,255,255,0.06),0_40px_100px_rgba(0,0,0,0.7)]",
          rest,
        )}
        style={
          {
            background: "var(--background)",
            "--dialog-width": width,
          } as React.CSSProperties
        }
      >
        {children}
      </DialogContent>
    </HanamiDialog>
  );
}

export function DialogHeader({
  className,
  ...props
}: React.HTMLAttributes<HTMLDivElement>) {
  return <div className={cn("space-y-1.5 mb-5", className)} {...props} />;
}

export function DialogTitle({
  className,
  ...props
}: React.HTMLAttributes<HTMLHeadingElement>) {
  return (
    <HanamiTitle
      className={cn("text-lg font-semibold tracking-tight", className)}
      {...props}
    />
  );
}

export function DialogDescription({
  className,
  ...props
}: React.HTMLAttributes<HTMLParagraphElement>) {
  return (
    <HanamiDescription
      className={cn("text-sm text-muted-foreground", className)}
      {...props}
    />
  );
}

export function DialogFooter({
  className,
  ...props
}: React.HTMLAttributes<HTMLDivElement>) {
  return (
    <div
      className={cn("mt-6 flex items-center justify-end gap-2", className)}
      {...props}
    />
  );
}
