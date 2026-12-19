"use client";

import * as React from "react";
import { Input as HanamiInput } from "@/components/ui-hanami/input";
import { cn } from "@/lib/utils";

/* Campo de Sinapsa sobre el Input de ui.hanami (línea fina, foco que se cierra con resorte).
   Acepta las props nativas y el ref, así que sirve igual con register de react-hook-form. */
export function Input({
  className,
  ...props
}: React.ComponentProps<typeof HanamiInput>) {
  return (
    <HanamiInput
      className={
        typeof className === "function"
          ? (state) => cn(fieldVars, className(state))
          : cn(fieldVars, className)
      }
      {...props}
    />
  );
}

const fieldVars =
  "[--input-height:2.75rem] [--input-radius:12px] [--input-surface:var(--muted)] px-4 text-sm";

export function FieldError({ message }: { message?: string }) {
  if (!message) return null;
  return <p className="text-xs text-destructive mt-1">{message}</p>;
}

export function Label({
  className,
  ...props
}: React.LabelHTMLAttributes<HTMLLabelElement>) {
  return (
    <label
      className={cn("text-sm font-medium text-foreground", className)}
      {...props}
    />
  );
}
