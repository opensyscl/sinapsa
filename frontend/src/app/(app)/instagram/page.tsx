"use client";

/* eslint-disable @next/next/no-img-element -- las fotos vienen del CDN de Instagram y de /storage, con URLs que cambian */

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { toast } from "sonner";
import { HugeiconsIcon } from "@hugeicons/react";
import {
  Analytics01Icon,
  Cancel01Icon,
  Comment01Icon,
  PlusSignIcon,
  Delete02Icon,
  Image01Icon,
  LinkSquare02Icon,
  Upload01Icon,
  ViewIcon,
  ViewOffSlashIcon,
} from "@hugeicons/core-free-icons";
import { Page, PageHeader, Section } from "@/components/app/Page";
import { Button, buttonVariants } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { Badge } from "@/components/ui/Badge";
import { cn } from "@/lib/utils";
import { useChannels, useConnectWindow, useDisconnectChannel, type Channel } from "@/lib/queries/channels";
import {
  apiErrorMessage,
  uploadFile,
  useAccountInsights,
  useCommentAction,
  useIgComments,
  useIgMedia,
  useMediaInsights,
  usePublications,
  usePublish,
  type IgComment,
  type IgMedia,
  type PublicationType,
} from "@/lib/queries/instagram";

type Tab = "posts" | "insights" | "publish";

const date = (iso: string | null) =>
  iso ? new Date(iso).toLocaleDateString("es", { day: "numeric", month: "short", year: "numeric" }).replace(".", "") : "";

const num = (n: number | null | undefined) => (n == null ? "-" : n.toLocaleString("es"));

const can = (c: Channel, key: "comments_enabled" | "insights_enabled" | "publish_enabled") => c.config?.[key] === true;

function Segmented<T extends string>({
  value,
  onChange,
  options,
}: {
  value: T;
  onChange: (v: T) => void;
  options: { value: T; label: string; icon?: typeof Image01Icon }[];
}) {
  return (
    <div className="flex w-fit flex-wrap items-center gap-0.5 rounded-[12px] bg-muted p-[3px]">
      {options.map((o) => (
        <button
          key={o.value}
          type="button"
          onClick={() => onChange(o.value)}
          className={cn(
            "inline-flex h-7 items-center gap-2 rounded-[9px] px-3 text-[13px] font-medium transition-colors",
            value === o.value
              ? "bg-accent text-foreground shadow-[inset_0_1px_0_rgb(255_255_255/0.06),0_1px_2px_rgb(0_0_0/0.4)]"
              : "text-muted-foreground",
          )}
        >
          {o.icon && <HugeiconsIcon icon={o.icon} size={14} />}
          {o.label}
        </button>
      ))}
    </div>
  );
}

function Empty({ children }: { children: React.ReactNode }) {
  return <Card className="p-10 text-center text-sm text-muted-foreground">{children}</Card>;
}

function Reconnect({ what }: { what: string }) {
  return (
    <Empty>
      Esta cuenta no dio permiso para {what}. Vuelve a conectarla desde{" "}
      <Link href="/canales" className="text-foreground underline underline-offset-2">
        Conexiones
      </Link>{" "}
      y acepta todos los permisos.
    </Empty>
  );
}

function Stat({ label, value }: { label: string; value: number | null | undefined }) {
  return (
    <div className="space-y-1">
      <p className="text-[13px] text-muted-foreground">{label}</p>
      <p className="text-[24px] font-semibold tabular-nums leading-tight">{num(value)}</p>
    </div>
  );
}

// ─── Publicaciones y comentarios ───────────────────────────────────

function Thumb({ m, active, onClick }: { m: IgMedia; active: boolean; onClick: () => void }) {
  const src = m.type === "VIDEO" ? m.thumbnail_url : m.media_url;
  return (
    <button
      type="button"
      onClick={onClick}
      className={cn(
        "group relative aspect-square overflow-hidden rounded-[12px] bg-muted",
        active && "ring-2 ring-foreground",
      )}
    >
      {src ? (
        <img src={src} alt={m.caption ?? ""} className="h-full w-full object-cover" />
      ) : (
        <HugeiconsIcon icon={Image01Icon} size={20} className="m-auto text-muted-foreground" />
      )}
      <span className="absolute bottom-1.5 left-1.5 inline-flex items-center gap-1 rounded-md bg-black/60 px-1.5 text-xs text-white tabular-nums">
        <HugeiconsIcon icon={Comment01Icon} size={12} />
        {m.comments_count ?? 0}
      </span>
    </button>
  );
}

function CommentRow({
  c,
  replies,
  canAct,
  onAction,
}: {
  c: IgComment;
  replies: IgComment[];
  canAct: boolean;
  onAction: (a: { id: number; action: "reply" | "hide" | "show" | "delete"; text?: string }) => Promise<unknown>;
}) {
  const [replying, setReplying] = useState(false);
  const [text, setText] = useState("");

  const send = async () => {
    if (!text.trim()) return;
    await onAction({ id: c.id, action: "reply", text: text.trim() });
    setText("");
    setReplying(false);
  };

  return (
    <div className={cn("space-y-2 py-3", c.deleted && "opacity-50")}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0 space-y-0.5">
          <p className="text-sm">
            <span className="font-semibold">@{c.author?.username ?? "cuenta"}</span>{" "}
            <span className={cn(c.deleted && "line-through")}>{c.text}</span>
          </p>
          <p className="text-xs text-muted-foreground">
            {date(c.commented_at ?? c.created_at)}
            {c.hidden && " · Oculto"}
            {c.deleted && " · Borrado"}
          </p>
        </div>
        {canAct && !c.deleted && (
          <div className="flex shrink-0 items-center gap-1">
            <Button size="sm" variant="ghost" onClick={() => setReplying((v) => !v)}>
              Responder
            </Button>
            {c.direction === "inbound" && (
              <Button
                size="icon"
                variant="ghost"
                aria-label={c.hidden ? "Mostrar" : "Ocultar"}
                title={c.hidden ? "Mostrar" : "Ocultar"}
                onClick={() => onAction({ id: c.id, action: c.hidden ? "show" : "hide" })}
              >
                <HugeiconsIcon icon={c.hidden ? ViewIcon : ViewOffSlashIcon} size={16} />
              </Button>
            )}
            <Button
              size="icon"
              variant="ghost"
              aria-label="Borrar"
              title="Borrar"
              onClick={() => {
                if (confirm("¿Borrar este comentario de Instagram? No se puede deshacer.")) {
                  return onAction({ id: c.id, action: "delete" });
                }
              }}
            >
              <HugeiconsIcon icon={Delete02Icon} size={16} />
            </Button>
          </div>
        )}
      </div>

      {replies.length > 0 && (
        <div className="space-y-1.5 pl-5">
          {replies.map((r) => (
            <p key={r.id} className={cn("text-sm", r.deleted && "line-through opacity-50")}>
              <span className="font-semibold">Tú</span> {r.text}
              <span className="ml-2 text-xs text-muted-foreground">
                {r.status === "queued" ? "Enviando" : r.status === "failed" ? `No se publicó: ${r.error_message ?? ""}` : ""}
              </span>
            </p>
          ))}
        </div>
      )}

      {replying && (
        <form
          className="flex items-center gap-2 pl-5"
          onSubmit={(e) => {
            e.preventDefault();
            return send();
          }}
        >
          <input
            autoFocus
            value={text}
            onChange={(e) => setText(e.target.value)}
            maxLength={2200}
            placeholder={`Responder a @${c.author?.username ?? "cuenta"}`}
            className="h-9 flex-1 rounded-[10px] bg-muted px-3 text-sm outline-none placeholder:text-muted-foreground"
          />
          <Button size="sm" type="submit" disabled={!text.trim()}>
            Publicar
          </Button>
        </form>
      )}
    </div>
  );
}

function PostDetail({ channel, media }: { channel: Channel; media: IgMedia }) {
  const comments = useIgComments(channel.id, media.id);
  const action = useCommentAction(channel.id, media.id);
  const insights = useMediaInsights(channel.id, media.id, can(channel, "insights_enabled"));
  const canAct = can(channel, "comments_enabled");

  const run = (a: Parameters<typeof action.mutateAsync>[0]) =>
    action.mutateAsync(a).then(
      () => toast.success(a.action === "reply" ? "Respuesta enviada" : a.action === "delete" ? "Comentario borrado" : "Listo"),
      (e) => toast.error(apiErrorMessage(e, "Instagram no aceptó el cambio")),
    );

  const all = comments.data ?? [];
  const tops = all.filter((c) => c.direction === "inbound" && !c.parent_external_id);
  const childrenOf = (c: IgComment) =>
    all.filter((r) => r.id !== c.id && (r.parent_id === c.id || (c.external_id && r.parent_external_id === c.external_id)));

  const m = insights.data?.metrics;

  return (
    <Card className="space-y-5 p-5">
      <div className="flex items-start justify-between gap-4">
        <div className="min-w-0 space-y-1">
          <p className="text-[15px] font-semibold">{media.product_type === "REELS" ? "Reel" : "Publicación"}</p>
          <p className="line-clamp-2 text-sm text-muted-foreground">{media.caption || "Sin texto"}</p>
        </div>
        {media.permalink && (
          <a href={media.permalink} target="_blank" rel="noreferrer" className={buttonVariants({ variant: "secondary", size: "sm" })}>
            <HugeiconsIcon icon={LinkSquare02Icon} size={14} />
            Ver en Instagram
          </a>
        )}
      </div>

      {can(channel, "insights_enabled") && (
        <div className="grid grid-cols-2 gap-5 sm:grid-cols-4">
          <Stat label="Alcance" value={m?.reach} />
          <Stat label="Vistas" value={m?.views} />
          <Stat label="Me gusta" value={m?.likes ?? media.like_count} />
          <Stat label="Comentarios" value={m?.comments ?? media.comments_count} />
        </div>
      )}

      <div>
        <p className="text-[15px] font-semibold">Comentarios</p>
        {!canAct && <p className="pt-2 text-sm text-muted-foreground">Esta cuenta no dio permiso para responder comentarios.</p>}
        {comments.isLoading && <p className="pt-2 text-sm text-muted-foreground">Cargando…</p>}
        {comments.data && tops.length === 0 && (
          <p className="pt-2 text-sm text-muted-foreground">
            Aún no hay comentarios. Los que lleguen desde ahora aparecen aquí solos.
          </p>
        )}
        <div className="divide-y divide-rule">
          {tops.map((c) => (
            <CommentRow key={c.id} c={c} replies={childrenOf(c)} canAct={canAct} onAction={run} />
          ))}
        </div>
      </div>
    </Card>
  );
}

function PostsTab({ channel }: { channel: Channel }) {
  const media = useIgMedia(channel.id);
  const [selected, setSelected] = useState<string | null>(null);
  const current = media.data?.find((m) => m.id === selected) ?? media.data?.[0] ?? null;

  if (media.isLoading) return <Empty>Cargando publicaciones…</Empty>;
  if (media.isError) return <Empty>{apiErrorMessage(media.error, "Instagram no devolvió las publicaciones.")}</Empty>;
  if (!media.data?.length) return <Empty>Esta cuenta todavía no tiene publicaciones.</Empty>;

  return (
    <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
      <div className="grid grid-cols-3 content-start gap-2">
        {media.data.map((m) => (
          <Thumb key={m.id} m={m} active={current?.id === m.id} onClick={() => setSelected(m.id)} />
        ))}
      </div>
      {current && <PostDetail key={current.id} channel={channel} media={current} />}
    </div>
  );
}

// ─── Métricas ──────────────────────────────────────────────────────

const RANGES = [
  { value: "7", label: "7 días" },
  { value: "14", label: "14 días" },
  { value: "30", label: "30 días" },
] as const;

function InsightsTab({ channel }: { channel: Channel }) {
  const [days, setDays] = useState<"7" | "14" | "30">("7");
  const enabled = can(channel, "insights_enabled");
  const q = useAccountInsights(enabled ? channel.id : undefined, Number(days));

  if (!enabled) return <Reconnect what="ver métricas" />;

  const m = q.data?.metrics;
  const p = q.data?.profile;
  const newFollowers = q.data?.followers?.reduce((s, f) => s + (f.value ?? 0), 0);

  return (
    <div className="space-y-7">
      <Segmented value={days} onChange={setDays} options={[...RANGES]} />

      {q.isLoading && <Empty>Cargando métricas…</Empty>}
      {q.isError && <Empty>{apiErrorMessage(q.error, "Instagram no devolvió las métricas.")}</Empty>}

      {q.data && (
        <>
          <Section title="Cuenta" meta="hoy">
            <Card className="grid grid-cols-2 gap-6 p-5 sm:grid-cols-4">
              <Stat label="Seguidores" value={p?.followers_count} />
              <Stat label="Seguidos" value={p?.follows_count} />
              <Stat label="Publicaciones" value={p?.media_count} />
              <Stat label="Seguidores nuevos" value={q.data.followers ? newFollowers : null} />
            </Card>
          </Section>

          <Section title="Alcance" meta={`${date(q.data.since)} a ${date(q.data.until)}`}>
            <Card className="grid grid-cols-2 gap-6 p-5 sm:grid-cols-4">
              <Stat label="Cuentas alcanzadas" value={m?.reach} />
              <Stat label="Vistas" value={m?.views} />
              <Stat label="Visitas al perfil" value={m?.profile_views} />
              <Stat label="Clics al sitio web" value={m?.website_clicks} />
            </Card>
          </Section>

          <Section title="Interacciones">
            <Card className="grid grid-cols-2 gap-6 p-5 sm:grid-cols-4">
              <Stat label="Cuentas que interactuaron" value={m?.accounts_engaged} />
              <Stat label="Interacciones" value={m?.total_interactions} />
              <Stat label="Me gusta" value={m?.likes} />
              <Stat label="Comentarios" value={m?.comments} />
              <Stat label="Compartidos" value={m?.shares} />
              <Stat label="Guardados" value={m?.saves} />
              <Stat label="Respuestas" value={m?.replies} />
              <Stat label="Seguir y dejar de seguir" value={m?.follows_and_unfollows} />
            </Card>
          </Section>
        </>
      )}
    </div>
  );
}

// ─── Publicar ──────────────────────────────────────────────────────

const TYPES: { value: PublicationType; label: string }[] = [
  { value: "image", label: "Foto" },
  { value: "carousel", label: "Carrusel" },
  { value: "reel", label: "Reel" },
  { value: "story", label: "Historia" },
];

const ACCEPT: Record<PublicationType, string> = {
  image: "image/jpeg",
  carousel: "image/jpeg,video/mp4,video/quicktime",
  reel: "video/mp4,video/quicktime",
  story: "image/jpeg,video/mp4,video/quicktime",
};

const PUB_STATUS = {
  queued: { label: "En cola", tone: "neutral" },
  processing: { label: "Instagram la procesa", tone: "warning" },
  published: { label: "Publicada", tone: "positive" },
  failed: { label: "Falló", tone: "destructive" },
} as const;

function PublishTab({ channel }: { channel: Channel }) {
  const [type, setType] = useState<PublicationType>("image");
  const [files, setFiles] = useState<File[]>([]);
  const [caption, setCaption] = useState("");
  const [busy, setBusy] = useState(false);
  const publish = usePublish(channel.id);
  const list = usePublications(channel.id);

  const previews = useMemo(() => files.map((f) => URL.createObjectURL(f)), [files]);
  useEffect(() => () => previews.forEach((u) => URL.revokeObjectURL(u)), [previews]);

  if (!can(channel, "publish_enabled")) return <Reconnect what="publicar" />;

  const multiple = type === "carousel";
  const countOk = multiple ? files.length >= 2 && files.length <= 10 : files.length === 1;

  const submit = async () => {
    setBusy(true);
    try {
      const media = [];
      for (const f of files) media.push(await uploadFile(f));
      await publish.mutateAsync({ type, caption: type === "story" ? undefined : caption.trim() || undefined, media });
      toast.success("Enviada a Instagram");
      setFiles([]);
      setCaption("");
    } catch (e) {
      toast.error(apiErrorMessage(e, "No se pudo publicar"));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="grid gap-7 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
      <Card className="space-y-5 p-5">
        <Segmented
          value={type}
          onChange={(v) => {
            setType(v);
            setFiles([]);
          }}
          options={TYPES}
        />

        <label className="flex min-h-40 cursor-pointer flex-col items-center justify-center gap-2 rounded-[14px] bg-muted p-4 text-sm text-muted-foreground">
          {previews.length > 0 ? (
            <div className="grid w-full grid-cols-3 gap-2">
              {files.map((f, i) =>
                f.type.startsWith("video/") ? (
                  <video key={previews[i]} src={previews[i]} className="aspect-square w-full rounded-[10px] object-cover" muted />
                ) : (
                  <img key={previews[i]} src={previews[i]} alt="" className="aspect-square w-full rounded-[10px] object-cover" />
                ),
              )}
            </div>
          ) : (
            <>
              <HugeiconsIcon icon={Upload01Icon} size={20} />
              {type === "reel" ? "Elige un video MP4 o MOV" : type === "image" ? "Elige una foto JPEG" : multiple ? "Elige de 2 a 10 fotos o videos" : "Elige una foto o un video"}
            </>
          )}
          <input
            type="file"
            className="sr-only"
            accept={ACCEPT[type]}
            multiple={multiple}
            onChange={(e) => setFiles(Array.from(e.target.files ?? []).slice(0, multiple ? 10 : 1))}
          />
        </label>

        {type !== "story" && (
          <textarea
            value={caption}
            onChange={(e) => setCaption(e.target.value)}
            maxLength={2200}
            rows={4}
            placeholder="Escribe el texto de la publicación"
            className="w-full resize-none rounded-[12px] bg-muted px-4 py-3 text-sm outline-none placeholder:text-muted-foreground"
          />
        )}

        <Button onClick={submit} disabled={!countOk || busy}>
          {busy ? "Subiendo…" : "Publicar en Instagram"}
        </Button>
      </Card>

      <Section title="Últimas publicaciones">
        {list.data?.length === 0 && <Empty>Todavía no publicaste nada desde Sinapsa.</Empty>}
        {!!list.data?.length && (
          <Card className="divide-y divide-rule px-5">
            {list.data.map((p) => {
              const s = PUB_STATUS[p.status];
              return (
                <div key={p.id} className="flex items-center gap-3 py-3">
                  {p.media[0]?.type === "image" ? (
                    <img src={p.media[0].url} alt="" className="h-11 w-11 shrink-0 rounded-[10px] bg-muted object-cover" />
                  ) : (
                    <span className="h-11 w-11 shrink-0 rounded-[10px] bg-muted" />
                  )}
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm">{p.caption || TYPES.find((t) => t.value === p.type)?.label}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {p.status === "failed" ? p.error?.message : date(p.published_at ?? p.created_at)}
                    </p>
                  </div>
                  <Badge tone={s.tone}>{s.label}</Badge>
                  {p.permalink && (
                    <a href={p.permalink} target="_blank" rel="noreferrer" aria-label="Ver en Instagram" className="text-muted-foreground">
                      <HugeiconsIcon icon={LinkSquare02Icon} size={16} />
                    </a>
                  )}
                </div>
              );
            })}
          </Card>
        )}
      </Section>
    </div>
  );
}

// ─── Pantalla ──────────────────────────────────────────────────────

export default function InstagramPage() {
  const channels = useChannels();
  const accounts = (channels.data ?? []).filter((c) => c.type === "instagram" && c.status === "connected");
  const [accountId, setAccountId] = useState<number | null>(null);
  const [tab, setTab] = useState<Tab>("posts");
  const channel = accounts.find((c) => c.id === accountId) ?? accounts[0];
  const connect = useConnectWindow();
  const disconnect = useDisconnectChannel();

  const openConnect = () =>
    connect.open(["instagram"]).catch((e) => toast.error(apiErrorMessage(e, "No se pudo abrir la ventana de conexión")));

  return (
    <Page>
      <PageHeader
        title="Instagram"
        subtitle={channel ? channel.display_name : "Comentarios, métricas y publicaciones de tus cuentas"}
        actions={
          <>
            {accounts.length > 1 && (
              <Segmented
                value={String(channel?.id)}
                onChange={(v) => setAccountId(Number(v))}
                options={accounts.map((c) => ({ value: String(c.id), label: c.display_name }))}
              />
            )}
            {channel && (
              <Button
                size="sm"
                variant="secondary"
                disabled={disconnect.isPending}
                onClick={() => {
                  if (!confirm(`¿Desconectar ${channel.display_name}? Dejas de recibir sus mensajes y comentarios hasta que la vuelvas a conectar.`)) return;
                  disconnect.mutate(channel.id, {
                    onSuccess: () => {
                      toast.success("Cuenta desconectada");
                      setAccountId(null);
                    },
                    onError: (e) => toast.error(apiErrorMessage(e, "No se pudo desconectar")),
                  });
                }}
              >
                <HugeiconsIcon icon={Cancel01Icon} size={14} />
                Desconectar
              </Button>
            )}
            <Button size="sm" onClick={openConnect} disabled={connect.pending}>
              <HugeiconsIcon icon={PlusSignIcon} size={14} />
              {connect.pending ? "Conectando…" : "Conectar cuenta"}
            </Button>
          </>
        }
      />

      {channels.isLoading && <Empty>Cargando…</Empty>}
      {channels.isError && <Empty>No se pudieron cargar las cuentas. Recarga la página.</Empty>}
      {channels.data && !channel && <Empty>No hay ninguna cuenta de Instagram conectada. Conéctala con el botón de arriba.</Empty>}

      {channel && (
        <>
          <Segmented
            value={tab}
            onChange={setTab}
            options={[
              { value: "posts", label: "Publicaciones", icon: Comment01Icon },
              { value: "insights", label: "Métricas", icon: Analytics01Icon },
              { value: "publish", label: "Publicar", icon: Upload01Icon },
            ]}
          />
          {tab === "posts" && <PostsTab key={channel.id} channel={channel} />}
          {tab === "insights" && <InsightsTab key={channel.id} channel={channel} />}
          {tab === "publish" && <PublishTab key={channel.id} channel={channel} />}
        </>
      )}
    </Page>
  );
}
