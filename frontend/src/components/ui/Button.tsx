import * as React from "react";
import { cva, type VariantProps } from "class-variance-authority";
import { Button as HanamiButton } from "@/components/ui-hanami/button";
import { cn } from "@/lib/utils";

/* Botón de Sinapsa sobre el Button de ui.hanami (tecla con relieve y movimiento).
   Mantiene la API de siempre: variant primary | secondary | outline | ghost | destructive
   y size sm | md | lg | icon. Las medidas de Sinapsa van por las variables --button-*. */

type Variant = "primary" | "secondary" | "outline" | "ghost" | "destructive";
type Size = "sm" | "md" | "lg" | "icon";

const hanamiVariant = {
  primary: "primary",
  secondary: "default",
  outline: "default",
  ghost: "ghost",
  destructive: "destructive",
} as const;

const sizeVars: Record<Size, string> = {
  sm: "[--button-height:2.25rem] [--button-radius:12px] [--button-font:14px] px-3.5",
  md: "[--button-height:2.5rem] [--button-radius:12px] [--button-font:14px] px-4",
  lg: "[--button-height:3rem] [--button-radius:14px] [--button-font:16px] px-6",
  icon: "[--button-height:2.5rem] [--button-radius:12px]",
};

export type ButtonProps = Omit<
  React.ComponentProps<typeof HanamiButton>,
  "variant" | "size"
> & { variant?: Variant | null; size?: Size | null };

export function Button({ variant, size, className, ...props }: ButtonProps) {
  const s = size ?? "md";
  return (
    <HanamiButton
      variant={hanamiVariant[variant ?? "primary"]}
      size={s === "icon" ? "icon" : s === "sm" ? "sm" : s === "lg" ? "lg" : "md"}
      className={
        typeof className === "function"
          ? (state) => cn(sizeVars[s], className(state))
          : cn(sizeVars[s], className)
      }
      {...props}
    />
  );
}

/* Para Links con aspecto de botón (sin el primitive): mismo look de tecla. */
const buttonVariants = cva(
  "inline-flex shrink-0 items-center justify-center gap-2 whitespace-nowrap font-medium leading-none cursor-pointer select-none transition-[background,box-shadow,scale] active:scale-[0.97] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background [&_svg]:shrink-0 bg-[image:linear-gradient(to_bottom,rgb(255_255_255/0.07),rgb(0_0_0/0.1))]",
  {
    variants: {
      variant: {
        primary:
          "bg-primary text-primary-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.18),inset_0_-1px_0_rgb(0_0_0/0.1),0_1px_2px_rgb(0_0_0/0.5)] hover:bg-[color-mix(in_oklab,var(--primary),var(--background)_10%)]",
        secondary:
          "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.08),inset_0_-1px_0_rgb(0_0_0/0.2),0_0_0_1px_rgb(255_255_255/0.07),0_2px_6px_-1px_rgb(0_0_0/0.6)] hover:bg-[color-mix(in_oklab,var(--accent),var(--foreground)_7%)]",
        outline:
          "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.08),inset_0_-1px_0_rgb(0_0_0/0.2),0_0_0_1px_rgb(255_255_255/0.07),0_2px_6px_-1px_rgb(0_0_0/0.6)] hover:bg-[color-mix(in_oklab,var(--accent),var(--foreground)_7%)]",
        ghost: "bg-transparent bg-none text-foreground hover:bg-accent",
        destructive:
          "bg-accent text-destructive shadow-[inset_0_1px_0_rgb(255_255_255/0.08),inset_0_-1px_0_rgb(0_0_0/0.2),0_0_0_1px_rgb(255_255_255/0.07),0_2px_6px_-1px_rgb(0_0_0/0.6)] hover:bg-[color-mix(in_oklab,var(--accent),var(--destructive)_14%)]",
      },
      size: {
        sm: "h-9 px-3.5 rounded-xl text-sm [&_svg]:size-4",
        md: "h-10 px-4 rounded-xl text-sm [&_svg]:size-4",
        lg: "h-12 px-6 rounded-[14px] text-base [&_svg]:size-5",
        icon: "size-10 rounded-xl [&_svg]:size-4",
      },
    },
    defaultVariants: { variant: "primary", size: "md" },
  },
);

export type ButtonVariantProps = VariantProps<typeof buttonVariants>;
export { buttonVariants };
