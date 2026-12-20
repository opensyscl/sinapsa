"use client";

import { Fragment, useState } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { toast } from "sonner";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  Activity01Icon,
  ArrowRight01Icon,
  Book01Icon,
  Cancel01Icon,
  CodeIcon,
  DashboardSquare01Icon,
  DocumentValidationIcon,
  InstagramIcon,
  LinkSquare02Icon,
  Logout01Icon,
  Mailbox01Icon,
  Menu01Icon,
  PuzzleIcon,
  TestTube01Icon,
  WhatsappBusinessIcon,
} from "@hugeicons/core-free-icons";
import Image from "next/image";
import { Button, buttonVariants } from "@/components/ui/Button";
import { useLogout } from "@/lib/queries/auth";
import { useChannels } from "@/lib/queries/channels";
import { channelIcon } from "@/components/channels/channelMeta";
import { useAuth } from "@/store/auth";
import { cn } from "@/lib/utils";

const GROUPS = [
  {
    label: "Operación",
    items: [
      { href: "/dashboard", label: "Inicio", icon: DashboardSquare01Icon },
      { href: "/canales", label: "Conexiones", icon: WhatsappBusinessIcon },
      { href: "/integraciones", label: "Integraciones", icon: PuzzleIcon },
      { href: "/inbox", label: "Bandeja", icon: Mailbox01Icon },
      { href: "/instagram", label: "Instagram", icon: InstagramIcon },
      { href: "/plantillas", label: "Plantillas", icon: DocumentValidationIcon },
    ],
  },
  {
    label: "Desarrolladores",
    items: [
      { href: "/registros", label: "Registros", icon: Activity01Icon },
      { href: "/probar-api", label: "Probar API", icon: TestTube01Icon },
      { href: "/desarrolladores", label: "API y webhooks", icon: CodeIcon },
      { href: "/docs", label: "Docs", icon: Book01Icon },
    ],
  },
];

// App de ejemplo (cliente SaaS) que integra Sinapsa: demo/saas-x
const PLAYGROUND_URL = process.env.NEXT_PUBLIC_PLAYGROUND_URL ?? "https://playground.sinapsahq.com";

const ITEMS = GROUPS.flatMap((g) => g.items);

const ITEM =
  "flex h-8 items-center gap-2.5 rounded-[10px] px-2.5 text-[13px] font-medium transition-colors [&_svg]:shrink-0";
const ITEM_IDLE = "text-foreground/80 hover:bg-accent/60 hover:text-foreground";
const ITEM_ACTIVE = "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.04)]";

function NavRow({
  href,
  label,
  icon,
  active,
  external,
  onNavigate,
}: {
  href: string;
  label: string;
  icon: typeof Activity01Icon;
  active?: boolean;
  external?: boolean;
  onNavigate?: () => void;
}) {
  const className = cn(ITEM, active ? ITEM_ACTIVE : ITEM_IDLE);
  const content = (
    <>
      <HugeiconsIcon icon={icon} size={16} strokeWidth={1.75} className={active ? "" : "text-muted-foreground"} />
      <span className="flex-1 truncate">{label}</span>
      {external && <HugeiconsIcon icon={LinkSquare02Icon} size={14} className="text-muted-foreground" />}
    </>
  );
  return external ? (
    <a href={href} target="_blank" rel="noreferrer" className={className}>
      {content}
    </a>
  ) : (
    <Link href={href} onClick={onNavigate} className={className} aria-current={active ? "page" : undefined}>
      {content}
    </Link>
  );
}

function GroupLabel({ children }: { children: React.ReactNode }) {
  return <p className="px-2.5 pb-1 text-xs font-medium text-muted-foreground">{children}</p>;
}

const MAX_CONNECTED = 6;

/** Cuentas conectadas: acceso directo al detalle de cada una. */
function Connected({ isActive, onNavigate }: { isActive: (href: string) => boolean; onNavigate?: () => void }) {
  const channels = useChannels();
  const list = (channels.data ?? []).filter((c) => c.status !== "disconnected");
  if (list.length === 0) return null;

  return (
    <div className="space-y-0.5">
      <GroupLabel>Conectados</GroupLabel>
      {list.slice(0, MAX_CONNECTED).map((c) => {
        const href = `/canales/${c.id}`;
        const active = isActive(href);
        return (
          <Link
            key={c.id}
            href={href}
            onClick={onNavigate}
            aria-current={active ? "page" : undefined}
            className={cn(ITEM, active ? ITEM_ACTIVE : ITEM_IDLE)}
          >
            <HugeiconsIcon icon={channelIcon[c.type]} size={16} strokeWidth={1.75} className={active ? "" : "text-muted-foreground"} />
            <span className="min-w-0 flex-1 truncate">{c.display_name}</span>
            <span
              aria-label={c.status === "connected" ? "Conectado" : c.status === "error" ? "Con error" : "Pendiente"}
              className={cn(
                "size-1.5 shrink-0 rounded-full",
                c.status === "connected" ? "bg-positive" : c.status === "error" ? "bg-destructive" : "bg-warning",
              )}
            />
          </Link>
        );
      })}
      {list.length > MAX_CONNECTED && (
        <Link href="/canales" onClick={onNavigate} className="block px-2.5 py-1 text-[13px] text-muted-foreground hover:text-foreground">
          Ver las {list.length}
        </Link>
      )}
    </div>
  );
}

function Nav({ onNavigate }: { onNavigate?: () => void }) {
  const pathname = usePathname();
  const isActive = (href: string) => pathname === href || pathname?.startsWith(href + "/");
  // En el detalle de una cuenta se marca la cuenta, no "Conexiones"
  const inChannelDetail = /^\/canales\/\d+/.test(pathname ?? "");

  return (
    <nav className="flex-1 space-y-5 overflow-y-auto px-3 py-3">
      {GROUPS.map((group) => (
        <Fragment key={group.label}>
          <div className="space-y-0.5">
            <GroupLabel>{group.label}</GroupLabel>
            {group.items.map((item) => (
              <NavRow
                key={item.href}
                {...item}
                active={isActive(item.href) && !(item.href === "/canales" && inChannelDetail)}
                onNavigate={onNavigate}
              />
            ))}
            {group.label === "Desarrolladores" && (
              <NavRow href={PLAYGROUND_URL} label="Playground" icon={TestTube01Icon} external />
            )}
          </div>
          {group.label === "Operación" && <Connected isActive={isActive} onNavigate={onNavigate} />}
        </Fragment>
      ))}
    </nav>
  );
}

function initials(name?: string | null) {
  return (name ?? "?")
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((w) => w[0]!.toUpperCase())
    .join("");
}

function Account() {
  const router = useRouter();
  const user = useAuth((s) => s.user);
  const logout = useLogout();

  return (
    <div className="flex items-center gap-2.5 p-3">
      <span className="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent text-xs font-semibold shadow-[inset_0_1px_0_rgb(255_255_255/0.06)]">
        {initials(user?.name)}
      </span>
      <div className="min-w-0 flex-1 leading-tight">
        <p className="truncate text-[13px] font-medium">{user?.name}</p>
        <p className="truncate text-xs text-muted-foreground">{user?.email}</p>
      </div>
      <Button
        variant="ghost"
        size="icon"
        aria-label="Cerrar sesión"
        disabled={logout.isPending}
        className="size-8 shadow-none"
        onClick={() =>
          logout.mutate(undefined, {
            onSettled: () => {
              toast.success("Sesión cerrada");
              router.replace("/login");
            },
          })
        }
      >
        <HugeiconsIcon icon={Logout01Icon} size={16} />
      </Button>
    </div>
  );
}

/** Cabecera del menú: el espacio de trabajo con el símbolo de Sinapsa, como el selector de tienda de Backroom. */
function WorkspaceHeader() {
  const workspace = useAuth((s) => s.user?.workspace?.name);
  return (
    <Link href="/dashboard" aria-label="Sinapsa, inicio" className="mx-3 mt-3 flex items-center gap-2.5 rounded-[12px] p-1.5 hover:bg-accent/60">
      <span className="flex size-8 shrink-0 items-center justify-center rounded-[9px] bg-primary shadow-[inset_0_1px_0_rgb(255_255_255/0.9),0_1px_2px_rgb(0_0_0/0.5)]">
        <Image src="/brand/sinapsa-simbolo-claro.svg" alt="" width={18} height={18} unoptimized />
      </span>
      <span className="min-w-0 flex-1 leading-tight">
        <span className="block truncate text-sm font-semibold">{workspace ?? "Sinapsa"}</span>
        <span className="block truncate text-xs text-muted-foreground">Sinapsa</span>
      </span>
    </Link>
  );
}

/** Menú lateral sobre el marco (escritorio). En móvil lo abre la barra superior. */
export function Sidebar() {
  return (
    <aside className="sticky top-0 hidden h-dvh w-60 shrink-0 flex-col md:flex">
      <WorkspaceHeader />
      <Nav />
      <Account />
    </aside>
  );
}

/** Barra superior de la hoja: migas (espacio de trabajo › pantalla) y accesos; en móvil abre el menú. */
export function Topbar() {
  const [open, setOpen] = useState(false);
  const pathname = usePathname();
  const workspace = useAuth((s) => s.user?.workspace?.name);
  const channels = useChannels();
  const channelMatch = pathname?.match(/^\/canales\/(\d+)/);
  const channel = channelMatch ? channels.data?.find((c) => String(c.id) === channelMatch[1]) : undefined;
  const current = ITEMS.find((i) => pathname === i.href || pathname?.startsWith(i.href + "/"));
  const crumbs = [current?.label ?? "Sinapsa", channel?.display_name].filter(Boolean) as string[];

  return (
    <>
      <header className="sticky top-0 z-30 flex h-14 shrink-0 items-center gap-2 bg-background/85 px-4 backdrop-blur md:rounded-t-[14px] md:px-6">
        <Button variant="ghost" size="icon" aria-label="Abrir menú" onClick={() => setOpen(true)} className="-ml-1 size-9 shadow-none md:hidden">
          <HugeiconsIcon icon={Menu01Icon} size={18} />
        </Button>
        <nav aria-label="Migas" className="flex min-w-0 flex-1 items-center gap-1.5 text-[13px]">
          <span className="hidden truncate text-muted-foreground sm:inline">{workspace ?? "Sinapsa"}</span>
          {crumbs.map((c, i) => (
            <Fragment key={c}>
              <HugeiconsIcon icon={ArrowRight01Icon} size={14} className={cn("shrink-0 text-muted-foreground", i === 0 && "hidden sm:block")} />
              {i === crumbs.length - 1 ? (
                <span aria-current="page" className="truncate font-medium">{c}</span>
              ) : (
                <Link href={current?.href ?? "/dashboard"} className="truncate text-muted-foreground hover:text-foreground">{c}</Link>
              )}
            </Fragment>
          ))}
        </nav>
        <Link href="/docs" className={cn(buttonVariants({ variant: "ghost", size: "sm" }), "hidden h-8 px-3 text-[13px] sm:inline-flex")}>
          <HugeiconsIcon icon={Book01Icon} size={16} />
          Docs
        </Link>
      </header>

      {open && (
        <div className="theme-panel fixed inset-0 z-40 flex flex-col md:hidden" role="dialog" aria-label="Menú">
          <div className="flex items-center justify-between pr-3">
            <WorkspaceHeader />
            <Button variant="ghost" size="icon" aria-label="Cerrar menú" onClick={() => setOpen(false)} className="mt-3 size-9 shadow-none">
              <HugeiconsIcon icon={Cancel01Icon} size={18} />
            </Button>
          </div>
          <Nav onNavigate={() => setOpen(false)} />
          <Account />
        </div>
      )}
    </>
  );
}
