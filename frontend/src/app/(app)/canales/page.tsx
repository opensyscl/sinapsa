"use client";

import { Suspense, useMemo, useState } from "react";
import { useSearchParams } from "next/navigation";
import Link from "next/link";
import { toast } from "sonner";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  WhatsappBusinessIcon,
  InstagramIcon,
  FacebookIcon,
  PlusSignIcon,
  RefreshIcon,
  Activity01Icon,
  Cancel01Icon,
  GoogleIcon,
  Calendar03Icon,
  UserIcon,
} from "@hugeicons/core-free-icons";
import { Button, buttonVariants } from "@/components/ui/Button";
import { Page, PageHeader } from "@/components/app/Page";
import { Badge } from "@/components/ui/Badge";
import {
  useChannels,
  useDisconnectChannel,
  useConnectWindow,
  useChannelHealthCheck,
  useSyncTemplates,
  type Channel,
} from "@/lib/queries/channels";
import {
  useIntegrations,
  useDisconnectIntegration,
  type Integration,
} from "@/lib/queries/integrations";
import { ConnectChannelDialog } from "@/components/channels/ConnectChannelDialog";
import {
  ChannelStatusBadge,
  channelIcon,
  connectedViaLabel,
  externalIdLabel,
} from "@/components/channels/channelMeta";
import { cn } from "@/lib/utils";
import dayjs from "dayjs";

// Filtro por usuario final del cliente SaaS
const ALL = "__all__";
const NONE = "__none__";

// Filtro por tipo de conexión
const TYPE_FILTERS = [
  { id: "whatsapp", label: "WhatsApp Business", icon: WhatsappBusinessIcon },
  { id: "instagram", label: "Instagram", icon: InstagramIcon },
  { id: "messenger", label: "Messenger", icon: FacebookIcon },
  { id: "google_calendar", label: "Google Calendar", icon: Calendar03Icon },
] as const;
type TypeFilter = (typeof TYPE_FILTERS)[number]["id"] | typeof ALL;

const integrationType = (i: Integration): TypeFilter =>
  i.products.includes("calendar") ? "google_calendar" : ALL;

function FilterChip({
  active,
  onClick,
  icon,
  label,
  count,
}: {
  active: boolean;
  onClick: () => void;
  icon?: typeof UserIcon;
  label: string;
  count: number;
}) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-pressed={active}
      className={cn(
        "inline-flex h-8 items-center gap-1.5 rounded-md px-2.5 text-sm transition-colors",
        active ? "bg-active font-medium text-foreground" : "text-muted-foreground hover:text-foreground",
        !active && count === 0 && "text-muted-foreground",
      )}
    >
      {icon && <HugeiconsIcon icon={icon} size={14} />}
      {label}
      <span className="text-muted-foreground tabular-nums">{count}</span>
    </button>
  );
}

function EndUserBadge({ id }: { id: string | null }) {
  return (
    <Badge tone={id ? "outline" : "neutral"}>
      <HugeiconsIcon icon={UserIcon} size={12} />
      {id ?? "sin usuario"}
    </Badge>
  );
}

function ChannelRow({ channel }: { channel: Channel }) {
  const disconnect = useDisconnectChannel();
  const healthCheck = useChannelHealthCheck();
  const sync = useSyncTemplates();

  const Icon = channelIcon[channel.type] ?? WhatsappBusinessIcon;

  return (
    <div className="py-4">
      <div className="flex flex-wrap items-start gap-3">
        <HugeiconsIcon icon={Icon} size={18} className="mt-0.5 text-muted-foreground" />

        <div className="flex-1 min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <Link href={`/canales/${channel.id}`} className="text-sm font-medium hover:underline">
              {channel.display_name}
            </Link>
            <ChannelStatusBadge status={channel.status} />
            <EndUserBadge id={channel.end_user_id} />
          </div>
          <p className="text-xs text-muted-foreground mt-1 truncate">
            {connectedViaLabel(channel)} · {externalIdLabel[channel.type]} <code>{channel.external_id}</code>
            {channel.type === "whatsapp" && channel.meta_business_id && (
              <>
                {" · "}WABA <code>{channel.meta_business_id}</code>
              </>
            )}
          </p>
          <p className="text-xs text-muted-foreground mt-0.5">
            {channel.token_expires_at
              ? `Token expira ${dayjs(channel.token_expires_at).format("DD/MM/YYYY")}`
              : "Sin token caducidad registrada"}
            {channel.type === "whatsapp" && channel.templates_count !== undefined && (
              <> · {channel.templates_count} plantillas</>
            )}
          </p>
          {channel.status === "error" && channel.last_error_message && (
            <p className="mt-2 rounded-md bg-destructive/5 px-3 py-2 text-xs text-destructive">
              {channel.last_error_code ? `[${channel.last_error_code}] ` : ""}
              {channel.last_error_message}
            </p>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Link href={`/canales/${channel.id}`} className={buttonVariants({ variant: "outline", size: "sm" })}>
            Ver detalle
          </Link>
          <LogsLink query={`channel_id=${channel.id}`} />
          <Button
            variant="outline"
            size="sm"
            onClick={() =>
              healthCheck.mutate(channel.id, {
                onSuccess: ({ ok }) =>
                  toast[ok ? "success" : "error"](
                    ok ? "Canal saludable" : "Health check falló",
                  ),
                onError: () => toast.error("Health check falló"),
              })
            }
            disabled={healthCheck.isPending}
          >
            <HugeiconsIcon icon={RefreshIcon} size={14} />
            Test
          </Button>
          {channel.type === "whatsapp" && (
          <Button
            variant="outline"
            size="sm"
            onClick={() =>
              sync.mutate(channel.id, {
                onSuccess: (n) => toast.success(`${n} plantillas sincronizadas`),
                onError: (e) => {
                  const err = e as { response?: { data?: { error?: { message?: string } } } };
                  toast.error(err.response?.data?.error?.message ?? "Error sync plantillas");
                },
              })
            }
            disabled={sync.isPending || channel.status !== "connected"}
          >
            Sync plantillas
          </Button>
          )}
          <Button
            variant="ghost"
            size="sm"
            onClick={() => {
              if (!confirm(`¿Desconectar "${channel.display_name}"?`)) return;
              disconnect.mutate(channel.id, {
                onSuccess: () => toast.success("Canal desconectado"),
              });
            }}
            disabled={disconnect.isPending}
          >
            <HugeiconsIcon icon={Cancel01Icon} size={14} />
            Desconectar
          </Button>
        </div>
      </div>
    </div>
  );
}

function IntegrationRow({ integration }: { integration: Integration }) {
  const disconnect = useDisconnectIntegration();
  const label = integration.display_name ?? integration.email ?? `Google #${integration.id}`;

  return (
    <div className="py-4">
      <div className="flex flex-wrap items-start gap-3">
        <HugeiconsIcon icon={GoogleIcon} size={18} className="mt-0.5 text-muted-foreground" />

        <div className="flex-1 min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-sm font-medium">{label}</h3>
            <ChannelStatusBadge status={integration.status} />
            <EndUserBadge id={integration.end_user_id} />
          </div>
          <p className="text-xs text-muted-foreground mt-1 truncate">
            Google {integration.products.map((p) => (p === "calendar" ? "Calendar" : p)).join(", ")}
            {integration.email && <> · {integration.email}</>}
          </p>
          <p className="text-xs text-muted-foreground mt-0.5">
            Conectado {dayjs(integration.created_at).format("DD/MM/YYYY HH:mm")}
          </p>
          {integration.status === "error" && integration.last_error_message && (
            <p className="mt-2 rounded-md bg-destructive/5 px-3 py-2 text-xs text-destructive">
              {integration.last_error_code ? `[${integration.last_error_code}] ` : ""}
              {integration.last_error_message}
            </p>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <LogsLink query={`integration_id=${integration.id}`} />
          <Link href="/probar-api" className={buttonVariants({ variant: "outline", size: "sm" })}>
            Probar
          </Link>
          <Button
            variant="ghost"
            size="sm"
            onClick={() => {
              if (!confirm(`¿Desconectar "${label}"? Se revoca el acceso en Google.`)) return;
              disconnect.mutate(integration.id, {
                onSuccess: () => toast.success("Integración desconectada"),
              });
            }}
            disabled={disconnect.isPending}
          >
            <HugeiconsIcon icon={Cancel01Icon} size={14} />
            Desconectar
          </Button>
        </div>
      </div>
    </div>
  );
}

function LogsLink({ query }: { query: string }) {
  return (
    <Link href={`/registros?${query}`} className={buttonVariants({ variant: "outline", size: "sm" })}>
      <HugeiconsIcon icon={Activity01Icon} size={14} />
      Registros
    </Link>
  );
}

export default function ChannelsPage() {
  return (
    <Suspense>
      <ChannelsView />
    </Suspense>
  );
}

function ChannelsView() {
  const [open, setOpen] = useState(false);
  const connectWindow = useConnectWindow();
  const channels = useChannels();
  const integrations = useIntegrations();
  const [endUser, setEndUser] = useState<string>(ALL);
  const tipo = useSearchParams().get("tipo");
  const [type, setType] = useState<TypeFilter>(
    TYPE_FILTERS.some((f) => f.id === tipo) ? (tipo as TypeFilter) : ALL,
  );

  // Usuarios finales con algo conectado, y cuántas conexiones tiene cada uno
  const endUsers = useMemo(() => {
    const counts = new Map<string, number>();
    for (const item of [...(channels.data ?? []), ...(integrations.data ?? [])]) {
      const key = item.end_user_id ?? NONE;
      counts.set(key, (counts.get(key) ?? 0) + 1);
    }
    return [...counts.entries()].sort(([a], [b]) =>
      a === NONE ? 1 : b === NONE ? -1 : a.localeCompare(b),
    );
  }, [channels.data, integrations.data]);

  const matchesUser = (id: string | null) =>
    endUser === ALL || (endUser === NONE ? id === null : id === endUser);
  const matchesType = (t: TypeFilter) => type === ALL || t === type;

  // Conteos por tipo respetando el filtro de usuario (y viceversa abajo)
  const typeCounts = useMemo(() => {
    const counts: Record<string, number> = {};
    for (const c of channels.data ?? []) {
      if (matchesUser(c.end_user_id)) counts[c.type] = (counts[c.type] ?? 0) + 1;
    }
    for (const i of integrations.data ?? []) {
      if (matchesUser(i.end_user_id)) {
        const t = integrationType(i);
        counts[t] = (counts[t] ?? 0) + 1;
      }
    }
    return counts;
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [channels.data, integrations.data, endUser]);

  const visibleChannels =
    channels.data?.filter((c) => matchesUser(c.end_user_id) && matchesType(c.type)) ?? [];
  const visibleIntegrations =
    integrations.data?.filter((i) => matchesUser(i.end_user_id) && matchesType(integrationType(i))) ?? [];
  const totalForUser = Object.values(typeCounts).reduce((a, b) => a + b, 0);
  const isLoading = channels.isLoading || integrations.isLoading;
  const isEmpty = !isLoading && !channels.data?.length && !integrations.data?.length;

  return (
    <Page className="gap-6">
      <PageHeader
        title="Conexiones"
        subtitle={
          isLoading
            ? "Cargando…"
            : `${(channels.data?.length ?? 0) + (integrations.data?.length ?? 0)} cuentas conectadas por tus usuarios: WhatsApp Business, Instagram, Messenger y Google Calendar.`
        }
        actions={
          <>
            <Button size="sm" variant="secondary" onClick={() => setOpen(true)}>
              Con token
            </Button>
            <Button
              size="sm"
              disabled={connectWindow.pending}
              onClick={() =>
                connectWindow
                  .open(["instagram", "whatsapp", "messenger", "google_calendar"])
                  .catch(() => toast.error("No se pudo abrir la ventana de conexión"))
              }
            >
              <HugeiconsIcon icon={PlusSignIcon} size={14} />
              {connectWindow.pending ? "Conectando…" : "Conectar cuenta"}
            </Button>
          </>
        }
      />

      {!isEmpty && !isLoading && (
        <div className="space-y-3">
          <div className="flex flex-wrap items-center gap-2">
            <FilterChip active={type === ALL} onClick={() => setType(ALL)} label="Todos" count={totalForUser} />
            {TYPE_FILTERS.map((f) => (
              <FilterChip
                key={f.id}
                active={type === f.id}
                onClick={() => setType(f.id)}
                icon={f.icon}
                label={f.label}
                count={typeCounts[f.id] ?? 0}
              />
            ))}
          </div>

          {endUsers.length > 0 && (
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-xs text-muted-foreground">Usuario:</span>
              <FilterChip
                active={endUser === ALL}
                onClick={() => setEndUser(ALL)}
                label="Todos"
                count={(channels.data?.length ?? 0) + (integrations.data?.length ?? 0)}
              />
              {endUsers.map(([id, count]) => (
                <FilterChip
                  key={id}
                  active={endUser === id}
                  onClick={() => setEndUser(id)}
                  icon={UserIcon}
                  label={id === NONE ? "Sin usuario" : id}
                  count={count}
                />
              ))}
            </div>
          )}
        </div>
      )}

      {isLoading && (
        <p className="text-sm text-muted-foreground">Cargando…</p>
      )}

      {isEmpty && (
        <div className="flex flex-wrap items-center justify-between gap-3 rounded-[18px] bg-card px-5 py-4 shadow-[0_0_0_1px_rgb(255_255_255/0.07)]">
          <p className="text-sm text-muted-foreground">
            Aún no hay cuentas conectadas. Conecta una desde Integraciones o comparte el botón de conexión con tus usuarios.
          </p>
          <Link href="/integraciones" className={buttonVariants({ variant: "outline", size: "sm" })}>
            Ir a Integraciones
          </Link>
        </div>
      )}

      {visibleChannels.length > 0 && (
        <section>
          <h2 className="pb-2 text-base font-medium">Mensajería</h2>
          <div className="divide-y divide-rule rounded-[18px] bg-card px-5 shadow-[0_0_0_1px_rgb(255_255_255/0.07)]">
            {visibleChannels.map((c) => <ChannelRow key={c.id} channel={c} />)}
          </div>
        </section>
      )}

      {visibleIntegrations.length > 0 && (
        <section>
          <h2 className="pb-2 text-base font-medium">Calendario</h2>
          <div className="divide-y divide-rule rounded-[18px] bg-card px-5 shadow-[0_0_0_1px_rgb(255_255_255/0.07)]">
            {visibleIntegrations.map((i) => <IntegrationRow key={i.id} integration={i} />)}
          </div>
        </section>
      )}

      {!isLoading && !isEmpty && visibleChannels.length === 0 && visibleIntegrations.length === 0 && (
        <p className="py-10 text-center text-sm text-muted-foreground">
          Nada conectado con este filtro.
        </p>
      )}

      <ConnectChannelDialog open={open} onClose={() => setOpen(false)} />
    </Page>
  );
}
